<?php

namespace App\Providers;

use App\Models\ReglageEmail;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Les reglages d'envoi saisis dans l'administration remplacent ceux
        // du serveur. Sans reglages, ou avant les migrations, rien ne change.
        ReglageEmail::appliquer();

        /*
         * Les proxys de confiance : ceux de l'hebergeur, devant le portail.
         * Eux seuls peuvent dire, par X-Forwarded-For, d'ou vient vraiment
         * le visiteur — c'est cette adresse que le pointage manuel compare
         * au reseau de l'etablissement. Non declares, l'en-tete est ignore :
         * un visiteur ne peut pas s'inventer une adresse.
         */
        $proxies = config('presence.proxies_de_confiance');

        if (filled($proxies)) {
            TrustProxies::at($proxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', (string) $proxies)))));
        }
    }
}
