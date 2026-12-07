<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un horaire de travail : l'heure d'arrivee, celle du depart, la tolerance
 * avant de parler de retard, et les jours ou l'on est attendu.
 *
 * Chaque agent en suit un : le sien s'il en a un, sinon celui de son
 * employeur, sinon l'horaire par defaut — et a defaut de tout, celui de
 * config/presence.php.
 */
class HoraireTravail extends Model
{
    protected $table = 'horaires_travail';

    public const JOURS = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

    protected $fillable = ['nom', 'heure_arrivee', 'heure_depart', 'tolerance_minutes', 'jours_ouvres', 'par_defaut'];

    protected $casts = [
        'jours_ouvres' => 'array',
        'tolerance_minutes' => 'integer',
        'par_defaut' => 'boolean',
    ];

    /** L'horaire de repli, tire de la configuration, jamais enregistre. */
    public static function deLaConfiguration(): self
    {
        return new self([
            'nom' => 'Horaire du groupe',
            'heure_arrivee' => (string) config('presence.horaire.arrivee', '08:00'),
            'heure_depart' => (string) config('presence.horaire.depart', '17:00'),
            'tolerance_minutes' => (int) config('presence.horaire.tolerance', 15),
            'jours_ouvres' => (array) config('presence.horaire.jours', [1, 2, 3, 4, 5]),
        ]);
    }

    public function agents(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function employeurs(): HasMany
    {
        return $this->hasMany(Employeur::class);
    }

    /** Le jour (ISO, 1 = lundi) est-il travaille ? */
    public function estOuvre(int $jourIso): bool
    {
        return in_array($jourIso, array_map('intval', (array) $this->jours_ouvres), true);
    }

    /** Minutes depuis minuit, pour comparer sans se soucier des dates. */
    public static function enMinutes(string $heure): int
    {
        [$h, $m] = array_map('intval', explode(':', $heure.':0'));

        return $h * 60 + $m;
    }

    /** Minutes de travail attendues dans une journee ouvree. */
    public function dureeAttendue(): int
    {
        return max(0, self::enMinutes($this->heure_depart) - self::enMinutes($this->heure_arrivee));
    }

    public function toUiArray(): array
    {
        return [
            'id' => $this->id,
            'nom' => $this->nom,
            'heureArrivee' => $this->heure_arrivee,
            'heureDepart' => $this->heure_depart,
            'tolerance' => (int) $this->tolerance_minutes,
            'jours' => array_map('intval', (array) $this->jours_ouvres),
            'parDefaut' => (bool) $this->par_defaut,
            'agents' => $this->agents_count ?? null,
            'employeurs' => $this->relationLoaded('employeurs') ? $this->employeurs->pluck('sigle')->all() : [],
        ];
    }
}
