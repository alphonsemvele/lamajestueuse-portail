<?php

namespace App\Http\Controllers;

use App\Services\Presence\PresenceQuotidienne;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Le bouton « Pointer » du tableau de bord.
 *
 * Il n'est accepte que depuis le reseau de l'etablissement (middleware
 * PointageDepuisLeReseau). La journee est celle du Cameroun : a 23 h 30 a
 * Douala, on pointe encore aujourd'hui, pas deja demain en UTC.
 */
class CheckInController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $checkIn = PresenceQuotidienne::ligne($request->user(), PresenceQuotidienne::maintenant()->toDateString());

        if ($checkIn->checked_in_at && ! $checkIn->checked_out_at) {
            $checkIn->checked_out_at = now();
            $message = __('Sortie enregistrée.');
        } elseif (! $checkIn->checked_in_at) {
            $checkIn->checked_in_at = now();
            $message = __('Arrivée enregistrée.');
        } else {
            return back()->with('status', __('Votre journée est déjà clôturée.'));
        }

        // Une journee commencee a la pointeuse le reste : le bouton n'y
        // ajoute que la sortie.
        $checkIn->source ??= 'manuel';
        $checkIn->save();

        return back()->with('status', $message);
    }
}
