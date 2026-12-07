<?php

namespace App\Services\Presence;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Lit ce qu'une pointeuse Hikvision annonce, quelle qu'en soit la forme, et
 * le ramene a une seule : un passage, un battement de coeur, ou rien.
 *
 * L'appareil s'habille differemment selon son firmware et son reglage :
 *
 *   - en envoi (HTTP Listening), un POST multipart dont la partie
 *     « event_log » ou « AccessControllerEvent » porte un JSON, parfois
 *     accompagne d'une photo ; ou du JSON brut ; ou un « heartBeat » ;
 *   - en lecture (AcsEvent), une liste d'evenements a plat :
 *     {"major":5,"minor":75,"time":"…","employeeNoString":"…","serialNo":…}.
 *
 * On est tolerant sur la forme et strict sur le fond : n'est un passage
 * qu'une verification reussie (voir config presence.codes_reussite) qui
 * designe quelqu'un — un numero d'employe ou un numero de carte.
 */
class NormalisationEvenement
{
    /** Les parties d'un envoi multipart qui portent l'evenement. */
    private const CHAMPS = ['event_log', 'eventLog', 'AccessControllerEvent', 'accessControllerEvent', 'json'];

    /**
     * Tout ce que la requete transporte d'evenements, decodes.
     *
     * @return list<array<string, mixed>>
     */
    public function extraire(Request $request): array
    {
        $charges = [];

        if ($request->isJson()) {
            $charges[] = $request->json()->all();
        }

        // Les parties d'un formulaire seulement : en JSON, input() relirait
        // le corps deja pris et l'evenement compterait deux fois.
        foreach (self::CHAMPS as $champ) {
            $valeur = $request->isJson() ? null : $request->request->all()[$champ] ?? null;

            if (is_string($valeur) && $valeur !== '') {
                $charges[] = $this->decoder($valeur);
            } elseif (is_array($valeur)) {
                // Une partie nommee « AccessControllerEvent » porte deja le
                // contenu de l'evenement, pas son enveloppe : on la remet.
                $charges[] = in_array($champ, ['AccessControllerEvent', 'accessControllerEvent'], true)
                    && ! isset($valeur['AccessControllerEvent'])
                    ? ['eventType' => 'AccessControllerEvent', 'AccessControllerEvent' => $valeur]
                    : $valeur;
            }
        }

        // Certains firmwares envoient l'evenement en fichier joint.
        foreach ($request->allFiles() as $fichiers) {
            foreach (is_array($fichiers) ? $fichiers : [$fichiers] as $fichier) {
                if ($fichier instanceof UploadedFile && $this->ressembleAuJson($fichier)) {
                    $charges[] = $this->decoder((string) @file_get_contents($fichier->getRealPath()));
                }
            }
        }

        // Rien de reconnu : le corps tel quel, s'il est du JSON sans le dire.
        if ($charges === [] && ! str_contains((string) $request->header('Content-Type'), 'multipart/')) {
            $charges[] = $this->decoder((string) $request->getContent());
        }

        return $this->aplatir(array_values(array_filter($charges, fn ($c) => is_array($c) && $c !== [])));
    }

    /**
     * Ramene un evenement a la forme commune.
     *
     * @param  array<string, mixed>  $brut
     * @return array{nature: string, motif: ?string, major: ?int, minor: ?int, serial: ?int,
     *     numero_employe: ?string, numero_carte: ?string, horodatage: ?CarbonImmutable,
     *     mode: ?string, sens: ?string, nom: ?string, ip: ?string, appareil: ?string}
     */
    public function normaliser(array $brut): array
    {
        $type = mb_strtolower((string) ($brut['eventType'] ?? ''));
        $acces = is_array($brut['AccessControllerEvent'] ?? null) ? $brut['AccessControllerEvent'] : [];
        // L'enveloppe et son contenu se lisent ensemble : le contenu l'emporte.
        $champs = $acces + $brut;

        $resultat = [
            'nature' => 'ignore',
            'motif' => null,
            'major' => $this->entier($champs['majorEventType'] ?? $champs['major'] ?? null),
            'minor' => $this->entier($champs['subEventType'] ?? $champs['minorEventType'] ?? $champs['minor'] ?? null),
            'serial' => $this->entier($champs['serialNo'] ?? null),
            'numero_employe' => $this->numero($champs['employeeNoString'] ?? $champs['employeeNo'] ?? null),
            'numero_carte' => $this->numero($champs['cardNo'] ?? null),
            'horodatage' => $this->horodatage($acces['time'] ?? $brut['time'] ?? $brut['dateTime'] ?? null),
            'mode' => $this->texte($champs['currentVerifyMode'] ?? null),
            'sens' => $this->sens($champs['attendanceStatus'] ?? null),
            'nom' => $this->texte($champs['name'] ?? null),
            'ip' => $this->texte($brut['ipAddress'] ?? null),
            'appareil' => $this->texte($champs['deviceName'] ?? null),
        ];

        if (in_array($type, ['heartbeat', 'heartbeatevent'], true)) {
            return ['nature' => 'battement', 'motif' => 'battement de coeur'] + $resultat;
        }

        // Une enveloppe « AccessControllerEvent » sans major dit implicitement
        // qu'il s'agit du controle d'acces.
        if ($resultat['major'] === null && $acces !== []) {
            $resultat['major'] = 5;
        }

        if ($resultat['major'] !== 5) {
            return ['motif' => 'pas un evenement de controle d’acces'] + $resultat;
        }

        if (! in_array($resultat['minor'], array_map('intval', (array) config('presence.codes_reussite')), true)) {
            return ['motif' => 'pas une verification reussie (minor '.($resultat['minor'] ?? '?').')'] + $resultat;
        }

        if ($resultat['numero_employe'] === null && $resultat['numero_carte'] === null) {
            return ['motif' => 'ne designe personne'] + $resultat;
        }

        if ($resultat['horodatage'] === null) {
            return ['motif' => 'sans heure lisible'] + $resultat;
        }

        return ['nature' => 'passage'] + $resultat;
    }

