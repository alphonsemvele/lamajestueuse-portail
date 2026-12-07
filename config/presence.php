<?php

/*
|--------------------------------------------------------------------------
| Controle de presence
|--------------------------------------------------------------------------
|
| Les pointeuses du groupe poussent leurs passages vers le portail ; le
| personnel peut aussi pointer a la main depuis le tableau de bord, mais
| seulement depuis le reseau de l'etablissement. Tout ce qui se regle sans
| toucher au code est ici, et vient du .env.
|
*/

return [

    /*
     * Le fuseau de reference : l'heure legale du Cameroun (UTC+1, sans
     * heure d'ete). Un passage annonce en UTC+8 par une pointeuse mal
     * reglee y est ramene ; c'est dans ce fuseau qu'un jour commence et
     * qu'un retard se compte.
     */
    'fuseau' => env('PRESENCE_FUSEAU', 'Africa/Douala'),

    /*
     * Horaire applique a qui n'en a aucun — ni le sien, ni celui de son
     * employeur, ni un horaire marque « par defaut » dans l'ecran des
     * horaires. Jours ouvres en numerotation ISO : 1 = lundi … 7 = dimanche.
     */
    'horaire' => [
        'arrivee' => env('PRESENCE_HEURE_ARRIVEE', '08:00'),
        'depart' => env('PRESENCE_HEURE_DEPART', '17:00'),
        'tolerance' => (int) env('PRESENCE_TOLERANCE_MINUTES', 15),
        'jours' => [1, 2, 3, 4, 5],
    ],

    /*
     * Mise en service du controle (AAAA-MM-JJ) : avant cette date, un jour
     * sans passage n'est pas une absence — personne ne badgeait encore.
     */
    'debut_suivi' => env('PRESENCE_DEBUT_SUIVI', ''),

    /*
     * Jours feries a date fixe (mois-jour). Les fetes mobiles — Paques,
     * Ascension, Ramadan, Tabaski — changent chaque annee : elles se
     * declarent dans PRESENCE_FERIES_MOBILES, au format AAAA-MM-JJ, separees
     * par des virgules.
     */
    'feries' => ['01-01', '02-11', '05-01', '05-20', '08-15', '12-25'],
    'feries_mobiles' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PRESENCE_FERIES_MOBILES', ''))
    ))),

    /*
     * Le pointage manuel n'est permis que depuis le reseau de
     * l'etablissement : son adresse IP publique de sortie, telle que le
     * portail heberge la voit. Adresses ou plages CIDR, IPv4 ou IPv6,
     * separees par des virgules. S'y ajoute ce que le service RH saisit dans
     * l'ecran des pointeuses.
     *
     *   POINTAGE_RESEAUX_AUTORISES="203.0.113.10,10.0.0.0/8"
     */
    'reseaux_autorises' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('POINTAGE_RESEAUX_AUTORISES', ''))
    ))),

    /*
     * Les proxys de l'hebergeur, places devant le portail (repartiteur de
     * charge, Cloudflare…) : adresses ou plages separees par des virgules,
     * ou « * » si l'hebergeur ne les donne pas et que seul son proxy peut
     * joindre le serveur. Vide : aucun, et X-Forwarded-For est ignore.
     */
    'proxies_de_confiance' => env('TRUSTED_PROXIES'),

    /*
     * Liste vide : que faire ? Par defaut on refuse — un pointage manuel
     * possible de partout ne prouverait rien. Seuls les environnements de
     * developpement et de test le laissent passer, faute de quoi personne ne
     * pourrait essayer le bouton sur son poste. La variable force l'un ou
     * l'autre comportement.
     */
    'libre_si_non_configure' => in_array(env('POINTAGE_LIBRE_SI_NON_CONFIGURE'), [null, ''], true)
        ? in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
        : (bool) env('POINTAGE_LIBRE_SI_NON_CONFIGURE'),

    /*
     * Les evenements Hikvision retenus comme passage d'une personne : major 5
     * (controle d'acces) et l'un de ces sous-types — tous des « verification
     * reussie ». Les echecs (76 visage non reconnu, 39 empreinte refusee…),
     * les portes (21, 22) et les alarmes sont ignores. La liste est detaillee
     * dans docs/controle-presence.md.
     */
    'codes_reussite' => [
        1,   // carte valide
        2,   // carte + code
        38,  // empreinte
        40,  // carte + empreinte
        43,  // carte + empreinte + code
        46,  // empreinte + code
        75,  // visage
        77,  // visage + empreinte
        80,  // visage + code
        83,  // visage + carte
        86,  // visage + code + empreinte
        89,  // visage + carte + empreinte
        104, // numero + empreinte
        107, // numero + empreinte + code
        112, // numero + visage
    ],

    /*
     * Rattrapage : combien d'evenements demander a la pointeuse par page,
     * et combien de pages au plus par passage de la commande.
     */
    'rattrapage' => [
        'par_page' => (int) env('POINTEUSE_RATTRAPAGE_PAR_PAGE', 30),
        'pages_max' => (int) env('POINTEUSE_RATTRAPAGE_PAGES_MAX', 200),
    ],

];
