<?php

namespace App\Http\Controllers\Modules\Personnel;

use App\Http\Controllers\Concerns\ServesModule;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Badgeage;
use App\Models\Employeur;
use App\Models\HoraireTravail;
use App\Models\Pointeuse;
use App\Models\ReglagePresence;
use App\Models\User;
use App\Services\Presence\ReceptionPointeuse;
use App\Services\Presence\ReseauEtablissement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ce qui fait tourner le controle de presence : les pointeuses, les
 * horaires de travail, et les reglages.
 *
 * Une pointeuse se gere dans le perimetre de son employeur ; une pointeuse
 * sans employeur, et les reglages communs (reseaux du pointage manuel,
 * retenue pour absences), sont l'affaire du pilote du module — un
 * administrateur du portail ou la DRH.
 */
class ReglagesPresenceController extends Controller
{
    use ServesModule;

    public const MODULE = 'personnel';

    // ---------------------------------------------------------- pointeuses

    public function pointeuses(Request $request, ReseauEtablissement $reseau): Response
    {
        $this->autoriserGestion($request->user());

        $perimetre = $this->perimetre($request);
        $pilote = $this->estPilote($request->user());

        $pointeuses = Pointeuse::with('employeur')
            ->when(! $pilote, fn ($q) => $q->whereIn('employeur_id', $perimetre ?? []))
            ->orderBy('nom')->get();

        /*
         * Les passages restes sans titulaire : un numero que personne ne
         * porte encore. On les regroupe par numero, le plus recent d'abord —
         * c'est la personne qu'on cherche, pas chacun de ses passages.
         */
        $orphelins = Badgeage::nonRattaches()->with('pointeuse')
            ->whereIn('pointeuse_id', $pointeuses->pluck('id'))
            ->orWhere(fn ($q) => $q->whereNull('user_id')->whereNull('pointeuse_id')->when(! $pilote, fn ($sous) => $sous->whereRaw('1 = 0')))
            ->latest('horodatage')->limit(200)->get()
            ->unique(fn (Badgeage $b) => $b->numero_employe ?? 'carte:'.$b->numero_carte)
            ->take(30)->values();

        $reglages = ReglagePresence::actuels();

        return Inertia::render('modules/personnel/controle/pointeuses', [
            'pointeuses' => $pointeuses->map(fn (Pointeuse $p) => $p->toUiArray(avecJeton: true) + [
                'badgeagesDuJour' => $p->badgeages()->whereDate('jour', now(config('presence.fuseau'))->toDateString())->count(),
            ])->all(),
            'orphelins' => $orphelins->map(fn (Badgeage $b) => $b->toUiArray() + [
                'passages' => Badgeage::nonRattaches()
                    ->when($b->numero_employe, fn ($q, $n) => $q->where('numero_employe', $n), fn ($q) => $q->where('numero_carte', $b->numero_carte))
                    ->count(),
            ])->all(),
            'agents' => User::duPersonnel()->where('status', 'active')->duPerimetreRh($perimetre)
                ->orderBy('lastname')->orderBy('name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'nom' => $u->fullName(), 'matricule' => $u->matricule, 'numero' => $u->numeroDansLaPointeuse()])
                ->all(),
            'employeurs' => Employeur::when(! $pilote, fn ($q) => $q->whereIn('id', $perimetre ?? []))
                ->orderBy('sigle')->get()->map(fn (Employeur $e) => ['id' => $e->id, 'sigle' => $e->sigle])->all(),
            'estPilote' => $pilote,
            'reglages' => $pilote ? [
                'reseaux' => (string) $reglages->reseaux_autorises,
                'reseauxEnv' => (array) config('presence.reseaux_autorises', []),
                'proposerRetenue' => (bool) $reglages->proposer_retenue_absences,
            ] : null,
            // De quoi verifier la liste sans quitter l'ecran.
            'votreAdresse' => $request->ip(),
            'votreAdresseAutorisee' => $reseau->autorise($request->ip()),
            'reseauConfigure' => $reseau->estConfigure(),
            'peutGerer' => true,
        ]);
    }

    public function storePointeuse(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $this->reglesPointeuse($request);
        $this->verifierEmployeurDePointeuse($request, $donnees['employeur_id'] ?? null);

        $pointeuse = Pointeuse::create($donnees + ['actif' => true]);

        return back()->with('status', __('Pointeuse « :nom » ajoutée : copiez son adresse dans l’appareil.', ['nom' => $pointeuse->nom]));
    }

    public function updatePointeuse(Request $request, Pointeuse $pointeuse): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEmployeurDePointeuse($request, $pointeuse->employeur_id);

        $donnees = $this->reglesPointeuse($request) + ['actif' => $request->boolean('actif', true)];
        $this->verifierEmployeurDePointeuse($request, $donnees['employeur_id'] ?? null);

        $pointeuse->update($donnees);

        return back()->with('status', __('Pointeuse mise à jour.'));
    }

