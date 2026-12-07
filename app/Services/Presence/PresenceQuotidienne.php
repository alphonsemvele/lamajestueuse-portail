<?php

namespace App\Services\Presence;

use App\Models\Badgeage;
use App\Models\CheckIn;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * La presence d'une journee, tiree des passages : le premier est l'arrivee,
 * le dernier la sortie.
 *
 * Elle s'ecrit dans check_ins, la table du bouton « Pointer » : un seul
 * endroit dit qui etait la tel jour, quel que soit le moyen. On recalcule la
 * journee entiere a chaque passage plutot que de comparer au dernier connu —
 * un rattrapage peut apporter les evenements dans le desordre, le resultat
 * reste le meme.
 */
class PresenceQuotidienne
{
    /** Le fuseau ou se lisent les heures. */
    public static function fuseau(): string
    {
        return (string) config('presence.fuseau', 'Africa/Douala');
    }

    /** Maintenant, a l'heure du Cameroun. */
    public static function maintenant(): CarbonImmutable
    {
        return CarbonImmutable::now(self::fuseau());
    }

    /**
     * Une heure stockee « a l'heure du Cameroun » (badgeages), relue comme
     * telle : la base ne garde pas le fuseau, on le remet.
     */
    public static function heureLocale(DateTimeInterface $stockee): CarbonImmutable
    {
        return CarbonImmutable::parse($stockee->format('Y-m-d H:i:s'), self::fuseau());
    }

    /** Une heure de check_ins (stockee dans le fuseau de l'application), a l'heure du Cameroun. */
    public static function versLocale(?DateTimeInterface $instant): ?CarbonImmutable
    {
        return $instant === null ? null : CarbonImmutable::instance($instant)->setTimezone(self::fuseau());
    }

    /** La ligne de presence d'une personne pour un jour donne, existante ou neuve. */
    public static function ligne(User $user, string $jour): CheckIn
    {
        return CheckIn::where('user_id', $user->id)->whereDate('work_date', $jour)->first()
            ?? new CheckIn(['user_id' => $user->id, 'work_date' => CarbonImmutable::parse($jour), 'passages' => 0]);
    }

    /** Recalcule la journee d'une personne a partir de ses passages. */
    public function recalculer(User $user, string $jour): ?CheckIn
    {
        $ligne = self::ligne($user, $jour);

        // Une journee corrigee par la RH fait foi : un passage tardif ne la
        // defait pas. On compte seulement les passages.
        $heures = Badgeage::where('user_id', $user->id)->whereDate('jour', $jour)
            ->orderBy('horodatage')->pluck('horodatage')
            ->map(fn ($h) => self::heureLocale($h)->utc());

        if ($ligne->source === 'correction') {
            $ligne->passages = $heures->count();
            $ligne->save();

            return $ligne;
        }

        if ($heures->isEmpty()) {
            return $ligne->exists ? $ligne : null;
        }

        // Ce qu'on avait pointe a la main compte comme un passage de plus.
        if ($ligne->exists && ($ligne->source ?? 'manuel') === 'manuel') {
            foreach ([$ligne->checked_in_at, $ligne->checked_out_at] as $manuel) {
                if ($manuel !== null) {
                    $heures->push(CarbonImmutable::instance($manuel)->utc());
                }
            }
        }

        $heures = $heures->sort()->values();
        $premiere = $heures->first();
        $derniere = $heures->last();

        $ligne->fill([
            'checked_in_at' => $premiere,
            // Un seul passage dans la journee : une arrivee, pas encore de sortie.
            'checked_out_at' => $heures->count() > 1 && $derniere->gt($premiere) ? $derniere : null,
            'source' => 'pointeuse',
            'passages' => $heures->count(),
        ])->save();

        return $ligne;
    }
}
