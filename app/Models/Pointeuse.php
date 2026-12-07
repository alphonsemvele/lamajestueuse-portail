<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Une pointeuse du groupe : l'appareil pose a l'entree d'un site.
 *
 * Elle pousse ses passages vers une adresse qui porte son jeton — l'appareil
 * ne sait pas signer une requete, le secret est donc dans l'URL. Le jeton se
 * regenere a volonte : l'ancien cesse aussitot d'etre accepte.
 */
class Pointeuse extends Model
{
    protected $fillable = [
        'nom', 'modele', 'numero_serie', 'employeur_id', 'adresse_locale', 'jeton', 'actif',
        'dernier_contact_le', 'derniere_ip', 'dernier_serial',
    ];

    protected $hidden = ['jeton'];

    protected $casts = [
        'actif' => 'boolean',
        'dernier_contact_le' => 'datetime',
        'dernier_serial' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Pointeuse $pointeuse) {
            $pointeuse->jeton ??= self::nouveauJeton();
        });
    }

    /** Quarante-huit caracteres tires au hasard : rien a deviner. */
    public static function nouveauJeton(): string
    {
        return Str::random(48);
    }

    public function employeur(): BelongsTo
    {
        return $this->belongsTo(Employeur::class);
    }

    public function badgeages(): HasMany
    {
        return $this->hasMany(Badgeage::class);
    }

    /** L'adresse complete a saisir dans l'appareil (HTTP Listening). */
    public function urlDeReception(): string
    {
        return route('api.pointeuses.evenements', $this->jeton);
    }

    /** L'appareil s'est-il manifeste dans le dernier quart d'heure ? */
    public function estEnLigne(): bool
    {
        return $this->dernier_contact_le?->gt(now()->subMinutes(15)) ?? false;
    }

    public function toUiArray(bool $avecJeton = false): array
    {
        return [
            'id' => $this->id,
            'nom' => $this->nom,
            'modele' => $this->modele,
            'numeroSerie' => $this->numero_serie,
            'employeurId' => $this->employeur_id,
            'employeur' => $this->employeur?->sigle,
            'adresseLocale' => $this->adresse_locale,
            'actif' => (bool) $this->actif,
            'enLigne' => $this->estEnLigne(),
            'dernierContact' => $this->dernier_contact_le
                ?->setTimezone(config('presence.fuseau'))->format('d/m/Y H:i'),
            'derniereIp' => $this->derniere_ip,
            'dernierSerial' => $this->dernier_serial,
            'url' => $avecJeton ? $this->urlDeReception() : null,
        ];
    }
}
