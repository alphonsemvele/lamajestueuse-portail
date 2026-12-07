<?php

namespace App\Services\Presence;

use App\Models\ReglagePresence;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Le reseau de l'etablissement, vu du portail.
 *
 * Le portail est heberge sur Internet : il ne voit de ses visiteurs que
 * l'adresse publique par laquelle ils sortent. Celle du site — ou ses
 * plages — dit donc « je suis dans les locaux ». Le pointage manuel n'est
 * accepte que de la.
 *
 * L'adresse est celle que Laravel retient pour la requete : derriere un
 * proxy, elle n'est juste que si ce proxy est declare de confiance
 * (TRUSTED_PROXIES, voir bootstrap/app.php). Sans cela, un X-Forwarded-For
 * forge par le visiteur n'est pas lu — et c'est voulu.
 */
class ReseauEtablissement
{
    /**
     * Les adresses et plages acceptees : celles du .env, puis celles saisies
     * dans l'ecran des pointeuses.
     *
     * @return list<string>
     */
    public function reseaux(): array
    {
        return array_values(array_unique(array_merge(
            (array) config('presence.reseaux_autorises', []),
            ReglagePresence::actuels()->reseaux(),
        )));
    }

    public function estConfigure(): bool
    {
        return $this->reseaux() !== [];
    }

    /** Cette adresse vient-elle de l'etablissement ? */
    public function autorise(?string $ip): bool
    {
        $reseaux = $this->reseaux();

        if ($reseaux === []) {
            // Rien de configure : refus, sauf en developpement et en test.
            return (bool) config('presence.libre_si_non_configure', false);
        }

        if (blank($ip)) {
            return false;
        }

        // IpUtils lit l'IPv4 comme l'IPv6, les adresses seules comme les
        // plages CIDR ; une entree mal formee ne laisse simplement rien passer.
        return IpUtils::checkIp($ip, $reseaux);
    }

    /** Une entree de liste est-elle une adresse ou une plage valable ? */
    public static function entreeValable(string $entree): bool
    {
        [$adresse, $masque] = array_pad(explode('/', $entree, 2), 2, null);

        if (filter_var($adresse, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($masque === null) {
            return true;
        }

        $max = str_contains((string) $adresse, ':') ? 128 : 32;

        return ctype_digit($masque) && (int) $masque >= 0 && (int) $masque <= $max;
    }
}
