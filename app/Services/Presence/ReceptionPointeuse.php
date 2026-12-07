<?php

namespace App\Services\Presence;

use App\Models\Badgeage;
use App\Models\Pointeuse;
use App\Models\User;
use App\Services\LecturePointage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Ce que le portail fait d'une annonce de pointeuse.
 *
 * 1. chaque evenement est normalise ; seuls les passages sont gardes ;
 * 2. le passage brut est archive une fois, et une seule — l'appareil
 *    repete ses annonces quand il doute d'avoir ete entendu ;
 * 3. la personne est retrouvee par son numero dans l'appareil, sa carte ou
 *    son matricule ; inconnue, le passage attend qu'on la designe ;
 * 4. la presence du jour est recalculee, et le journal du lecteur alimente.
 */
class ReceptionPointeuse
{
    public function __construct(
        private readonly NormalisationEvenement $normalisation,
        private readonly PresenceQuotidienne $presence,
        private readonly LecturePointage $journal,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $evenements
     * @return array{recus: int, passages: int, nouveaux: int, doublons: int, ignores: int, battements: int, dernier_serial: ?int}
     */
    public function recevoir(array $evenements, ?Pointeuse $pointeuse, string $source = 'push', bool $alimenterJournal = true): array
    {
        $bilan = ['recus' => count($evenements), 'passages' => 0, 'nouveaux' => 0, 'doublons' => 0, 'ignores' => 0, 'battements' => 0, 'dernier_serial' => null];

        foreach ($evenements as $brut) {
            $lu = $this->normalisation->normaliser($brut);

            if ($lu['serial'] !== null) {
                $bilan['dernier_serial'] = max($bilan['dernier_serial'] ?? 0, $lu['serial']);
            }

            if ($lu['nature'] === 'battement') {
                $bilan['battements']++;

                continue;
            }

            if ($lu['nature'] !== 'passage') {
                $bilan['ignores']++;

                continue;
            }

            $bilan['passages']++;

            $badgeage = $this->archiver($lu, $brut, $pointeuse, $source);

            if ($badgeage === null) {
                $bilan['doublons']++;

                continue;
            }

            $bilan['nouveaux']++;

            if ($badgeage->user !== null) {
                $this->presence->recalculer($badgeage->user, $badgeage->jour->toDateString());
            }

            if ($alimenterJournal && $lu['numero_employe'] !== null) {
                $this->journal->enregistrer($this->pourLeJournal($lu));
            }
        }

        if ($pointeuse !== null && $bilan['dernier_serial'] !== null
            && $bilan['dernier_serial'] > (int) $pointeuse->dernier_serial) {
            $pointeuse->forceFill(['dernier_serial' => $bilan['dernier_serial']])->save();
        }

        return $bilan;
    }

    /**
     * La personne que designe un passage.
     *
     * Dans l'ordre : le numero saisi par la RH pour la pointeuse, la carte,
     * puis le matricule — tel quel, ou ses chiffres sous la forme du groupe
     * (« 260147 » pour LM-260147).
     */
    public function personne(?string $numero, ?string $carte): ?User
    {
        if ($numero !== null && ($trouve = User::where('numero_pointeuse', $numero)->first())) {
            return $trouve;
        }

        if ($carte !== null && ($trouve = User::where('numero_carte', $carte)->first())) {
            return $trouve;
        }

        if ($numero === null) {
            return null;
        }

        return User::whereNull('numero_pointeuse')
            ->where(fn ($q) => $q->where('matricule', $numero)->orWhere('matricule', 'LM-'.$numero))
            ->first();
    }

    /**
     * Rattache a une personne les passages restes sans titulaire qui portent
     * ce numero ou cette carte, et recalcule ses journees.
     */
    public function rattacher(User $user): int
    {
        $numero = $user->numeroDansLaPointeuse();

        $orphelins = Badgeage::whereNull('user_id')
            ->where(fn ($q) => $q
                ->when($numero !== '', fn ($sous) => $sous->orWhere('numero_employe', $numero))
                ->when(filled($user->numero_carte), fn ($sous) => $sous->orWhere('numero_carte', $user->numero_carte)))
            ->when($numero === '' && blank($user->numero_carte), fn ($q) => $q->whereRaw('1 = 0'))
            ->get();

        foreach ($orphelins as $badgeage) {
            $badgeage->update(['user_id' => $user->id]);
        }

        foreach ($orphelins->map(fn ($b) => $b->jour->toDateString())->unique() as $jour) {
            $this->presence->recalculer($user, $jour);
        }

        return $orphelins->count();
    }

    /** @param array<string, mixed> $lu */
    private function archiver(array $lu, array $brut, ?Pointeuse $pointeuse, string $source): ?Badgeage
    {
        $cle = $pointeuse !== null && $lu['serial'] !== null
            ? 'p'.$pointeuse->id.'-s'.$lu['serial']
            : 'h-'.hash('sha256', implode('|', [
                $pointeuse?->id, $lu['numero_employe'], $lu['numero_carte'],
                $lu['horodatage']->format('Y-m-d H:i:s'), $lu['minor'], $lu['serial'],
            ]));

        if (Badgeage::where('cle', $cle)->exists()) {
            return null;
        }

        try {
            return DB::transaction(fn () => Badgeage::create([
                'pointeuse_id' => $pointeuse?->id,
                'serial_no' => $lu['serial'],
                'cle' => $cle,
                'numero_employe' => $lu['numero_employe'],
                'numero_carte' => $lu['numero_carte'],
                'user_id' => $this->personne($lu['numero_employe'], $lu['numero_carte'])?->id,
                // Ecrit tel quel : c'est deja l'heure du Cameroun.
                'horodatage' => $lu['horodatage']->format('Y-m-d H:i:s'),
                'jour' => $lu['horodatage']->toDateString(),
                'major' => $lu['major'],
                'minor' => $lu['minor'],
                'mode_verification' => $lu['mode'],
                'sens' => $lu['sens'],
                'source' => $source,
                'charge' => $this->sansImage($brut),
            ]))->load('user');
        } catch (UniqueConstraintViolationException) {
            // Deux annonces simultanees du meme passage : la seconde perd.
            return null;
        }
    }

    /**
     * Le journal du lecteur (ecran « Presence ») parle la langue des envois
     * de l'appareil : on lui rend le passage sous cette forme.
     *
     * @param  array<string, mixed>  $lu
     * @return array<string, mixed>
     */
    private function pourLeJournal(array $lu): array
    {
        return [
            'dateTime' => $lu['horodatage']->toIso8601String(),
            'AccessControllerEvent' => array_filter([
                'employeeNoString' => $lu['numero_employe'],
                'cardNo' => $lu['numero_carte'],
                'currentVerifyMode' => $lu['mode'],
                'name' => $lu['nom'],
                'subEventType' => $lu['minor'],
            ], fn ($v) => $v !== null),
        ];
    }

    /** Les visages captures n'ont rien a faire dans l'archive. */
    private function sansImage(array $brut): array
    {
        unset($brut['FaceRect'], $brut['AccessControllerEvent']['FaceRect'], $brut['pictureURL'], $brut['picData']);

        return $brut;
    }
}
