<?php

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Concerns\ServesModule;
use App\Http\Controllers\Controller;
use App\Models\Pointage;
use App\Services\LecteurHikvision;
use Illuminate\Support\Carbon;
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

    private const JOURS_MAX = 366;

    public function index(Request $request): Response
    {
        $this->autoriserAcces($request->user());

        $user = $request->user();
        [$du, $au] = $this->periode($request);
        $numero = LecteurHikvision::numeroDepuisMatricule($user->matricule);

        // Les passages de cette personne : par son compte, ou par le numero
        // que porte son matricule sur le lecteur.
        $base = Pointage::query()
            ->whereBetween('moment', [$du.' 00:00:00', $au.' 23:59:59'])
            ->where(function ($q) use ($user, $numero) {
                $q->where('user_id', $user->id);
                if ($numero !== '') {
                    $q->orWhere('numero', $numero);
                }
            });

        // Une arrivee (la plus tot) et un depart (le plus tard) par jour.
        $passages = (clone $base)
            ->selectRaw('MIN(id) as id, numero, sens, '
                ."CASE WHEN sens = 'entree' THEN MIN(moment) ELSE MAX(moment) END as moment, "
                .'MAX(moyen) as moyen')
            ->groupBy('numero', 'sens', DB::raw('DATE(moment)'))
            ->orderByDesc('moment')
            ->paginate(31)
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
            'filtres' => ['du' => $du, 'au' => $au],
            'resume' => [
                'jours' => $jour(clone $base),
                'arrivees' => $jour((clone $base)->where('sens', 'entree')),
                'departs' => $jour((clone $base)->where('sens', 'sortie')),
            ],
            'identite' => [
                'nom' => $user->fullName(),
                'matricule' => $user->matricule,
            ],
        ]);
    }

    /**
     * La periode regardee : celle demandee, ou les trente derniers jours.
     *
     * @return array{0: string, 1: string}
     */
    private function periode(Request $request): array
    {
        $lire = function (string $champ) use ($request): ?string {
            $valeur = (string) $request->query($champ);

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur) === 1 ? $valeur : null;
        };

        $au = $lire('au') ?? now()->toDateString();
        $du = $lire('du') ?? Carbon::parse($au)->subDays(29)->toDateString();

        if ($du > $au) {
            [$du, $au] = [$au, $du];
        }

        if (Carbon::parse($du)->diffInDays(Carbon::parse($au)) > self::JOURS_MAX) {
            $du = Carbon::parse($au)->subDays(self::JOURS_MAX)->toDateString();
        }

        return [$du, $au];
    }
}
