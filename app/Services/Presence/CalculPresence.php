<?php

namespace App\Services\Presence;

use App\Models\CheckIn;
use App\Models\HoraireTravail;
use App\Models\JustificationAbsence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * Ce que la presence dit d'une personne, jour par jour, et ce qu'elle
 * donne sur un mois.
 *
 * Un jour est, dans cet ordre :
 *
 *   a_venir            — il n'est pas encore passe ;
 *   non_suivi          — avant l'arrivee de la personne, ou avant la mise en
 *                        service du controle (PRESENCE_DEBUT_SUIVI) ;
 *   ferie / non_ouvre  — on n'etait pas attendu (une presence s'y note
 *                        quand meme, et ses heures comptent) ;
 *   present / retard / depart_anticipe — on est venu ;
 *   justifie           — absence couverte par une justification validee ;
 *   absent             — rien de tout cela. Une justification en attente
 *                        le signale, sans encore le couvrir.
 *
 * Tout se lit a l'heure du Cameroun.
 */
class CalculPresence
{
    public const LIBELLES = [
        'present' => 'Présent',
        'retard' => 'En retard',
        'depart_anticipe' => 'Départ anticipé',
        'absent' => 'Absent',
        'justifie' => 'Absence justifiée',
        'non_ouvre' => 'Non ouvré',
        'ferie' => 'Férié',
        'non_suivi' => 'Non suivi',
        'a_venir' => 'À venir',
    ];

    /** Les statuts ou la personne est venue. */
    public const VENU = ['present', 'retard', 'depart_anticipe'];

    /** @var array<int, HoraireTravail> */
    private array $horaires = [];

    private ?HoraireTravail $parDefaut = null;

    /**
     * L'horaire que suit une personne : le sien, celui de son employeur,
     * l'horaire par defaut, ou celui de la configuration.
     */
    public function horaireDe(User $user): HoraireTravail
    {
        return $this->horaires[$user->id] ??= $user->horaireTravail
            ?? $user->employeurDeRattachement()?->horaireTravail
            ?? ($this->parDefaut ??= HoraireTravail::where('par_defaut', true)->first() ?? HoraireTravail::deLaConfiguration());
    }

    /**
     * Les jours d'une periode, pour une personne.
     *
     * @return list<array<string, mixed>>
     */
    public function jours(User $user, string $du, string $au): array
    {
        return $this->pourPlusieurs(collect([$user]), $du, $au)[$user->id];
    }

    /**
     * Les memes jours pour plusieurs personnes, en trois requetes plutot
     * qu'en trois par personne : c'est ce que demande le registre mensuel.
     *
     * @param  Collection<int, User>  $personnes
     * @return array<int, list<array<string, mixed>>>
     */
    public function pourPlusieurs(Collection $personnes, string $du, string $au): array
    {
        $ids = $personnes->pluck('id')->all();

        $presences = CheckIn::whereIn('user_id', $ids)
            ->whereDate('work_date', '>=', $du)->whereDate('work_date', '<=', $au)
            ->get()->groupBy('user_id')
            ->map(fn (Collection $lignes) => $lignes->keyBy(fn (CheckIn $c) => $c->work_date->toDateString()));

        $justifications = JustificationAbsence::whereIn('user_id', $ids)
            ->whereIn('statut', ['validee', 'en_attente'])
            ->whereDate('du', '<=', $au)->whereDate('au', '>=', $du)
            ->get()->groupBy('user_id');

        $resultat = [];

        foreach ($personnes as $personne) {
            $resultat[$personne->id] = $this->calculer(
                $personne,
                $du,
                $au,
                $presences->get($personne->id, collect()),
                $justifications->get($personne->id, collect()),
            );
        }

        return $resultat;
    }

    /**
     * La synthese d'un mois.
     *
     * @param  list<array<string, mixed>>|null  $jours  deja calcules, pour ne pas recommencer
     * @return array<string, int|float>
     */
    public function synthese(User $user, int $mois, int $annee, ?array $jours = null): array
    {
        [$du, $au] = self::bornesDuMois($mois, $annee);

        return $this->resumer($jours ?? $this->jours($user, $du, $au), $this->horaireDe($user));
    }

    /**
     * @param  list<array<string, mixed>>  $jours
     * @return array<string, int|float>
     */
    public function resumer(array $jours, HoraireTravail $horaire): array
    {
        $compter = fn (array $statuts) => count(array_filter($jours, fn ($j) => in_array($j['statut'], $statuts, true)));

        $minutes = array_sum(array_column($jours, 'minutesTravaillees'));

        return [
            // Les jours ou l'on etait attendu, et deja passes.
            'joursOuvres' => $compter(['present', 'retard', 'depart_anticipe', 'absent', 'justifie']),
            // Tous ceux du mois, futur compris : c'est l'assiette d'un prorata.
            'joursOuvresDuMois' => count(array_filter($jours, fn ($j) => $j['ouvre'] && $j['statut'] !== 'non_suivi')),
            'presents' => $compter(self::VENU),
            'absencesJustifiees' => $compter(['justifie']),
            'absencesNonJustifiees' => $compter(['absent']),
            'retards' => count(array_filter($jours, fn ($j) => $j['retard'] > 0)),
            'minutesRetard' => array_sum(array_column($jours, 'retard')),
            'departsAnticipes' => count(array_filter($jours, fn ($j) => $j['departAnticipe'] > 0)),
            'minutesDepartAnticipe' => array_sum(array_column($jours, 'departAnticipe')),
            'minutesTravaillees' => $minutes,
            'heures' => round($minutes / 60, 1),
            'heuresAttendues' => round($compter(['present', 'retard', 'depart_anticipe', 'absent', 'justifie']) * $horaire->dureeAttendue() / 60, 1),
        ];
    }

