<?php

namespace App\Services\Presence;

use App\Models\Ajustement;
use App\Models\Bulletin;
use App\Models\ReglagePresence;

/**
 * La retenue pour absences non justifiees : une proposition, jamais un
 * automatisme.
 *
 * Desactivee tant que la RH ne l'a pas choisie dans les reglages. Activee,
 * elle se contente de proposer, sur le brouillon du bulletin, un montant
 * calcule au prorata des jours ouvres du mois :
 *
 *     salaire de base du contrat / jours ouvres du mois x absences
 *
 * Le gestionnaire l'accepte d'un clic, et c'est alors un ajustement du mois
 * comme un autre — visible, motive, et qu'on retire comme on l'a pose.
 */
class RetenueAbsences
{
    public const LIBELLE = 'Absences non justifiées';

    public function __construct(private readonly CalculPresence $calcul) {}

    public static function estActivee(): bool
    {
        return (bool) ReglagePresence::actuels()->proposer_retenue_absences;
    }

    /**
     * Ce qu'on proposerait pour ce bulletin, ou null s'il n'y a rien a
     * proposer : reglage desactive, bulletin fige, aucune absence, ou
     * retenue deja posee.
     *
     * @return array{jours: int, joursOuvres: int, montant: float, libelle: string, motif: string}|null
     */
    public function proposition(Bulletin $bulletin): ?array
    {
        $user = $bulletin->agent?->user;

        if (! self::estActivee() || $bulletin->statut !== 'brouillon' || $user === null || $bulletin->contrat === null) {
            return null;
        }

        if ($this->dejaPosee($bulletin)) {
            return null;
        }

        $synthese = $this->calcul->synthese($user, (int) $bulletin->mois, (int) $bulletin->annee);
        $jours = (int) $synthese['absencesNonJustifiees'];
        $ouvres = max(1, (int) $synthese['joursOuvresDuMois']);

        if ($jours === 0) {
            return null;
        }

        $base = $bulletin->contrat->salaireBase();

        return [
            'jours' => $jours,
            'joursOuvres' => $ouvres,
            'montant' => round($base / $ouvres * $jours),
            'libelle' => self::LIBELLE." ({$jours} j)",
            'motif' => "Proposée par le contrôle de présence : {$jours} jour(s) d'absence non justifiée sur {$ouvres} jour(s) ouvré(s), au prorata du salaire de base.",
        ];
    }

    public function dejaPosee(Bulletin $bulletin): bool
    {
        return Ajustement::where('contrat_id', $bulletin->contrat_id)
            ->where('mois', $bulletin->mois)->where('annee', $bulletin->annee)
            ->where('libelle', 'like', self::LIBELLE.'%')
            ->exists();
    }
}
