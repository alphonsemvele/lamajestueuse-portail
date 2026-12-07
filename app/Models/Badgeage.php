<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un passage brut, tel que la pointeuse l'a annonce.
 *
 * On ne le modifie jamais, sinon pour le rattacher a une personne quand le
 * numero etait inconnu a son arrivee. L'horodatage est en heure legale du
 * Cameroun : c'est ainsi qu'on le lit, qu'on le compare et qu'on l'affiche.
 */
class Badgeage extends Model
{
    public const SOURCES = [
        'push' => 'Envoi de l’appareil',
        'rattrapage' => 'Rattrapage',
        'import' => 'Import',
    ];

    protected $fillable = [
        'pointeuse_id', 'serial_no', 'cle', 'numero_employe', 'numero_carte', 'user_id',
        'horodatage', 'jour', 'major', 'minor', 'mode_verification', 'sens', 'source', 'charge',
    ];

    protected $casts = [
        'horodatage' => 'datetime',
        'jour' => 'date',
        'serial_no' => 'integer',
        'major' => 'integer',
        'minor' => 'integer',
        'charge' => 'array',
    ];

    public function pointeuse(): BelongsTo
    {
        return $this->belongsTo(Pointeuse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<Badgeage> $query */
    public function scopeNonRattaches(Builder $query): void
    {
        $query->whereNull('user_id');
    }

    public function toUiArray(): array
    {
        return [
            'id' => $this->id,
            'pointeuse' => $this->pointeuse?->nom,
            'serial' => $this->serial_no,
            'numeroEmploye' => $this->numero_employe,
            'numeroCarte' => $this->numero_carte,
            'userId' => $this->user_id,
            'agent' => $this->user?->fullName(),
            'horodatage' => $this->horodatage?->format('d/m/Y H:i:s'),
            'mode' => $this->mode_verification,
            'minor' => $this->minor,
            'sens' => $this->sens,
            'source' => $this->source,
        ];
    }
}