    /**
     * Un nouveau jeton : l'ancienne adresse cesse aussitot d'etre acceptee.
     * A faire si l'adresse a fuite — et a reporter dans l'appareil.
     */
    public function nouveauJeton(Request $request, Pointeuse $pointeuse): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEmployeurDePointeuse($request, $pointeuse->employeur_id);

        $pointeuse->update(['jeton' => Pointeuse::nouveauJeton()]);

        return back()->with('status', __('Nouvelle adresse générée : reportez-la dans la pointeuse, l’ancienne est refusée.'));
    }

    public function destroyPointeuse(Request $request, Pointeuse $pointeuse): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEmployeurDePointeuse($request, $pointeuse->employeur_id);

        // Les passages restent : ils ont fait la presence de jours passes.
        $pointeuse->delete();

        return back()->with('status', __('Pointeuse retirée. Ses passages restent dans l’historique.'));
    }

    /**
     * Designe la personne derriere un numero inconnu : le numero (ou la
     * carte) lui est attribue, et tous ses passages en attente la suivent.
     */
    public function associer(Request $request, Badgeage $badgeage, ReceptionPointeuse $reception): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        if ($badgeage->pointeuse) {
            $this->verifierEmployeurDePointeuse($request, $badgeage->pointeuse->employeur_id);
        }

        $donnees = $request->validate(['user_id' => ['required', 'exists:users,id']]);
        $personne = User::findOrFail($donnees['user_id']);
        $this->verifierPersonne($request, $personne);

        abort_if($badgeage->user_id !== null, 422, __('Ce passage a déjà un titulaire.'));

        if ($badgeage->numero_employe !== null) {
            $occupe = User::where('numero_pointeuse', $badgeage->numero_employe)->whereKeyNot($personne->id)->exists();

            if ($occupe) {
                return back()->withErrors(['associer' => __('Le numéro :n est déjà attribué à une autre personne.', ['n' => $badgeage->numero_employe])]);
            }

            if ($personne->numeroDansLaPointeuse() !== $badgeage->numero_employe) {
                $personne->update(['numero_pointeuse' => $badgeage->numero_employe]);
            }
        } else {
            $occupe = User::where('numero_carte', $badgeage->numero_carte)->whereKeyNot($personne->id)->exists();

            if ($occupe) {
                return back()->withErrors(['associer' => __('Cette carte est déjà attribuée à une autre personne.')]);
            }

            $personne->update(['numero_carte' => $badgeage->numero_carte]);
        }

        $rattaches = $reception->rattacher($personne->refresh());

        return back()->with('status', trans_choice(
            '{0}Numéro attribué.|{1}Numéro attribué : un passage rattaché à :nom.|[2,*]Numéro attribué : :n passages rattachés à :nom.',
            $rattaches,
            ['n' => $rattaches, 'nom' => $personne->fullName()],
        ));
    }

    /** Les reseaux du pointage manuel et la retenue pour absences. */
    public function reglages(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        abort_unless($this->estPilote($request->user()), 403, __('Ces réglages sont réservés à la DRH et aux administrateurs.'));

        $donnees = $request->validate([
            'reseaux' => ['nullable', 'string', 'max:2000'],
            'proposer_retenue' => ['boolean'],
        ]);

        $entrees = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($donnees['reseaux'] ?? '')) ?: [])));
        $invalides = array_filter($entrees, fn ($e) => ! ReseauEtablissement::entreeValable($e));

        if ($invalides !== []) {
            return back()->withErrors(['reseaux' => __('Adresse ou plage invalide : :liste.', ['liste' => implode(', ', $invalides)])]);
        }

        $reglages = ReglagePresence::actuels();
        $reglages->fill([
            'reseaux_autorises' => implode("\n", $entrees) ?: null,
            'proposer_retenue_absences' => (bool) ($donnees['proposer_retenue'] ?? false),
        ])->save();

        return back()->with('status', __('Réglages de présence enregistrés.'));
    }

    // ------------------------------------------------------------ horaires

    public function horaires(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        $perimetre = $this->perimetre($request);

        return Inertia::render('modules/personnel/controle/horaires', [
            'horaires' => HoraireTravail::withCount('agents')->with('employeurs')->orderByDesc('par_defaut')->orderBy('nom')->get()
                ->map(fn (HoraireTravail $h) => $h->toUiArray())->all(),
            'employeurs' => Employeur::when($perimetre !== null, fn ($q) => $q->whereIn('id', $perimetre))
                ->orderBy('sigle')->get()
                ->map(fn (Employeur $e) => ['id' => $e->id, 'sigle' => $e->sigle, 'nom' => $e->nom, 'horaireId' => $e->horaire_travail_id])->all(),
            'horaireConfiguration' => HoraireTravail::deLaConfiguration()->toUiArray(),
            'jours' => HoraireTravail::JOURS,
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    public function storeHoraire(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $this->enregistrerHoraire(new HoraireTravail, $this->reglesHoraire($request));

        return back()->with('status', __('Horaire enregistré.'));
    }

    public function updateHoraire(Request $request, HoraireTravail $horaire): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $this->enregistrerHoraire($horaire, $this->reglesHoraire($request));

        return back()->with('status', __('Horaire mis à jour.'));
    }

    public function destroyHoraire(Request $request, HoraireTravail $horaire): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        // Ceux qui le suivaient retombent sur l'horaire de leur employeur,
        // ou sur celui par defaut (cle etrangere « null on delete »).
        $horaire->delete();

        return back()->with('status', __('Horaire supprimé.'));
    }

    /** L'horaire que suit tout le personnel d'un employeur, sauf horaire propre. */
    public function horaireEmployeur(Request $request, Employeur $employeur): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $employeur->id);

        $donnees = $request->validate(['horaire_travail_id' => ['nullable', 'exists:horaires_travail,id']]);
        $employeur->update(['horaire_travail_id' => $donnees['horaire_travail_id'] ?? null]);

        return back()->with('status', __('Horaire de :sigle enregistré.', ['sigle' => $employeur->sigle]));
    }

    // ---------------------------------------------------------------- outils

    /**
     * Le pilote du module : un administrateur du portail, ou la DRH.
     */
    private function estPilote(User $utilisateur): bool
    {
        if ($utilisateur->isAdmin()) {
            return true;
        }

        $pivot = $this->module()?->users()->where('users.id', $utilisateur->id)->first()?->pivot;

        return in_array('drh', Application::pivotRoles($pivot), true);
    }

    /** Une pointeuse sans employeur ne releve que du pilote. */
    private function verifierEmployeurDePointeuse(Request $request, ?int $employeurId): void
    {
        if ($this->estPilote($request->user())) {
            return;
        }

        $this->verifierEntite($request, $employeurId);
    }

    /** @return array<string, mixed> */
    private function reglesPointeuse(Request $request): array
    {
        return $request->validate([
            'nom' => ['required', 'string', 'max:120'],
            'modele' => ['nullable', 'string', 'max:120'],
            'numero_serie' => ['nullable', 'string', 'max:120'],
            'employeur_id' => ['nullable', 'exists:employeurs,id'],
            // Adresse sur le reseau du site, pour le rattrapage : http(s)://ip
            'adresse_locale' => ['nullable', 'url:http,https', 'max:255'],
        ]);
    }

    /** @return array<string, mixed> */
    private function reglesHoraire(Request $request): array
    {
        return $request->validate([
            'nom' => ['required', 'string', 'max:120'],
            'heure_arrivee' => ['required', 'date_format:H:i'],
            'heure_depart' => ['required', 'date_format:H:i', 'after:heure_arrivee'],
            'tolerance_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'jours_ouvres' => ['required', 'array', 'min:1'],
            'jours_ouvres.*' => ['integer', Rule::in(array_keys(HoraireTravail::JOURS))],
            'par_defaut' => ['boolean'],
        ], [
            'heure_depart.after' => __('Le départ doit suivre l’arrivée.'),
            'jours_ouvres.required' => __('Cochez au moins un jour travaillé.'),
        ]);
    }

    /** Un seul horaire par defaut : en designer un retire la marque aux autres. */
    private function enregistrerHoraire(HoraireTravail $horaire, array $donnees): void
    {
        DB::transaction(function () use ($horaire, $donnees) {
            $donnees['jours_ouvres'] = array_values(array_unique(array_map('intval', $donnees['jours_ouvres'])));
            sort($donnees['jours_ouvres']);
            $donnees['par_defaut'] = (bool) ($donnees['par_defaut'] ?? false);

            if ($donnees['par_defaut']) {
                HoraireTravail::where('par_defaut', true)->whereKeyNot($horaire->id ?? 0)->update(['par_defaut' => false]);
            }

            $horaire->fill($donnees)->save();
        });
    }
}
