<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckIn extends Model
{
    protected $fillable = ['user_id', 'work_date', 'checked_in_at', 'checked_out_at', 'source', 'passages'];

    /** D'ou vient la presence d'une journee. */
    public const SOURCES = [
        'manuel' => 'Bouton du portail',
        'pointeuse' => 'Pointeuse',
        'correction' => 'Correction RH',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'passages' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
