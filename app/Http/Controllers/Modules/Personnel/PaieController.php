<?php

namespace App\Http\Controllers\Modules\Personnel;

use App\Http\Controllers\Concerns\ServesModule;
use App\Http\Controllers\Controller;
use App\Models\Ajustement;
use App\Models\Bulletin;
use App\Models\Contrat;
use App\Models\Employeur;
use App\Models\User;
use App\Services\BulletinPdf;
use App\Services\CourrielsPortail;
use App\Services\PaieService;
use App\Services\Presence\CalculPresence;
use App\Services\Presence\RetenueAbsences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Paie du mois : preparation des bulletins, ajustements exceptionnels, puis
 * validation et mise en paiement.
 */
class PaieController extends Controller
{
    use ServesModule;

    public const MODULE = 'personnel';

    public function index(Request $request, PaieService $paie): Response
    {
        $this->autoriserAcces($request->user());

        $mois = $this->mois($request);
        $annee = $this->annee($request);
        $employeurId = $request->query('employeur') ? (int) $request->query('employeur') : null;
        $statut = $request->query('statut');
        $perimetre = $this->perimetre($request);

        $bulletins = Bulletin::query()
            ->avecTitulaire()
            ->with(['agent.user', 'employeur', 'contrat.agent.user'])
            ->where('mois', $mois)->where('annee', $annee)
            ->when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
            ->when($employeurId, fn ($q) => $q->where('employeur_id', $employeurId))
            ->when(in_array($statut, ['brouillon', 'valide', 'paye'], true), fn ($q) => $q->where('statut', $statut))
            ->get()
            ->sortBy(fn (Bulletin $b) => mb_strtolower((string) $b->agent?->user?->fullName()))
            ->values()
            ->map(fn (Bulletin $b) => $b->toUiArray())
            ->all();

        return Inertia::render('modules/personnel/paie/index', [
            'periode' => ['mois' => $mois, 'annee' => $annee],
            'moisLibelles' => Bulletin::MOIS,
            'bulletins' => $bulletins,
            'filtres' => ['employeur' => $employeurId, 'statut' => $statut],
            'employeurs' => Employeur::where('actif', true)
                ->when($perimetre !== null, fn ($q) => $q->whereIn('id', $perimetre))
                ->orderBy('sigle')->get()
                ->map(fn ($e) => $e->toUiArray())->all(),
            'masse' => $paie->masseSalariale($mois, $annee, $employeurId, $perimetre),
            'repartition' => [
                'brouillon' => $this->compter($mois, $annee, 'brouillon', $employeurId, $perimetre),
                'valide' => $this->compter($mois, $annee, 'valide', $employeurId, $perimetre),
                'paye' => $this->compter($mois, $annee, 'paye', $employeurId, $perimetre),
            ],
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    /**
     * Registre des bulletins, toutes periodes confondues : c'est ici qu'on
     * retrouve un bulletin ancien, par agent, par employeur ou par annee.
     */
    public function registre(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        $recherche = trim((string) $request->query('q'));
        $annee = $request->query('annee');
        $employeurId = $request->query('employeur') ? (int) $request->query('employeur') : null;
        $statut = $request->query('statut');
        $perimetre = $this->perimetre($request);

        $bulletins = Bulletin::query()
            ->avecTitulaire()
            ->with(['agent.user', 'employeur', 'contrat.agent.user'])
            ->when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
            ->when($annee, fn ($q) => $q->where('annee', (int) $annee))
            ->when($employeurId, fn ($q) => $q->where('employeur_id', $employeurId))
            ->when(in_array($statut, ['brouillon', 'valide', 'paye'], true), fn ($q) => $q->where('statut', $statut))
            // La recherche suit aussi le contrat : un bulletin qui a perdu son
            // lien direct au dossier reste trouvable par le nom de l'agent.
            ->when($recherche !== '', function ($q) use ($recherche) {
                $parNom = fn ($u) => $u
                    ->where('name', 'like', "%{$recherche}%")
                    ->orWhere('lastname', 'like', "%{$recherche}%")
                    ->orWhere('matricule', 'like', "%{$recherche}%");

                $q->where(fn ($sub) => $sub
                    ->whereHas('agent.user', $parNom)
                    ->orWhereHas('contrat.agent.user', $parNom));
            })
            ->orderByDesc('annee')->orderByDesc('mois')->orderBy('id')
            ->paginate(30)->withQueryString()
            ->through(fn (Bulletin $b) => $b->toUiArray());

        return Inertia::render('modules/personnel/paie/bulletins', [
            'bulletins' => $bulletins,
            'filtres' => ['q' => $recherche, 'annee' => $annee, 'employeur' => $employeurId, 'statut' => $statut],
            'employeurs' => Employeur::when($perimetre !== null, fn ($q) => $q->whereIn('id', $perimetre))
                ->orderBy('sigle')->get()->map(fn ($e) => $e->toUiArray())->all(),
            'annees' => Bulletin::when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
                ->distinct()->orderByDesc('annee')->pluck('annee')->all(),
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    public function show(Request $request, Bulletin $bulletin, RetenueAbsences $retenue): Response
    {
        $this->autoriserAcces($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        $bulletin->load(['agent.user', 'employeur', 'contrat.agent.user', 'contrat.echelon.categorie', 'contrat.profil']);

        return Inertia::render('modules/personnel/paie/bulletin', [
            'bulletin' => $bulletin->toUiArray(),
            'contrat' => $bulletin->contrat?->toUiArray(),
            'employeur' => $bulletin->employeur?->toUiArray(),
            'agent' => $bulletin->agent?->toUiArray(),
            'ajustements' => Ajustement::where('contrat_id', $bulletin->contrat_id)
                ->where('mois', $bulletin->mois)->where('annee', $bulletin->annee)
                ->get()->map(fn (Ajustement $a) => $a->toUiArray())->all(),
            // La presence du mois, pour lire le bulletin en connaissance de
            // cause. Elle n'y retient rien d'elle-meme.
            'presence' => $bulletin->agent?->user
                ? app(CalculPresence::class)->synthese($bulletin->agent->user, (int) $bulletin->mois, (int) $bulletin->annee)
                : null,
            'retenueAbsences' => $this->peutGerer($request->user()) ? $retenue->proposition($bulletin) : null,
            'retenueAbsencesActivee' => RetenueAbsences::estActivee(),
            'peutGerer' => $this->peutGerer($request->user()),
        ]);
    }

    /**
     * Pose sur le brouillon la retenue que propose le controle de presence.
     *
     * Rien ne se retient sans ce geste : le reglage doit etre active, et le
     * gestionnaire doit le demander, bulletin par bulletin. Le montant est
     * recalcule ici, jamais repris du formulaire.
     */
    public function retenueAbsences(Request $request, Bulletin $bulletin, RetenueAbsences $retenue, PaieService $paie): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        $bulletin->load(['agent.user', 'contrat.echelon', 'contrat.profil.echelon']);
        $proposition = $retenue->proposition($bulletin);

        if ($proposition === null) {
            return back()->withErrors(['ajustement' => __('Aucune retenue pour absences à proposer sur ce bulletin.')]);
        }

        $bulletin->contrat->ajustements()->create([
            'mois' => $bulletin->mois,
            'annee' => $bulletin->annee,
            'type' => 'retenue',
            'mode' => 'fixe',
            'libelle' => $proposition['libelle'],
            'montant' => $proposition['montant'],
            'motif' => $proposition['motif'],
            'saisi_par' => $request->user()->id,
        ]);

        $paie->recalculer($bulletin);

        return back()->with('status', __('Retenue pour absences ajoutée au brouillon.'));
    }

    /** Prepare les bulletins du mois pour un employeur, ou pour tous. */
    public function generer(Request $request, PaieService $paie): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $request->validate([
            'mois' => ['required', 'integer', 'min:1', 'max:12'],
            'annee' => ['required', 'integer', 'min:2000', 'max:'.(date('Y') + 1)],
            'employeur_id' => ['nullable', 'exists:employeurs,id'],
            // « manquants » ne cree que ce qui manque et laisse les
            // brouillons deja prepares tels quels.
            'mode' => ['nullable', Rule::in(['complet', 'manquants'])],
        ]);

        // `nullable` ne renvoie pas la cle quand le champ est absent : sans
        // employeur designe, on prepare la paie de tout le groupe.
        $choisi = $donnees['employeur_id'] ?? null;
        $seulementLesManquants = ($donnees['mode'] ?? 'complet') === 'manquants';

        $perimetre = $this->perimetre($request);

        if ($choisi) {
            $this->verifierEntite($request, (int) $choisi);
        }

        $employeurs = $choisi
            ? Employeur::where('id', $choisi)->get()
            : Employeur::where('actif', true)
                ->when($perimetre !== null, fn ($q) => $q->whereIn('id', $perimetre))
                ->get();

        $total = ['crees' => 0, 'recalcules' => 0, 'ignores' => 0, 'sans_remuneration' => 0];

        try {
            foreach ($employeurs as $employeur) {
                $prepares = $paie->genererMois(
                    $employeur, $donnees['mois'], $donnees['annee'], $seulementLesManquants
                );

                foreach ($prepares as $cle => $valeur) {
                    $total[$cle] += $valeur;
                }
            }
        } catch (RuntimeException $e) {
            return back()->withErrors(['paie' => $e->getMessage()]);
        }

        if ($seulementLesManquants) {
            return back()->with('status', trans_choice(
                '{0}Aucun bulletin ne manquait : rien n’a changé.'
                .'|{1}1 bulletin ajouté ; les :intacts autres sont restés intacts.'
                .'|[2,*]:crees bulletins ajoutés ; les :intacts autres sont restés intacts.',
                $total['crees'],
                ['crees' => $total['crees'], 'intacts' => $total['ignores']],
            ));
        }

        // Les contrats sans remuneration sont comptes par le service, mais
        // ne sont pas annonces : la RH les voit a l'ecran du personnel, et
        // une alerte a chaque preparation n'apportait rien.
        return back()->with('status', trans_choice(
            '{0}Aucun bulletin à préparer.|[1,*]:crees bulletin(s) préparé(s), :recalcules recalculé(s), :ignores déjà figé(s).',
            $total['crees'] + $total['recalcules'] + $total['ignores'],
            ['crees' => $total['crees'], 'recalcules' => $total['recalcules'], 'ignores' => $total['ignores']],
        ));
    }

    public function recalculer(Request $request, Bulletin $bulletin, PaieService $paie): RedirectResponse
    {
        return $this->agir($request, $bulletin, fn () => $paie->recalculer($bulletin), __('Bulletin recalculé.'));
    }

    public function valider(Request $request, Bulletin $bulletin, PaieService $paie): RedirectResponse
    {
        return $this->agir(
            $request,
            $bulletin,
            fn () => $paie->valider($bulletin, $request->user()->id),
            __('Bulletin validé.')
        );
    }

    public function payer(Request $request, Bulletin $bulletin, PaieService $paie): RedirectResponse
    {
        return $this->agir(
            $request,
            $bulletin,
            function () use ($paie, $bulletin, $request) {
                $paie->payer($bulletin, $request->user()->id);
                $this->annoncerLePaiement($bulletin);
            },
            __('Bulletin marqué payé.')
        );
    }

    /**
     * Previent le titulaire que son bulletin est disponible.
     *
     * L'envoi ne porte aucun montant et ne doit jamais faire echouer la
     * paie : CourrielsPortail avale ses propres pannes et les journalise.
     */
    private function annoncerLePaiement(Bulletin $bulletin): void
    {
        $courriels = app(CourrielsPortail::class);
        $courriel = $courriels->pourBulletin($bulletin);

        if ($courriel !== null) {
            $courriels->envoyerA($bulletin->agent?->user, $courriel);
        }
    }

    /** Renvoie l'annonce, quand le premier message s'est perdu. */
    public function relancer(Request $request, Bulletin $bulletin): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        if ($bulletin->statut !== 'paye') {
            return back()->withErrors([
                'paie' => __('Ce bulletin n’est pas encore payé : il n’y a rien à annoncer.'),
            ]);
        }

        $this->annoncerLePaiement($bulletin);

        return back()->with('status', __('Message renvoyé.'));
    }

    /** Valide, ou met en paiement, toute une selection d'un coup. */
    public function traiterLot(Request $request, PaieService $paie): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $request->validate([
            'action' => ['required', Rule::in(['valider', 'payer', 'supprimer'])],
            'bulletins' => ['required', 'array', 'min:1'],
            'bulletins.*' => ['integer', 'exists:bulletins,id'],
        ]);

        $faits = 0;
        $refus = [];

        $perimetre = $this->perimetre($request);

        $selection = Bulletin::whereIn('id', $donnees['bulletins'])
            ->when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
            ->with('agent.user')->get();

        foreach ($selection as $bulletin) {
            try {
                match ($donnees['action']) {
                    'valider' => $paie->valider($bulletin, $request->user()->id),
                    'payer' => tap(
                        $paie->payer($bulletin, $request->user()->id),
                        fn () => $this->annoncerLePaiement($bulletin)
                    ),
                    'supprimer' => $this->effacer($bulletin, $request->user()),
                };
                $faits++;
            } catch (RuntimeException $e) {
                $refus[] = ($bulletin->agent?->user?->fullName() ?? '#'.$bulletin->id).' : '.$e->getMessage();
            }
        }

        if ($refus !== []) {
            return back()
                ->with('status', __(':n bulletin(s) traité(s).', ['n' => $faits]))
                ->withErrors(['paie' => implode(' ', array_slice($refus, 0, 3))]);
        }

        return back()->with('status', __(':n bulletin(s) traité(s).', ['n' => $faits]));
    }

    /**
     * Supprime un bulletin, quel que soit son statut.
     *
     * Un mois mal prepare doit pouvoir etre refait : rien n'est verrouille.
     * La suppression est tracee dans le journal, seule memoire qu'il en
     * reste, et l'employe perd aussitot ce bulletin dans « Mes bulletins ».
     * Les ajustements du mois survivent : ils se reappliquent a la
     * regeneration.
     */
    public function destroy(Request $request, Bulletin $bulletin): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        // On ne revient sur la page precedente que si elle existe encore :
        // supprime depuis sa propre page, le bulletin n'a plus de page, et on
        // retombe sur le mois. Depuis une liste, on y reste.
        $saPage = parse_url(route('personnel.paie.bulletin', $bulletin), PHP_URL_PATH);
        $venait = parse_url((string) url()->previous(), PHP_URL_PATH);

        $retour = $venait === $saPage
            ? redirect()->route('personnel.paie.index', ['mois' => $bulletin->mois, 'annee' => $bulletin->annee])
            : back();

        $this->effacer($bulletin, $request->user());

        return $retour->with('status', __('Bulletin supprimé.'));
    }

    /**
     * Vide toute une periode : de quoi recommencer une paie ratee d'un geste,
     * au lieu de supprimer les bulletins un par un.
     */
    public function viderMois(Request $request): RedirectResponse
    {
        $this->autoriserGestion($request->user());

        $donnees = $request->validate([
            'mois' => ['required', 'integer', 'min:1', 'max:12'],
            'annee' => ['required', 'integer', 'min:2000', 'max:'.(date('Y') + 1)],
            'employeur_id' => ['nullable', 'exists:employeurs,id'],
            // Garde-fou : on ne vide pas un mois paye sans le dire.
            'inclure_payes' => ['nullable', 'boolean'],
        ]);

        $choisi = $donnees['employeur_id'] ?? null;

        if ($choisi) {
            $this->verifierEntite($request, (int) $choisi);
        }

        $perimetre = $this->perimetre($request);

        $bulletins = Bulletin::where('mois', $donnees['mois'])->where('annee', $donnees['annee'])
            ->when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
            ->when($choisi, fn ($q) => $q->where('employeur_id', $choisi))
            ->when(! ($donnees['inclure_payes'] ?? false), fn ($q) => $q->where('statut', '!=', 'paye'))
            ->get();

        if ($bulletins->isEmpty()) {
            return back()->withErrors(['paie' => __('Aucun bulletin à supprimer pour cette période.')]);
        }

        foreach ($bulletins as $bulletin) {
            $this->effacer($bulletin, $request->user());
        }

        return back()->with('status', trans_choice(
            '{1}1 bulletin supprimé.|[2,*]:n bulletins supprimés.',
            $bulletins->count(),
            ['n' => $bulletins->count()],
        ));
    }

    /** Efface le bulletin en laissant une trace dans le journal. */
    private function effacer(Bulletin $bulletin, User $auteur): void
    {
        Log::info('Bulletin supprimé', [
            'bulletin' => $bulletin->id,
            'periode' => $bulletin->periode(),
            'employeur' => $bulletin->employeur_id,
            'agent' => $bulletin->agent_id,
            'statut' => $bulletin->statut,
            'net' => (float) $bulletin->salaire_net,
            'par' => $auteur->id,
        ]);

        $bulletin->delete();
    }

    /**
     * Le bulletin en PDF, tel que le salarie le recevra.
     *
     * `?apercu=1` le sert en ligne pour la previsualisation ; sans ce drapeau
     * le navigateur propose de l'enregistrer. Le document est le meme des
     * deux cotes : c'est BulletinPdf qui le fabrique.
     */
    public function pdf(Request $request, Bulletin $bulletin, BulletinPdf $pdf): SymfonyResponse|RedirectResponse
    {
        $this->autoriserAcces($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        try {
            return $pdf->reponse(
                $bulletin,
                $request->boolean('apercu'),
                $bulletin->statut === 'brouillon'
                    ? 'Bulletin provisoire : il peut encore être recalculé avant validation.'
                    : null,
            );
        } catch (\Throwable $erreur) {
            // Une panne du moteur rendait une page blanche d'erreur serveur,
            // qui n'apprend rien. On la journalise et on la ramene a l'ecran.
            Log::error('Bulletin PDF impossible à produire', [
                'bulletin' => $bulletin->id,
                'erreur' => $erreur::class,
                'message' => $erreur->getMessage(),
                'fichier' => $erreur->getFile().':'.$erreur->getLine(),
            ]);

            return back()->withErrors([
                'paie' => $request->user()?->isAdmin()
                    ? __('Le bulletin n’a pas pu être produit : :detail', [
                        'detail' => $erreur::class.' — '.$erreur->getMessage(),
                    ])
                    : __('Le bulletin n’a pas pu être produit. Signalez-le à l’administration du portail.'),
            ]);
        }
    }

    /**
     * Le bulletin qu'un contrat produirait, sans rien emettre.
     *
     * Jusqu'ici il fallait generer la paie du mois pour voir ce qu'un profil
     * de salaire donnait reellement. On peut desormais le lire des qu'il est
     * affecte, depuis la fiche de l'agent : meme moteur de calcul, meme
     * document, mais rien n'est enregistre et aucun mois n'est engage.
     */
    public function apercuContrat(Request $request, Contrat $contrat, PaieService $paie, BulletinPdf $pdf): SymfonyResponse|RedirectResponse
    {
        $this->autoriserAcces($request->user());

        $contrat->loadMissing(['agent.user', 'employeur.application', 'echelon.categorie', 'profil.echelon.categorie']);

        $this->verifierEntite($request, $contrat->employeur_id);

        if ($contrat->echelonApplique() === null) {
            return back()->withErrors([
                'paie' => __('Ce contrat n’a ni échelon ni profil de salaire : il n’y a pas de bulletin à montrer.'),
            ]);
        }

        $mois = (int) now()->month;
        $annee = (int) now()->year;
        $calcul = $paie->calculer($contrat, $mois, $annee);

        /*
         * Un bulletin qui n'ira jamais en base : il sert a dessiner le
         * document, et disparait avec la requete. Ses relations sont posees a
         * la main, puisqu'il n'a pas de cle pour les retrouver.
         */
        $modele = new Bulletin($calcul + [
            'contrat_id' => $contrat->id,
            'employeur_id' => $contrat->employeur_id,
            'agent_id' => $contrat->agent_id,
            'mois' => $mois,
            'annee' => $annee,
            'statut' => 'brouillon',
        ]);

        $modele->setRelation('contrat', $contrat);
        $modele->setRelation('agent', $contrat->agent);
        $modele->setRelation('employeur', $contrat->employeur);

        try {
            return $pdf->reponse(
                $modele,
                $request->boolean('apercu'),
                "Modèle calculé sur le profil de salaire en cours, pour {$modele->periode()}. "
                .'Aucun bulletin n’a été émis : les ajustements du mois y figurent, les prochains non.',
                modele: true,
            );
        } catch (\Throwable $erreur) {
            Log::error('Aperçu de bulletin impossible à produire', [
                'contrat' => $contrat->id,
                'erreur' => $erreur::class,
                'message' => $erreur->getMessage(),
            ]);

            return back()->withErrors([
                'paie' => __('L’aperçu n’a pas pu être produit. Signalez-le à l’administration du portail.'),
            ]);
        }
    }

    public function annoter(Request $request, Bulletin $bulletin): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        $bulletin->update($request->validate(['note' => ['nullable', 'string', 'max:1000']]));

        return back()->with('status', __('Note enregistrée.'));
    }

    // --------------------------------------------------------- ajustements

    public function storeAjustement(Request $request, Contrat $contrat, PaieService $paie): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $contrat->employeur_id);

        $donnees = $request->validate([
            'mois' => ['required', 'integer', 'min:1', 'max:12'],
            'annee' => ['required', 'integer', 'min:2000', 'max:'.(date('Y') + 1)],
            'type' => ['required', Rule::in(['bonus', 'retenue'])],
            'mode' => ['required', Rule::in(['fixe', 'pourcentage'])],
            'libelle' => ['required', 'string', 'max:255'],
            'montant' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'motif' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($donnees['mode'] === 'pourcentage' && $donnees['montant'] > 100) {
            return back()->withErrors(['montant' => __('Un pourcentage ne dépasse pas 100.')]);
        }

        $bulletin = Bulletin::where('contrat_id', $contrat->id)
            ->where('mois', $donnees['mois'])->where('annee', $donnees['annee'])->first();

        if ($bulletin && $bulletin->statut !== 'brouillon') {
            return back()->withErrors([
                'ajustement' => __('Le bulletin de cette période est déjà figé : reportez l’ajustement au mois suivant.'),
            ]);
        }

        $contrat->ajustements()->create($donnees + ['saisi_par' => $request->user()->id]);

        // Le brouillon du mois suit immediatement.
        if ($bulletin) {
            $paie->recalculer($bulletin);
        }

        return back()->with('status', __('Ajustement enregistré.'));
    }

    public function destroyAjustement(Request $request, Ajustement $ajustement, PaieService $paie): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $ajustement->contrat?->employeur_id);

        $bulletin = Bulletin::where('contrat_id', $ajustement->contrat_id)
            ->where('mois', $ajustement->mois)->where('annee', $ajustement->annee)->first();

        if ($bulletin && $bulletin->statut !== 'brouillon') {
            return back()->withErrors([
                'ajustement' => __('Le bulletin de cette période est figé : l’ajustement ne peut plus être retiré.'),
            ]);
        }

        $ajustement->delete();

        if ($bulletin) {
            $paie->recalculer($bulletin);
        }

        return back()->with('status', __('Ajustement supprimé.'));
    }

    private function agir(Request $request, Bulletin $bulletin, callable $action, string $message): RedirectResponse
    {
        $this->autoriserGestion($request->user());
        $this->verifierEntite($request, $bulletin->employeur_id);

        try {
            $action();
        } catch (RuntimeException $e) {
            return back()->withErrors(['paie' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    /** Nombre de bulletins d'un statut, dans le perimetre et le filtre courants. */
    private function compter(int $mois, int $annee, string $statut, ?int $employeurId, ?array $perimetre): int
    {
        return Bulletin::where('mois', $mois)->where('annee', $annee)
            ->when($perimetre !== null, fn ($q) => $q->whereIn('employeur_id', $perimetre))
            ->when($employeurId, fn ($q) => $q->where('employeur_id', $employeurId))
            ->where('statut', $statut)->count();
    }

    private function mois(Request $request): int
    {
        $mois = (int) ($request->query('mois') ?: now()->month);

        return $mois >= 1 && $mois <= 12 ? $mois : (int) now()->month;
    }

    private function annee(Request $request): int
    {
        $annee = (int) ($request->query('annee') ?: now()->year);

        return $annee >= 2000 && $annee <= (int) date('Y') + 1 ? $annee : (int) now()->year;
    }
}
