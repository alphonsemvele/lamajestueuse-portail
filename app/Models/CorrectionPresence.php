<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une correction de presence saisie par la RH : un oubli de badge, une
 * pointeuse en panne. Elle garde ce que la journee portait avant, qui l'a
 * saisie et pourquoi — la presence corrigee se relit toujours.
 */
class CorrectionPresence extends Model
{
    protected $table = 'corrections_presence';

    protected $fillable = ['user_id', 'jour', 'heure_arrivee', 'heure_depart', 'motif', 'avant', 'saisi_par'];

    protected $casts = [
        'jour' => 'date',
        'avant' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }

    public function toUiArray(): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'agent' => $this->user?->fullName(),
            'jour' => $this->jour?->format('Y-m-d'),
            'heureArrivee' => $this->heure_arrivee,
            'heureDepart' => $this->heure_depart,
            'motif' => $this->motif,
            'avant' => $this->avant,
            'auteur' => $this->auteur?->fullName(),
            'saisieLe' => $this->created_at?->setTimezone(config('presence.fuseau'))->format('d/m/Y H:i'),
        ];
    }
}
