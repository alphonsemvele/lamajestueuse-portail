<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Services\Presence\PresenceQuotidienne;
use App\Services\Presence\ReseauEtablissement;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Le tableau de bord : les tuiles de celui qui regarde.
 *
 * Une tuile se montre a deux conditions, et jamais autrement : l'application
 * est en service, et elle lui a ete attribuee. Un module ouvert a tous reste
 * accessible par son adresse — un lien, un tutoriel — mais il ne se pose plus
 * de lui-meme sur le tableau de bord de chacun.
 */
class DashboardController extends Controller
{
    /**
     * La tuile « Mon profil » porte la photo de celui qui la regarde.
     *
     * C'est la seule tuile dont le visuel change d'une personne a l'autre :
     * on s'y reconnait avant meme de lire son nom.
     *
     * @param  array<string, mixed>  $tuile
     * @return array<string, mixed>
     */
    private function avecPhotoDeProfil(array $tuile, $user): array
    {
        if (($tuile['moduleKey'] ?? null) !== 'profil') {
            return $tuile;
        }

        return $tuile + ['photoDeProfil' => $user->avatarUrl(), 'initiales' => $user->initials()];
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $applications = $user->applications()
            ->with('category')
            ->where('applications.is_active', true)
            ->orderBy('application_user.is_pinned', 'desc')
            ->orderBy('applications.sort_order')
            ->orderBy('applications.name')
            ->get()
            // « Mon profil » ouvre toujours le tableau de bord, quel que soit
            // l'ordre donne aux tuiles : on se trouve avant de chercher.
            ->sortBy(fn ($application) => $application->module_key === 'profil' ? 0 : 1)
            ->values();

        $search = trim((string) $request->query('q'));
        $categoryFilter = $request->query('category');

        if ($search !== '') {
            $applications = $applications->filter(
                fn ($app) => str_contains(mb_strtolower($app->name.' '.$app->description), mb_strtolower($search))
            );
        }

        if ($categoryFilter) {
            $applications = $applications->filter(fn ($app) => $app->category?->slug === $categoryFilter);
        }

        $checkIn = $user->checkIns()->whereDate('work_date', PresenceQuotidienne::maintenant()->toDateString())->first();

        $posts = fn (string $type) => Post::published()->where('type', $type)
            ->with('rubrique')
            ->latest('published_at')->take(5)->get()->map->toUiArray()->all();

        return Inertia::render('dashboard', [
            // Les modules du portail prennent place parmi les applications.
            'apps' => $applications->whereIn('type', ['application', 'module'])->values()
                ->map(fn ($application) => $this->avecPhotoDeProfil($application->toUiArray(), $user))->all(),
            'quickLinks' => $applications->where('type', 'quick_link')->values()->map->toUiArray()->all(),
            'categories' => $user->applications()->with('category')->get()
                ->pluck('category')->filter()->unique('id')->values()
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'color' => $c->color])
                ->all(),
            // Les heures se lisent a l'heure du Cameroun.
            'checkIn' => $checkIn ? [
                'checkedInAt' => PresenceQuotidienne::versLocale($checkIn->checked_in_at)?->format('H:i'),
                'checkedOutAt' => PresenceQuotidienne::versLocale($checkIn->checked_out_at)?->format('H:i'),
            ] : null,
            // Hors du reseau de l'etablissement, le bouton se tait : le
            // serveur refuserait de toute facon.
            'pointageAutorise' => app(ReseauEtablissement::class)->autorise($request->ip()),
            'today' => now()->translatedFormat('D j M'),
            'news' => $posts('news'),
            'announcements' => $posts('announcement'),
            'billboard' => $posts('billboard'),
            'filters' => ['q' => $search, 'category' => $categoryFilter],
            // La salle de presse publique, ouverte a tous : on y entre aussi
            // depuis le portail.
            'lienInfo' => route('info.index'),
        ]);
    }
}
