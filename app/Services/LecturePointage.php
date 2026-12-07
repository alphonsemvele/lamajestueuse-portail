<?php

namespace App\Services;

use App\Models\Pointage;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Lit un evenement du lecteur et en fait un pointage.
 *
 * Hikvision annonce bien plus que des passages : des portes ouvertes, des
 * alarmes, des touches pressees. On ne retient que ce qui designe quelqu'un,
 * et l'on garde le message entier a cote — ce qu'on n'a pas su lire
 * aujourd'hui se relira demain.
 */
class LecturePointage
{
    /** Les sous-types d'evenement qui disent « quelqu'un est passe ». */
    private const PASSAGES = [
        0x01, 0x26, 0x4b, 0x4c, 0x4d, 0x4e, 0x4f, 0x50, 0x51, 0x52, 0x53, 0x54, 0x55, 0x56, 0x57, 0x58,
        0x5a, 0x5b, 0x75, 0x76, 0x77, 0x78,
    ];

    /**
     * Enregistre un evenement. Rend le pointage, ou null si l'evenement ne
     * designe personne.
     *
     * @param  array<string, mixed>  $evenement
     */
    public function enregistrer(array $evenement): ?Pointage
    {
        $acces = $evenement['AccessControllerEvent'] ?? [];
        $numero = trim((string) ($acces['employeeNoString'] ?? $acces['employeeNo'] ?? ''));

        if ($numero === '' || $numero === '0') {
            return null;
        }

        $moment = $this->moment($evenement);
        $sens = $this->sens($moment);

        // Un seul passage retenu par personne, par jour et par sens : l'entree
        // du matin (la plus tot) et la sortie de l'apres-midi (la plus tard).
        // Les scans repetes d'une meme demi-journee ne creent pas de doublon.
        $empreinte = hash('sha256', implode('|', [$numero, $moment->toDateString(), $sens]));

        $personne = $this->personne($numero);
        $existant = Pointage::where('empreinte', $empreinte)->first();

        $champs = [
            'numero' => $numero,
            'user_id' => $personne?->id,
            'nom' => trim((string) ($acces['name'] ?? '')) ?: $personne?->nomOfficiel(),
            'moment' => $moment,
            'sens' => $sens,
            'moyen' => $this->moyen($acces),
            'porte' => isset($acces['doorNo']) ? (string) $acces['doorNo'] : null,
            'brut' => $evenement,
        ];

        if ($existant === null) {
            return Pointage::create(['empreinte' => $empreinte] + $champs);
        }

        // On ne garde que l'heure la plus parlante : l'arrivee la plus tot,
        // le depart le plus tard. Sinon la ligne du jour ne bouge pas.
        $remplacer = $sens === 'entree'
            ? $moment->lt($existant->moment)
            : $moment->gt($existant->moment);

        if ($remplacer) {
            $existant->update($champs);
        }

        return $existant;
    }

    /** @param array<string, mixed> $evenement */
    private function moment(array $evenement): Carbon
    {
        $annonce = $evenement['dateTime'] ?? $evenement['AccessControllerEvent']['currentVerifyMode'] ?? null;

        /*
         * L'heure est ramenee a celle du Cameroun : un lecteur dont l'horloge
         * est restee en UTC+8 annonce « 21:59+08:00 » pour 14:59 a Douala, et
         * la date du passage en dependait.
         */
        try {
            return Carbon::parse((string) $annonce)->setTimezone((string) config('presence.fuseau', 'Africa/Douala'));
        } catch (\Throwable) {
            return now((string) config('presence.fuseau', 'Africa/Douala'));
        }
    }

    /**
     * Le compte du portail qui porte ce numero.
     *
     * Le numero du lecteur, ce sont les chiffres du matricule : on retrouve
     * donc la personne par la fin de son matricule, quelle qu'en soit la forme.
     */
    private function personne(string $numero): ?User
    {
        return User::where('matricule', 'LM-'.$numero)
            ->orWhere('matricule', $numero)
            ->first();
    }

    /**
     * Le sens d'un passage, donne par l'heure : convention du site — avant
     * midi on arrive, a partir de midi on repart. Un terminal unique ne
     * distingue pas physiquement l'entree de la sortie ; l'heure tranche.
     */
    private function sens(Carbon $moment): string
    {
        return $moment->hour < 12 ? 'entree' : 'sortie';
    }

    /** @param array<string, mixed> $acces */
    private function moyen(array $acces): string
    {
        $mode = mb_strtolower((string) ($acces['currentVerifyMode'] ?? ''));
        $carte = trim((string) ($acces['cardNo'] ?? ''));

        /*
         * « currentVerifyMode » dit ce que la porte accepte — souvent
         * « cardOrFaceOrFp » — et non ce qui a servi. Le numero de carte,
         * lui, n'est renseigne que lorsqu'une carte est passee : c'est donc
         * lui qui tranche en premier.
         */
        return match (true) {
            $carte !== '' && trim($carte, '0') !== '' => 'carte',
            str_contains($mode, 'face') => 'visage',
            str_contains($mode, 'fp') || str_contains($mode, 'finger') => 'empreinte',
            str_contains($mode, 'pw') || str_contains($mode, 'code') => 'code',
            default => 'autre',
        };
    }

    /** Un passage, ou une annonce qui ne designe personne ? */
    public function estUnPassage(array $evenement): bool
    {
        $acces = $evenement['AccessControllerEvent'] ?? [];
        $sous = (int) ($acces['subEventType'] ?? $acces['minorEventType'] ?? 0);

        return $sous === 0 || in_array($sous, self::PASSAGES, true);
    }
}