    /**
     * L'heure du passage, en heure legale du Cameroun.
     *
     * L'appareil donne son decalage (« +08:00 » tant qu'il est mal regle) :
     * on convertit. Sans decalage, l'heure est prise pour celle du Cameroun.
     */
    public function horodatage(mixed $valeur): ?CarbonImmutable
    {
        $valeur = trim((string) $valeur);
        $fuseau = (string) config('presence.fuseau', 'Africa/Douala');

        if ($valeur === '') {
            return null;
        }

        try {
            $aUnDecalage = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $valeur) === 1;

            return $aUnDecalage
                ? CarbonImmutable::parse($valeur)->setTimezone($fuseau)
                : CarbonImmutable::parse($valeur, $fuseau);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Une liste AcsEvent (lecture ou import) se deplie en ses evenements.
     *
     * @param  list<array<string, mixed>>  $charges
     * @return list<array<string, mixed>>
     */
    private function aplatir(array $charges): array
    {
        $evenements = [];

        foreach ($charges as $charge) {
            $liste = $charge['AcsEvent']['InfoList'] ?? $charge['InfoList'] ?? null;

            if (is_array($liste)) {
                foreach ($liste as $element) {
                    if (is_array($element)) {
                        $evenements[] = $element;
                    }
                }

                continue;
            }

            // Un tableau d'evenements envoye d'un bloc.
            if (array_is_list($charge)) {
                foreach ($charge as $element) {
                    if (is_array($element)) {
                        $evenements[] = $element;
                    }
                }

                continue;
            }

            $evenements[] = $charge;
        }

        return $evenements;
    }

    private function decoder(string $texte): ?array
    {
        $decode = json_decode(trim($texte), true);

        return is_array($decode) ? $decode : null;
    }

    private function ressembleAuJson(UploadedFile $fichier): bool
    {
        if (str_contains((string) $fichier->getClientMimeType(), 'json') || $fichier->getClientOriginalExtension() === 'json') {
            return true;
        }

        // Une photo jointe n'est pas un evenement ; un texte qui commence par
        // une accolade en est probablement un.
        $debut = (string) @file_get_contents($fichier->getRealPath(), false, null, 0, 8);

        return str_starts_with(ltrim($debut), '{');
    }

    private function entier(mixed $valeur): ?int
    {
        return is_numeric($valeur) ? (int) $valeur : null;
    }

    private function texte(mixed $valeur): ?string
    {
        $valeur = is_scalar($valeur) ? trim((string) $valeur) : '';

        return $valeur === '' ? null : mb_substr($valeur, 0, 255);
    }

    /** Un numero vide, ou fait de zeros, ne designe personne. */
    private function numero(mixed $valeur): ?string
    {
        $valeur = $this->texte($valeur);

        return $valeur === null || trim($valeur, '0') === '' ? null : mb_substr($valeur, 0, 32);
    }

    /** Le sens, quand l'appareil est regle pour le demander. */
    private function sens(mixed $statut): ?string
    {
        return match (mb_strtolower((string) $statut)) {
            'checkin', 'breakin', 'overtimein' => 'entree',
            'checkout', 'breakout', 'overtimeout' => 'sortie',
            default => null,
        };
    }
}
