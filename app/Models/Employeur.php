<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Un employeur par institut : c'est lui qui declare a la CNPS et qui signe
 * les bulletins. Le groupe en compte plusieurs, un agent peut en servir deux.
 */
class Employeur extends Model
{
    protected $fillable = [
        'nom', 'sigle', 'logo', 'application_id', 'niu', 'numero_cnps',
        'banque', 'compte_bancaire', 'signataire', 'actif', 'horaire_travail_id',
    ];

    protected $casts = ['actif' => 'boolean'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function contrats(): HasMany
    {
        return $this->hasMany(Contrat::class);
    }

    /** Gestionnaires RH autorises sur cet employeur. */
    public function gestionnaires(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /** L'horaire que suit le personnel de cet employeur, sauf horaire propre. */
    public function horaireTravail(): BelongsTo
    {
        return $this->belongsTo(HoraireTravail::class);
    }

    public function bulletins(): HasMany
    {
        return $this->hasMany(Bulletin::class);
    }

    /**
     * L'adresse d'affichage du logo : un chemin televerse passe par le disque
     * public, une URL externe et un visuel du depot se servent tels quels.
     */
    public function logoUrl(): ?string
    {
        if (blank($this->logo)) {
            return null;
        }

        return str_starts_with($this->logo, 'http') || str_starts_with($this->logo, '/')
            ? $this->logo
            : Storage::disk('public')->url($this->logo);
    }

    public function toUiArray(): array
    {
        return [
            'id' => $this->id,
            'nom' => $this->nom,
            'sigle' => $this->sigle,
            'logo' => $this->logo,
            'logoUrl' => $this->logoUrl(),
            'niu' => $this->niu,
            'numeroCnps' => $this->numero_cnps,
            'banque' => $this->banque,
            'compteBancaire' => $this->compte_bancaire,
            'signataire' => $this->signataire,
            'actif' => (bool) $this->actif,
            'contratsActifs' => $this->contrats_actifs_count ?? null,
        ];
    }
}
