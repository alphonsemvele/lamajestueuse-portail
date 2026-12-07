<?php

namespace App\Http\Middleware;

use App\Models\AccessLog;
use App\Services\Presence\ReseauEtablissement;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le pointage manuel ne passe que depuis le reseau de l'etablissement.
 *
 * Un bouton « Pointer » utilisable depuis chez soi ne prouverait rien. La
 * tentative refusee est tracee — l'adresse et la personne — dans le journal
 * applicatif et dans le journal d'acces du portail.
 *
 * Les pointeuses ne passent pas par ici : elles ont leur propre porte, a
 * jeton, dans routes/api.php.
 */
class PointageDepuisLeReseau
{
    public function __construct(private readonly ReseauEtablissement $reseau) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->reseau->autorise($request->ip())) {
            return $next($request);
        }

        Log::warning('Pointage manuel refusé hors du réseau de l’établissement.', [
            'ip' => $request->ip(),
            'user_id' => $request->user()?->id,
        ]);

        AccessLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'pointage_refuse',
            'cible' => 'Pointage hors réseau',
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        $message = __('Le pointage n’est possible que depuis le réseau de l’établissement.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return back()->withErrors(['pointage' => $message]);
    }
}
