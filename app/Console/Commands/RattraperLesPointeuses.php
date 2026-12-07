<?php

namespace App\Console\Commands;

use App\Models\Pointeuse;
use App\Services\Presence\RattrapagePointeuse;
use Illuminate\Console\Command;
use Throwable;

/**
 * Va lire dans chaque pointeuse active les passages que le portail n'a pas
 * recus, depuis le dernier numero d'evenement connu.
 *
 * A lancer la ou l'on atteint les appareils : un poste du site, ou un
 * serveur relie au site par VPN. Peut se planifier (voir la documentation).
 */
class RattraperLesPointeuses extends Command
{
    protected $signature = 'pointeuses:rattraper
        {pointeuse? : Identifiant de la pointeuse (toutes les actives par défaut)}
        {--depuis= : Reprendre après ce numéro d’événement plutôt qu’après le dernier connu}';

    protected $description = 'Rattrape les passages des pointeuses (ISAPI AcsEvent, depuis le dernier serialNo connu)';

    public function handle(RattrapagePointeuse $rattrapage): int
    {
        $pointeuses = Pointeuse::where('actif', true)
            ->when($this->argument('pointeuse'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')->get();

        if ($pointeuses->isEmpty()) {
            $this->warn('Aucune pointeuse active à rattraper.');

            return self::SUCCESS;
        }

        $depuis = $this->option('depuis') !== null ? (int) $this->option('depuis') : null;
        $echecs = 0;

        foreach ($pointeuses as $pointeuse) {
            $lecteur = $rattrapage->lecteurPour($pointeuse);

            if (! $lecteur->estConfigure()) {
                $this->error("{$pointeuse->nom} : adresse ou mot de passe manquant (adresse locale de la pointeuse, HIKVISION_MOT_DE_PASSE).");
                $echecs++;

                continue;
            }

            try {
                $bilan = $rattrapage->rattraper($pointeuse, $depuis, $lecteur);
            } catch (Throwable $souci) {
                $this->error("{$pointeuse->nom} : ".$souci->getMessage());
                $echecs++;

                continue;
            }

            $this->info(sprintf(
                '%s : %d événement(s) lu(s) en %d page(s), %d nouveau(x) passage(s), %d déjà connu(s), %d ignoré(s). Dernier n° : %s.',
                $pointeuse->nom, $bilan['lus'], $bilan['pages'], $bilan['nouveaux'], $bilan['doublons'],
                $bilan['ignores'], $bilan['dernier_serial'] ?? '—',
            ));
        }

        return $echecs > 0 ? self::FAILURE : self::SUCCESS;
    }
}
