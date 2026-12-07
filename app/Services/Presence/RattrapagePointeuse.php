<?php

namespace App\Services\Presence;

use App\Models\Pointeuse;
use App\Services\LecteurHikvision;

/**
 * Le rattrapage : aller lire dans la pointeuse ce qu'elle n'a pas pu
 * pousser — une coupure du reseau, du portail, ou un envoi mal regle.
 *
 * Il ne marche que si le serveur atteint l'appareil : meme reseau, ou VPN
 * vers le site. Le portail heberge sur Internet ne le peut pas ; on lance
 * alors la commande depuis un poste du site (voir docs/controle-presence.md).
 * L'identifiant et le mot de passe de l'appareil viennent du .env
 * (HIKVISION_UTILISATEUR, HIKVISION_MOT_DE_PASSE), jamais de la base.
 */
class RattrapagePointeuse
{
    public function __construct(private readonly ReceptionPointeuse $reception) {}

    /** Le dialogue ISAPI avec cette pointeuse : son adresse, les identifiants du .env. */
    public function lecteurPour(Pointeuse $pointeuse): LecteurHikvision
    {
        $reglages = (array) config('hikvision');

        if (filled($pointeuse->adresse_locale)) {
            $reglages['url'] = $pointeuse->adresse_locale;
        }

        return new LecteurHikvision($reglages);
    }

    /**
     * Lit tout ce qui suit le dernier evenement connu, et le recoit comme un
     * envoi de l'appareil. Deja recu, un evenement est simplement ignore.
     *
     * @return array{pages: int, lus: int, nouveaux: int, doublons: int, ignores: int, dernier_serial: ?int}
     */
    public function rattraper(Pointeuse $pointeuse, ?int $depuis = null, ?LecteurHikvision $lecteur = null): array
    {
        $lecteur ??= $this->lecteurPour($pointeuse);
        $depuis ??= $pointeuse->dernier_serial;

        $parPage = max(1, (int) config('presence.rattrapage.par_page', 30));
        $pagesMax = max(1, (int) config('presence.rattrapage.pages_max', 200));

        $bilan = ['pages' => 0, 'lus' => 0, 'nouveaux' => 0, 'doublons' => 0, 'ignores' => 0, 'dernier_serial' => $depuis];
        $position = 0;

        do {
            $page = $lecteur->evenements($position, $parPage, $depuis);
            $bilan['pages']++;
            $position += count($page['evenements']);

            // L'appareil qui ignore beginSerialNo rend tout depuis le debut :
            // on ne garde que ce qui suit le dernier numero connu.
            $nouveaux = array_values(array_filter(
                $page['evenements'],
                fn (array $e) => $depuis === null || (int) ($e['serialNo'] ?? PHP_INT_MAX) > $depuis,
            ));

            $bilan['lus'] += count($page['evenements']);

            $recu = $this->reception->recevoir($nouveaux, $pointeuse, 'rattrapage');
            $bilan['nouveaux'] += $recu['nouveaux'];
            $bilan['doublons'] += $recu['doublons'] + (count($page['evenements']) - count($nouveaux));
            $bilan['ignores'] += $recu['ignores'] + $recu['battements'];

            if ($recu['dernier_serial'] !== null) {
                $bilan['dernier_serial'] = max((int) $bilan['dernier_serial'], $recu['dernier_serial']);
            }
        } while ($page['encore'] && $bilan['pages'] < $pagesMax);

        $pointeuse->forceFill(['dernier_contact_le' => now()])->save();

        return $bilan;
    }
}
