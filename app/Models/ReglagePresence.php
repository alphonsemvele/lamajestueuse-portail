<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reglages du controle de presence, sur le modele des reglages d'envoi des
 * courriels : une seule ligne, creee vide au besoin.
 */
class ReglagePresence extends Model
{
    protected $table = 'reglages_presence';

    protected $fillable = ['reseaux_autorises', 'proposer_retenue_absences'];

    protected $casts = ['proposer_retenue_absences' => 'boolean'];

    /** La ligne unique ; une installation sans la table rend des reglages vides. */
    public static function actuels(): self
    {
        try {
            if (! Schema::hasTable('reglages_presence')) {
                return new self(['proposer_retenue_absences' => false]);
            }
        } catch (Throwable) {
            return new self(['proposer_retenue_absences' => false]);
        }

        return static::firstOrNew([], ['proposer_retenue_absences' => false]);
    }

    /**
     * Les reseaux saisis a l'ecran, un par ligne (virgules acceptees).
     *
     * @return list<string>
     */
    public function reseaux(): array
    {
        return array_values(array_filter(array_map(
            'trim',
            preg_split('/[\s,;]+/', (string) $this->reseaux_autorises) ?: []
        )));
    }
}
