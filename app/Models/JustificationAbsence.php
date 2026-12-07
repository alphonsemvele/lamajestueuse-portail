<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une absence justifiee : un conge, un arret maladie, une mission.
 *
 * Elle ne compte qu'une fois validee par le service RH. En attente, elle se
 * voit sur le registre, mais l'absence reste a justifier.
 */
class JustificationAbsence extends Model
{
    protected $table = 'justifications_absence';

    /** Disque prive : un certificat medical n'a rien a faire en public. */
    public const DISQUE = 'local';

    public const TYPES = [
        'conge' => 'Congé',
        'maladie' => 'Maladie',
        'mission' => 'Mission',
        'permission' => 'Permission',
        'formation' => 'Formation',
        'autre' => 'Autre motif',
    ];

    public const STATUTS = [
        'en_attente' => 'En attente',
        'validee' => 'Validée',
        'refusee' => 'Refusée',
    ];

    protected $fillable = [
        'user_id', 'type', 'du', 'au', 'motif', 'piece', 'piece_nom', 'statut',
        'saisi_par', 'decide_par', 'decide_le',
    ];

    protected $casts = [
        'du' => 'date',
        'au' => 'date',
        'decide_le' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decideur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decide_par');
    }

    public function toUiArray(): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'agent' => $this->user?->fullName(),
            'matricule' => $this->user?->matricule,
            'type' => $this->type,
            'typeLibelle' => self::TYPES[$this->type] ?? $this->type,
            'du' => $this->du?->format('Y-m-d'),
            'au' => $this->au?->format('Y-m-d'),
            'motif' => $this->motif,
            'aUnePiece' => filled($this->piece),
            'pieceNom' => $this->piece_nom,
            'statut' => $this->statut,
            'statutLibelle' => self::STATUTS[$this->statut] ?? $this->statut,
            'decidePar' => $this->decideur?->fullName(),
        ];
    }
}
