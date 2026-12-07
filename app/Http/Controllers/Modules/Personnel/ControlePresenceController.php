<?php

namespace App\Http\Controllers\Modules\Personnel;

use App\Http\Controllers\Concerns\ServesModule;
use App\Http\Controllers\Controller;
use App\Models\CorrectionPresence;
use App\Models\Employeur;
use App\Models\HoraireTravail;
use App\Models\JustificationAbsence;
use App\Models\User;
use App\Services\Presence\CalculPresence;
use App\Services\Presence\PresenceQuotidienne;
use App\Services\Presence\ReceptionPointeuse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Le controle de presence, cote service RH : qui est la aujourd'hui, le
 * registre du mois, les absences justifiees et les corrections.
 *
 * Tout se limite au perimetre de celui qui regarde : un gestionnaire de
 * l'IUM ne voit pas qui est arrive en retard a l'IFPM.
 */
class ControlePresenceController extends Controller
{
    use ServesModule;

    public const MODULE = 'personnel';

    public function __construct(private readonly CalculPresence $calcul) {}

    // ------------------------------------------------------- tableau du jour

    public function jour(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        $jour = $this->date($request->query('jour')) ?? PresenceQuotidienne::maintenant()->toDateString();
        $employeur = $this->employeurFiltre($request);
        $personnel = $this->personnel($request, $employeur);

        $calcules = $this->calcul->pourPlusieurs($personnel, $jour, $jour);

        // Les absents d'abord, puis les retards : c'est ce qu'on vient chercher.
        $ordre = ['absent' => 0, 'retard' => 1, 'depart_anticipe' => 2, 'present' => 3, 'justifie' => 4];

        $lignes = $personnel->map(fn (User $u) => $this->identite($u) + $calcules[$u->id][0]
            + ['statutOrdre' => $ordre[$calcules[$u->id][0]['statut']] ?? 5])
            ->sortBy([['statutOrdre', 'asc'], ['nom', 'asc']])
            ->values();

        return Inertia::render('modules/personnel/controle/jour', [
            'jour' => $jour,
            'jourLibelle' => CarbonImmutable::parse($jour)->locale('fr')->translatedFormat('l j F Y'),
            'filtres' => ['employeur' => $employeur],
            'employeurs' => $this->employeurs($request),
            'lignes' => $lignes->all(),
            'compte' => [
                'presents' => $lignes->whereIn('statut', CalculPresence::VENU)->count(),
                'retards' => $lignes->where('statut', 'retard')->count(),
                'absents' => $lignes->where('statut', 'absent')->count(),
                'justifies' => $lignes->where('statut', 'justifie')->count(),
                'nonOuvres' => $lignes->whereIn('statut', ['non_ouvre', 'ferie', 'non_suivi', 'a_venir'])->count(),
            ],
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    // ------------------------------------------------------ registre du mois

    public function registre(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        [$mois, $annee] = $this->mois($request);
        $employeur = $this->employeurFiltre($request);

        return Inertia::render('modules/personnel/controle/registre', [
            'periode' => ['mois' => $mois, 'annee' => $annee],
            'filtres' => ['employeur' => $employeur],
            'employeurs' => $this->employeurs($request),
            'jours' => $this->joursDuMois($mois, $annee),
            'lignes' => $this->lignesDuRegistre($request, $mois, $annee, $employeur),
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    /**
     * Le registre en tableur : une ligne par personne, une colonne par jour,
     * puis la synthese. Meme format que le fichier du personnel —
     * point-virgule et BOM, pour qu'Excel l'ouvre en francais.
     */
    public function exporterRegistre(Request $request): StreamedResponse
    {
        $this->autoriserAcces($request->user());

        [$mois, $annee] = $this->mois($request);
        $employeur = $this->employeurFiltre($request);
        $jours = $this->joursDuMois($mois, $annee);
        $lignes = $this->lignesDuRegistre($request, $mois, $annee, $employeur);

        $codes = [
            'present' => 'P', 'retard' => 'R', 'depart_anticipe' => 'D', 'absent' => 'A',
            'justifie' => 'J', 'non_ouvre' => '', 'ferie' => 'F', 'non_suivi' => '', 'a_venir' => '',
        ];

        $nom = sprintf('presence-%04d-%02d.csv', $annee, $mois);

        return response()->streamDownload(function () use ($jours, $lignes, $codes) {
            $sortie = fopen('php://output', 'w');
            fwrite($sortie, "\xEF\xBB\xBF");

            fputcsv($sortie, array_merge(
                ['Matricule', 'Nom', 'Employeur'],
                array_map(fn ($j) => $j['numero'], $jours),
                ['Jours ouvrés', 'Présents', 'Absences justifiées', 'Absences non justifiées', 'Retards', 'Minutes de retard', 'Heures'],
            ), ';');

            foreach ($lignes as $ligne) {
                fputcsv($sortie, array_merge(
                    [$ligne['matricule'] ?? '', $ligne['nom'], $ligne['employeur'] ?? ''],
                    array_map(fn ($j) => $codes[$j['statut']] ?? '', $ligne['jours']),
                    [
                        $ligne['synthese']['joursOuvres'], $ligne['synthese']['presents'],
                        $ligne['synthese']['absencesJustifiees'], $ligne['synthese']['absencesNonJustifiees'],
                        $ligne['synthese']['retards'], $ligne['synthese']['minutesRetard'],
                        str_replace('.', ',', (string) $ligne['synthese']['heures']),
                    ],
                ), ';');
            }

            fputcsv($sortie, [], ';');
            fputcsv($sortie, ['P = présent, R = en retard, D = départ anticipé, A = absent, J = absence justifiée, F = férié'], ';');

            fclose($sortie);
        }, $nom, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ------------------------------------------- justifications et corrections

    public function absences(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        $perimetre = $this->perimetre($request);
        $statut = $request->query('statut');
        $dansPerimetre = fn ($q) => $q->whereHas('user', fn ($u) => $u->duPerimetreRh($perimetre));

        return Inertia::render('modules/personnel/controle/absences', [
            'justifications' => JustificationAbsence::with(['user', 'decideur'])
                ->when($perimetre !== null, $dansPerimetre)
                ->when(in_array($statut, array_keys(JustificationAbsence::STATUTS), true), fn ($q) => $q->where('statut', $statut))
                ->orderByRaw("statut = 'en_attente' desc")
                ->orderByDesc('du')
                ->paginate(25, ['*'], 'page')->withQueryString()
                ->through(fn (JustificationAbsence $j) => $j->toUiArray()),
            'corrections' => CorrectionPresence::with(['user', 'auteur'])
                ->when($perimetre !== null, $dansPerimetre)
                ->latest()->limit(30)->get()
                ->map(fn (CorrectionPresence $c) => $c->toUiArray())->all(),
            'filtres' => ['statut' => $statut],
            'types' => JustificationAbsence::TYPES,
            'statuts' => JustificationAbsence::STATUTS,
            'agents' => $this->personnel($request, null)
                ->map(fn (User $u) => ['id' => $u->id, 'nom' => $u->fullName(), 'matricule' => $u->matricule])
                ->values()->all(),
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    /**
     * Enregistre une justification. Saisie par le service RH, elle est
     * validee d'emblee — sauf a la deposer « en attente » expressement.
     */
    public function storeJustification(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'type' => ['required', Rule::in(array_keys(JustificationAbsence::TYPES))],
            'du' => ['required', 'date'],
            'au' => ['required', 'date', 'after_or_equal:du'],
            'motif' => ['nullable', 'string', 'max:500'],
            'statut' => ['nullable', Rule::in(['en_attente', 'validee'])],
            'piece' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
        ], [
            'au.after_or_equal' => __('La fin de la période ne peut précéder son début.'),
            'piece.mimes' => __('Formats acceptés : PDF ou image.'),
        ]);

        $personne = User::findOrFail($donnees['user_id']);
        $this->verifierPersonne($request, $personne);

        $statut = $donnees['statut'] ?? 'validee';
        $fichier = $request->file('piece');

        JustificationAbsence::create([
            'user_id' => $personne->id,
            'type' => $donnees['type'],
            'du' => $donnees['du'],
            'au' => $donnees['au'],
            'motif' => $donnees['motif'] ?? null,
            'piece' => $fichier?->store('presence/justifications', JustificationAbsence::DISQUE),
            'piece_nom' => $fichier?->getClientOriginalName(),
            'statut' => $statut,
            'saisi_par' => $request->user()->id,
            'decide_par' => $statut === 'validee' ? $request->user()->id : null,
            'decide_le' => $statut === 'validee' ? now() : null,
        ]);

        return back()->with('status', __('Justification enregistrée.'));
    }

    public function trancherJustification(Request $request, JustificationAbsence $justification): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierPersonne($request, $justification->user);

        $donnees = $request->validate(['decision' => ['required', Rule::in(['validee', 'refusee'])]]);

        $justification->update([
            'statut' => $donnees['decision'],
            'decide_par' => $request->user()->id,
            'decide_le' => now(),
        ]);

        return back()->with('status', $donnees['decision'] === 'validee'
            ? __('Justification validée : les jours couverts ne comptent plus comme absences.')
            : __('Justification refusée.'));
    }

    public function destroyJustification(Request $request, JustificationAbsence $justification): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierPersonne($request, $justification->user);

        if ($justification->piece) {
            Storage::disk(JustificationAbsence::DISQUE)->delete($justification->piece);
        }

        $justification->delete();

        return back()->with('status', __('Justification supprimée.'));
    }

    public function pieceJustification(Request $request, JustificationAbsence $justification): StreamedResponse
    {
        $this->autoriserAcces($request->user());
        $this->verifierPersonne($request, $justification->user);

        abort_unless($justification->piece && Storage::disk(JustificationAbsence::DISQUE)->exists($justification->piece), 404);

        return Storage::disk(JustificationAbsence::DISQUE)->download($justification->piece, $justification->piece_nom ?: 'piece');
    }

    /**
     * Corrige la journee d'une personne : oubli de badge, pointeuse en panne.
     *
     * La journee passe en source « correction » — les passages qui
     * arriveraient ensuite ne la defont pas — et l'etat d'avant est garde
     * avec le motif et l'auteur.
     */
    public function storeCorrection(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'jour' => ['required', 'date', 'before_or_equal:'.PresenceQuotidienne::maintenant()->toDateString()],
            'heure_arrivee' => ['nullable', 'date_format:H:i', 'required_without:heure_depart'],
            'heure_depart' => ['nullable', 'date_format:H:i', 'after:heure_arrivee'],
            'motif' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'jour.before_or_equal' => __('On ne corrige pas une journée qui n’a pas encore eu lieu.'),
            'heure_depart.after' => __('Le départ doit suivre l’arrivée.'),
            'heure_arrivee.required_without' => __('Indiquez au moins une heure.'),
        ]);

        $personne = User::findOrFail($donnees['user_id']);
        $this->verifierPersonne($request, $personne);

        $jour = CarbonImmutable::parse($donnees['jour'])->toDateString();
        $ligne = PresenceQuotidienne::ligne($personne, $jour);
        $enHeure = fn (?string $heure) => $heure === null
            ? null
            : CarbonImmutable::parse($jour.' '.$heure, PresenceQuotidienne::fuseau())->utc();

        DB::transaction(function () use ($request, $personne, $jour, $ligne, $donnees, $enHeure) {
            CorrectionPresence::create([
                'user_id' => $personne->id,
                'jour' => $jour,
                'heure_arrivee' => $donnees['heure_arrivee'] ?? null,
                'heure_depart' => $donnees['heure_depart'] ?? null,
                'motif' => $donnees['motif'],
                'avant' => $ligne->exists ? [
                    'arrivee' => PresenceQuotidienne::versLocale($ligne->checked_in_at)?->format('H:i'),
                    'sortie' => PresenceQuotidienne::versLocale($ligne->checked_out_at)?->format('H:i'),
                    'source' => $ligne->source,
                ] : null,
                'saisi_par' => $request->user()->id,
            ]);

            $ligne->fill([
                // Une heure laissee vide garde celle qui etait la.
                'checked_in_at' => $enHeure($donnees['heure_arrivee'] ?? null) ?? $ligne->checked_in_at,
                'checked_out_at' => $enHeure($donnees['heure_depart'] ?? null) ?? $ligne->checked_out_at,
                'source' => 'correction',
            ])->save();
        });

        return back()->with('status', __('Journée corrigée.'));
    }

    // ------------------------------------------------------------- l'agent

    /**
     * Ses identifiants dans la pointeuse et son horaire, depuis sa fiche.
     */
    public function identifiantsAgent(Request $request, User $user, ReceptionPointeuse $reception): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierPersonne($request, $user);

        $donnees = $request->validate([
            'numero_pointeuse' => ['nullable', 'string', 'max:32', 'regex:/^[0-9A-Za-z_-]+$/', Rule::unique('users', 'numero_pointeuse')->ignore($user->id)],
            'numero_carte' => ['nullable', 'string', 'max:32', 'regex:/^[0-9A-Za-z]+$/', Rule::unique('users', 'numero_carte')->ignore($user->id)],
            'horaire_travail_id' => ['nullable', 'exists:horaires_travail,id'],
        ], [
            'numero_pointeuse.unique' => __('Ce numéro est déjà celui d’une autre personne dans la pointeuse.'),
            'numero_carte.unique' => __('Cette carte est déjà attribuée à une autre personne.'),
        ]);

        $user->update([
            'numero_pointeuse' => ($donnees['numero_pointeuse'] ?? null) ?: null,
            'numero_carte' => ($donnees['numero_carte'] ?? null) ?: null,
            'horaire_travail_id' => $donnees['horaire_travail_id'] ?? null,
        ]);

        // Des passages attendaient peut-etre ce numero.
        $rattaches = $reception->rattacher($user->refresh());

        return back()->with('status', $rattaches > 0
            ? trans_choice('{1}Présence enregistrée : un passage en attente lui est rattaché.|[2,*]Présence enregistrée : :n passages en attente lui sont rattachés.', $rattaches, ['n' => $rattaches])
            : __('Réglages de présence enregistrés.'));
    }

    /**
     * Ce que la fiche de l'agent montre de sa presence, pour un mois.
     *
     * @return array<string, mixed>
     */
    public function pourLaFiche(User $user, ?string $mois): array
    {
        $date = preg_match('/^\d{4}-\d{2}$/', (string) $mois) === 1
            ? CarbonImmutable::parse($mois.'-01')
            : PresenceQuotidienne::maintenant()->startOfMonth();

        [$du, $au] = CalculPresence::bornesDuMois($date->month, $date->year);
        $jours = $this->calcul->jours($user, $du, $au);
        $horaire = $this->calcul->horaireDe($user);

        return [
            'mois' => $date->format('Y-m'),
            'moisLibelle' => $date->locale('fr')->translatedFormat('F Y'),
            'jours' => $jours,
            'synthese' => $this->calcul->resumer($jours, $horaire),
            'horaire' => $horaire->toUiArray() + ['propre' => $user->horaire_travail_id !== null],
            'identifiants' => [
                'numeroPointeuse' => $user->numero_pointeuse,
                'numeroCarte' => $user->numero_carte,
                // Ce que l'appareil attend si rien n'est saisi.
                'numeroDeduit' => $user->numeroDansLaPointeuse(),
                'horaireId' => $user->horaire_travail_id,
            ],
            'horaires' => HoraireTravail::orderBy('nom')->get()->map(fn ($h) => ['id' => $h->id, 'nom' => $h->nom])->all(),
            'justifications' => $user->justificationsAbsence()->with('decideur')->orderByDesc('du')->limit(10)->get()
                ->map(fn (JustificationAbsence $j) => $j->toUiArray())->all(),
        ];
    }

    // ---------------------------------------------------------------- outils

    /** @return array<int, array<string, mixed>> */
    private function lignesDuRegistre(Request $request, int $mois, int $annee, ?int $employeur): array
    {
        [$du, $au] = CalculPresence::bornesDuMois($mois, $annee);
        $personnel = $this->personnel($request, $employeur);
        $calcules = $this->calcul->pourPlusieurs($personnel, $du, $au);

        return $personnel->map(fn (User $u) => $this->identite($u) + [
            'jours' => array_map(fn ($j) => [
                'statut' => $j['statut'],
                'arrivee' => $j['arrivee'],
                'sortie' => $j['sortie'],
                'retard' => $j['retard'],
                'justification' => $j['justification'],
            ], $calcules[$u->id]),
            'synthese' => $this->calcul->resumer($calcules[$u->id], $this->calcul->horaireDe($u)),
        ])->sortBy('nom')->values()->all();
    }

    /** @return list<array{numero: int, date: string, semaine: string, weekEnd: bool}> */
    private function joursDuMois(int $mois, int $annee): array
    {
        [$du, $au] = CalculPresence::bornesDuMois($mois, $annee);
        $jours = [];

        for ($jour = CarbonImmutable::parse($du); $jour->toDateString() <= $au; $jour = $jour->addDay()) {
            $jours[] = [
                'numero' => $jour->day,
                'date' => $jour->toDateString(),
                'semaine' => ['L', 'M', 'M', 'J', 'V', 'S', 'D'][$jour->dayOfWeekIso - 1],
                'weekEnd' => $jour->dayOfWeekIso >= 6,
            ];
        }

        return $jours;
    }

    /**
     * Le personnel suivi : du perimetre, et de l'employeur choisi.
     *
     * @return Collection<int, User>
     */
    private function personnel(Request $request, ?int $employeur): Collection
    {
        return User::duPersonnel()
            ->where('status', 'active')
            ->duPerimetreRh($this->perimetre($request))
            ->when($employeur, fn ($q, $id) => $q->duPerimetreRh([$id]))
            ->with(['horaireTravail', 'employeur.horaireTravail'])
            ->orderBy('lastname')->orderBy('name')
            ->get();
    }

    /** @return array<string, mixed> */
    private function identite(User $u): array
    {
        return [
            'userId' => $u->id,
            'nom' => $u->nomOfficiel() ?: $u->fullName(),
            'matricule' => $u->matricule,
            'employeur' => $u->employeurDeRattachement()?->sigle,
            'photoUrl' => $u->avatarUrl(),
            'initiales' => $u->initials(),
        ];
    }

    private function employeurFiltre(Request $request): ?int
    {
        $id = $request->query('employeur');

        if (! $id) {
            return null;
        }

        $this->verifierEntite($request, (int) $id);

        return (int) $id;
    }

    /** @return list<array{id: int, sigle: string}> */
    private function employeurs(Request $request): array
    {
        $perimetre = $this->perimetre($request);

        return Employeur::when($perimetre !== null, fn ($q) => $q->whereIn('id', $perimetre))
            ->orderBy('sigle')->get()
            ->map(fn (Employeur $e) => ['id' => $e->id, 'sigle' => $e->sigle])->all();
    }

    /** @return array{0: int, 1: int} */
    private function mois(Request $request): array
    {
        $maintenant = PresenceQuotidienne::maintenant();
        $mois = (int) ($request->query('mois') ?: $maintenant->month);
        $annee = (int) ($request->query('annee') ?: $maintenant->year);

        abort_unless($mois >= 1 && $mois <= 12 && $annee >= 2000 && $annee <= $maintenant->year + 1, 404);

        return [$mois, $annee];
    }

    private function date(mixed $valeur): ?string
    {
        return is_string($valeur) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur) === 1 ? $valeur : null;
    }
}
