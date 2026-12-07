<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pointeuse;
use App\Services\Presence\NormalisationEvenement;
use App\Services\Presence\ReceptionPointeuse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La porte d'entree des pointeuses : HTTP Listening, cote portail.
 *
 * L'appareil ne sait pas signer : il porte son jeton dans l'adresse. Un
 * jeton inconnu, ou celui d'une pointeuse desactivee, recoit un 404 — rien
 * ne dit a un curieux qu'il est tombe sur une porte. Pour le reste, on
 * repond 200 tout de suite, meme a un battement de coeur ou a un evenement
 * sans interet : une pointeuse qui n'obtient pas son 200 repete son envoi en
 * boucle, et finit par saturer sa propre file.
 */
class EvenementsPointeuseController extends Controller
{
    public function __invoke(Request $request, string $jeton, NormalisationEvenement $normalisation, ReceptionPointeuse $reception): JsonResponse
    {
        $pointeuse = mb_strlen($jeton) >= 32
            ? Pointeuse::where('jeton', $jeton)->where('actif', true)->first()
            : null;

        // Comparaison a temps constant : la base trouve, ceci confirme.
        if ($pointeuse === null || ! hash_equals($pointeuse->jeton, $jeton)) {
            return response()->json(['message' => 'Inconnu.'], 404);
        }

        $pointeuse->forceFill(['dernier_contact_le' => now(), 'derniere_ip' => $request->ip()])->save();

        try {
            $bilan = $reception->recevoir($normalisation->extraire($request), $pointeuse, 'push');
        } catch (Throwable $souci) {
            // Un evenement qu'on n'a pas su lire ne doit pas faire repeter
            // l'appareil a l'infini : on le note, et on repond quand meme.
            Log::error('Pointeuse : annonce non traitée.', [
                'pointeuse' => $pointeuse->id,
                'erreur' => $souci->getMessage(),
            ]);

            return response()->json(['recu' => true, 'traite' => false]);
        }

        return response()->json(['recu' => true] + $bilan);
    }
}
