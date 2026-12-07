<?php

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Concerns\ServesModule;
use App\Http\Controllers\Controller;
use App\Models\JustificationAbsence;
use App\Models\Pointage;
use App\Models\User;
use App\Services\LecteurHikvision;
use App\Services\Presence\CalculPresence;
use App\Services\Presence\PresenceQuotidienne;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Arrivée / Départ : chacun consulte son propre historique de passages.
 *
 * Le lecteur annonce chaque passage ; on n'en garde qu'une arrivée (la plus
 * tôt) et un départ (le plus tard) par jour. L'écran est strictement
 * personnel : il ne montre que les passages de celui qui regarde.
 */
class MesPassagesController extends Controller
{
    use ServesModule;

    public const MODULE = 'arrivee_depart';

    public function index(Request $request, CalculPresence $calcul): Response
    {
        $this->autoriserAcces($request->user());

        $user = $request->user();
        $numero = LecteurHikvision::numeroDepuisMatricule($user->matricule);

        // Tous les passages de cette personne : par son compte, ou par le
        // numero que porte son matricule sur le lecteur.
        $base = Pointage::query()
            ->where(function ($q) use ($user, $numero) {
                $q->where('user_id', $user->id);
                if ($numero !== '') {
                    $q->orWhere('numero', $numero);
                }
            });

        // Une arrivee (la plus tot) et un depart (le plus tard) par jour, du
        // plus recent au plus ancien, trente par page.
        $passages = (clone $base)
            ->selectRaw('MIN(id) as id, numero, sens, '
                ."CASE WHEN sens = 'entree' THEN MIN(moment) ELSE MAX(moment) END as moment, "
                .'MAX(moyen) as moyen')
            ->groupBy('numero', 'sens', DB::raw('DATE(moment)'))
            ->orderByDesc('moment')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Pointage $p) => [
                'id' => $p->id,
                'jour' => $p->moment?->format('d/m/Y'),
                'heure' => $p->moment?->format('H:i'),
                'sens' => $p->sens,
                'moyen' => Pointage::MOYENS[$p->moyen] ?? $p->moyen,
            ]);

        $jour = fn ($q) => $q->distinct()->count(DB::raw('date(moment)'));

        return Inertia::render('modules/mes-passages/index', [
            'passages' => $passages,
            'resume' => [
                'jours' => $jour(clone $base),
                'arrivees' => $jour((clone $base)->where('sens', 'entree')),
                'departs' => $jour((clone $base)->where('sens', 'sortie')),
            ],
            'identite' => [
                'nom' => $user->fullName(),
                'matricule' => $user->matricule,
            ],
            /*
             * Mes presences : le mois vu par le controle de presence — les
             * memes regles que le registre de la RH, appliquees a soi seul.
             */
            'presence' => fn () => $this->monMois($user, $request->query('mois'), $calcul),
        ]);
    }

    /** @return array<string, mixed> */
    private function monMois(User $user, mixed $mois, CalculPresence $calcul): array
    {
        $debut = is_string($mois) && preg_match('/^\d{4}-\d{2}$/', $mois) === 1
            ? CarbonImmutable::parse($mois.'-01')
            : PresenceQuotidienne::maintenant()->startOfMonth();

        [$du, $au] = CalculPresence::bornesDuMois($debut->month, $debut->year);
        $jours = $calcul->jours($user, $du, $au);

        return [
            'mois' => $debut->format('Y-m'),
            'moisLibelle' => $debut->locale('fr')->translatedFormat('F Y'),
            'precedent' => $debut->subMonth()->format('Y-m'),
            'suivant' => $debut->addMonth()->lte(PresenceQuotidienne::maintenant()) ? $debut->addMonth()->format('Y-m') : null,
            'jours' => $jours,
            'synthese' => $calcul->resumer($jours, $calcul->horaireDe($user)),
            'horaire' => $calcul->horaireDe($user)->toUiArray(),
            'justifications' => $user->justificationsAbsence()->orderByDesc('du')->limit(10)->get()
                ->map(fn (JustificationAbsence $j) => $j->toUiArray())->all(),
        ];
    }
}