    /** @return array{0: string, 1: string} */
    public static function bornesDuMois(int $mois, int $annee): array
    {
        $debut = CarbonImmutable::create($annee, $mois, 1);

        return [$debut->toDateString(), $debut->endOfMonth()->toDateString()];
    }

    /** Ferie a date fixe, ou declare pour l'annee. */
    public static function estFerie(CarbonImmutable $jour): bool
    {
        return in_array($jour->format('m-d'), (array) config('presence.feries', []), true)
            || in_array($jour->toDateString(), (array) config('presence.feries_mobiles', []), true);
    }

    /**
     * @param  Collection<string, CheckIn>  $presences
     * @param  Collection<int, JustificationAbsence>  $justifications
     * @return list<array<string, mixed>>
     */
    private function calculer(User $user, string $du, string $au, Collection $presences, Collection $justifications): array
    {
        $horaire = $this->horaireDe($user);
        $aujourdhui = PresenceQuotidienne::maintenant()->toDateString();
        $debutSuivi = max(
            (string) config('presence.debut_suivi', ''),
            $user->created_at ? PresenceQuotidienne::versLocale($user->created_at)->toDateString() : '',
        );

        $arrivee = HoraireTravail::enMinutes($horaire->heure_arrivee);
        $depart = HoraireTravail::enMinutes($horaire->heure_depart);
        $jours = [];

        foreach (CarbonPeriod::create($du, $au) as $date) {
            $jour = CarbonImmutable::parse($date->format('Y-m-d'), PresenceQuotidienne::fuseau());
            $cle = $jour->toDateString();
            $ouvre = $horaire->estOuvre($jour->dayOfWeekIso) && ! self::estFerie($jour);
            $presence = $presences->get($cle);
            $entree = PresenceQuotidienne::versLocale($presence?->checked_in_at);
            $sortie = PresenceQuotidienne::versLocale($presence?->checked_out_at);

            $ligne = [
                'date' => $cle,
                'jourSemaine' => $jour->dayOfWeekIso,
                'ouvre' => $ouvre,
                'statut' => 'absent',
                'arrivee' => $entree?->format('H:i'),
                'sortie' => $sortie?->format('H:i'),
                'source' => $presence?->source,
                'retard' => 0,
                'departAnticipe' => 0,
                'minutesTravaillees' => $entree && $sortie ? max(0, (int) $entree->diffInMinutes($sortie)) : 0,
                'justification' => null,
                'justificationEnAttente' => false,
                'sortieManquante' => false,
            ];

            $couverture = $justifications->first(fn (JustificationAbsence $j) => $j->du->toDateString() <= $cle && $j->au->toDateString() >= $cle);

            if ($couverture !== null) {
                $ligne['justification'] = JustificationAbsence::TYPES[$couverture->type] ?? $couverture->type;
                $ligne['justificationEnAttente'] = $couverture->statut === 'en_attente';
            }

            if ($cle > $aujourdhui) {
                $ligne['statut'] = 'a_venir';
            } elseif ($cle < $debutSuivi) {
                $ligne['statut'] = 'non_suivi';
            } elseif (! $ouvre) {
                $ligne['statut'] = self::estFerie($jour) ? 'ferie' : 'non_ouvre';
            } elseif ($entree !== null) {
                $minutesArrivee = $entree->hour * 60 + $entree->minute;
                $retard = $minutesArrivee - $arrivee;

                // La tolerance efface les petits retards ; au-dela, on compte
                // le retard entier depuis l'heure d'arrivee.
                $ligne['retard'] = $retard > (int) $horaire->tolerance_minutes ? $retard : 0;

                if ($sortie !== null) {
                    $ligne['departAnticipe'] = max(0, $depart - ($sortie->hour * 60 + $sortie->minute));
                } else {
                    $ligne['sortieManquante'] = $cle < $aujourdhui;
                }

                $ligne['statut'] = match (true) {
                    $ligne['retard'] > 0 => 'retard',
                    $ligne['departAnticipe'] > 0 => 'depart_anticipe',
                    default => 'present',
                };
            } elseif ($couverture !== null && $couverture->statut === 'validee') {
                $ligne['statut'] = 'justifie';
            }

            $ligne['libelle'] = self::LIBELLES[$ligne['statut']];
            $jours[] = $ligne;
        }

        return $jours;
    }
}
