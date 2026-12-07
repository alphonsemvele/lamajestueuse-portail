<?php

use App\Http\Controllers\Admin\AccessLogController;
use App\Http\Controllers\Admin\ApplicationController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\ModeleEmailController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\PostController as AdminPostController;
use App\Http\Controllers\Admin\ReglageEmailController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\ApplicationLaunchController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\CheckInController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InfoPublicController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Modules\BadgeController;
use App\Http\Controllers\Modules\DirectoryController;
use App\Http\Controllers\Modules\InformationController;
use App\Http\Controllers\Modules\MesBulletinsController;
use App\Http\Controllers\Modules\MesPassagesController;
use App\Http\Controllers\Modules\Personnel\ControlePresenceController;
use App\Http\Controllers\Modules\Personnel\PaieController;
use App\Http\Controllers\Modules\Personnel\PersonnelController;
use App\Http\Controllers\Modules\Personnel\PresenceController;
use App\Http\Controllers\Modules\Personnel\ReferentielController;
use App\Http\Controllers\Modules\Personnel\ReglagesPresenceController;
use App\Http\Controllers\Modules\ProfilController;
use App\Http\Controllers\Modules\TutorielController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\SupportController;
use App\Http\Middleware\PointageDepuisLeReseau;
use Illuminate\Support\Facades\Route;

Route::get('/locale/{locale}', LocaleController::class)->name('locale.switch');

/*
 * Centre d'aide : consultable sans compte, depuis la connexion comme depuis
 * le formulaire d'inscription.
 */
Route::get('/support', SupportController::class)->name('support');

/*
 * Tutoriels : comment se servir du portail, module par module.
 *
 * Publics : on doit pouvoir lire comment s'inscrire avant d'avoir un compte.
 * Ils restent une tuile du portail pour ceux qui sont connectes.
 */
Route::prefix('tutoriels')->name('tutoriels.')->group(function () {
    Route::get('/', [TutorielController::class, 'index'])->name('index');
    Route::get('/{cle}', [TutorielController::class, 'show'])->name('show');
});

/*
 * LA MAJESTUEUSE Info : la salle de presse du groupe.
 *
 * Publique, et c'est tout l'objet : un article doit s'ouvrir depuis un lien
 * recu sur WhatsApp, sans compte et sans detour par la connexion.
 */
Route::prefix('info')->name('info.')->group(function () {
    Route::get('/', [InfoPublicController::class, 'index'])->name('index');
    Route::get('/{post}', [InfoPublicController::class, 'show'])->name('article');

    // Le bouton ouvre le reseau de son cote ; ici on tient seulement le compte.
    Route::post('/{post}/partage', [InfoPublicController::class, 'partager'])
        ->middleware('throttle:60,1')
        ->name('partage');
});

/*
 * Planche de badges partagee : le lien que le guichet envoie a la
 * reprographie. Il est signe et date — sans compte, mais pas devinable, et
 * il expire. On n'y voit que les badges designes.
 */
Route::get('/badges/planche', [BadgeController::class, 'planchePartagee'])
    ->middleware('signed')
    ->name('badges.planche');

/*
 * L'unique page de connexion de tout l'ecosysteme La Majestueuse.
 * Aucune application metier n'expose de formulaire de login.
 */
Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'show'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->middleware('throttle:20,1');

    // Inscription du personnel : cree un compte EN ATTENTE de validation.
    Route::get('/inscription', [RegistrationController::class, 'show'])->name('register');
    Route::post('/inscription', [RegistrationController::class, 'store'])->middleware('throttle:6,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/applications/{application}/ouvrir', ApplicationLaunchController::class)->name('applications.open');
    // Le pointage manuel, depuis le reseau de l'etablissement seulement.
    Route::post('/pointage', [CheckInController::class, 'store'])
        ->middleware(PointageDepuisLeReseau::class)
        ->name('checkin.store');
    Route::get('/actualites/{post}', [PostController::class, 'show'])->name('posts.show');

    /*
     * Annuaire du personnel : module servi par le portail.
     */
    Route::get('/annuaire', [DirectoryController::class, 'index'])->name('annuaire.index');

    /*
     * Centre d'information : module servi par le portail lui-meme. Il apparait
     * comme une tuile ordinaire mais ne sort pas vers un site exterieur.
     */
    Route::prefix('informations')->name('informations.')->group(function () {
        Route::get('/', [InformationController::class, 'index'])->name('index');
        Route::get('/nouvelle', [InformationController::class, 'create'])->name('create');
        Route::post('/', [InformationController::class, 'store'])->name('store');
        Route::get('/{post}/modifier', [InformationController::class, 'edit'])->name('edit');
        Route::put('/{post}', [InformationController::class, 'update'])->name('update');
        Route::delete('/{post}', [InformationController::class, 'destroy'])->name('destroy');
        Route::post('/{post}/visibilite', [InformationController::class, 'toggleVisibility'])->name('visibility');

        // Pieces jointes : galerie d'images et documents a telecharger.
        Route::delete('/medias/{media}', [InformationController::class, 'supprimerPiece'])->name('medias.destroy');
        Route::post('/medias/{media}/legende', [InformationController::class, 'legenderPiece'])->name('medias.legende');

        // Rubriques : le classement du site public.
        Route::get('/rubriques', [InformationController::class, 'rubriques'])->name('rubriques.index');
        Route::post('/rubriques', [InformationController::class, 'storeRubrique'])->name('rubriques.store');
        Route::put('/rubriques/{rubrique}', [InformationController::class, 'updateRubrique'])->name('rubriques.update');
        Route::delete('/rubriques/{rubrique}', [InformationController::class, 'destroyRubrique'])->name('rubriques.destroy');
    });

    /*
     * Mon profil : ce que chacun voit de lui-meme. Ouvert a tout le
     * personnel, en lecture seule — hors les pieces qu'on y depose, qui
     * attendent alors la validation du service du personnel.
     */
    Route::prefix('mon-profil')->name('profil.')->group(function () {
        Route::get('/', [ProfilController::class, 'index'])->name('index');
        Route::post('/', [ProfilController::class, 'mettreAJour'])->name('mettre-a-jour');
        Route::post('/diplomes', [ProfilController::class, 'soumettreDiplome'])->name('diplomes.store');
        Route::delete('/diplomes/{diplome}', [ProfilController::class, 'retirerDiplome'])->name('diplomes.destroy');
        Route::post('/documents', [ProfilController::class, 'soumettreDocument'])->name('documents.store');
        Route::get('/documents/{document}', [ProfilController::class, 'telechargerDocument'])->name('documents.telecharger');
        Route::delete('/documents/{document}', [ProfilController::class, 'retirerDocument'])->name('documents.destroy');
    });

    /*
     * Mes bulletins de paie : chacun consulte et telecharge les siens, une
     * fois qu'ils ont ete valides par le service des ressources humaines.
     */
    Route::prefix('mes-bulletins')->name('mes-bulletins.')->group(function () {
        Route::get('/', [MesBulletinsController::class, 'index'])->name('index');
        Route::get('/{bulletin}/pdf', [MesBulletinsController::class, 'telecharger'])->name('pdf');
    });

    /*
     * Arrivee / Depart : chacun consulte son propre historique de passages
     * au lecteur. Ouvert a tout le personnel, en lecture seule.
     */
    Route::get('/mes-passages', [MesPassagesController::class, 'index'])->name('mes-passages.index');

    /*
     * Badges du personnel : la demande est ouverte a tous, le traitement est
     * reserve aux roles declares dans config/modules.php.
     */
    Route::prefix('badges')->name('badges.')->group(function () {
        Route::get('/', [BadgeController::class, 'index'])->name('index');
        Route::post('/', [BadgeController::class, 'store'])->name('store');
        Route::delete('/{demande}', [BadgeController::class, 'destroy'])->name('destroy');

        Route::get('/gestion', [BadgeController::class, 'gestion'])->name('gestion');
        Route::get('/impression', [BadgeController::class, 'impression'])->name('impression');
        Route::post('/lien-public', [BadgeController::class, 'lienPublic'])->name('lien-public');
        Route::get('/photos', [BadgeController::class, 'photos'])->name('photos');
        Route::post('/{demande}/traiter', [BadgeController::class, 'traiter'])->name('traiter');
        Route::post('/{demande}/renvoyer', [BadgeController::class, 'renvoyerCourriel'])->name('renvoyer');
        Route::post('/{demande}/modifier', [BadgeController::class, 'modifier'])->name('modifier');
        Route::post('/{demande}/rouvrir', [BadgeController::class, 'rouvrir'])->name('rouvrir');
        Route::post('/pour', [BadgeController::class, 'storePour'])->name('pour');
        Route::delete('/{demande}/guichet', [BadgeController::class, 'supprimer'])->name('supprimer');
    });

    /*
     * Personnel & paie : gestion administrative du personnel du groupe
     * (dossier, diplomes, contrats, carriere) et paie mensuelle. Le module
     * remplace ce que chaque application faisait de son cote.
     */
    Route::prefix('personnel')->name('personnel.')->group(function () {
        Route::get('/', [PersonnelController::class, 'index'])->name('index');

        /*
         * Le personnel est celui du portail : la liste montre tout le monde,
         * qu'un dossier ait ete ouvert ou non. Le dossier est un detail du
         * compte, pas un objet a creer d'abord — il nait a la premiere saisie.
         */
        Route::get('/agents', [PersonnelController::class, 'agents'])->name('agents');
        Route::post('/agents', [PersonnelController::class, 'store'])->name('agents.store');

        /*
         * Presence : ce que le lecteur du site annonce, a mesure qu'il
         * l'annonce. L'ecran ne fait que montrer ce qui est arrive.
         */
        Route::get('/presence', [PresenceController::class, 'index'])->name('presence');
        Route::get('/presence/export', [PresenceController::class, 'exporter'])->name('presence.export');

        /*
         * Controle de presence : la journee, le registre du mois, les
         * absences justifiees et les corrections, puis ce qui le fait
         * tourner — pointeuses, horaires, reglages. Le journal brut du
         * lecteur reste ci-dessus, sous « presence ».
         */
        Route::prefix('controle-presence')->name('controle.')->group(function () {
            Route::get('/', [ControlePresenceController::class, 'jour'])->name('jour');
            Route::get('/registre', [ControlePresenceController::class, 'registre'])->name('registre');
            Route::get('/registre/export', [ControlePresenceController::class, 'exporterRegistre'])->name('registre.export');
            Route::get('/absences', [ControlePresenceController::class, 'absences'])->name('absences');
            Route::post('/justifications', [ControlePresenceController::class, 'storeJustification'])->name('justifications.store');
            Route::put('/justifications/{justification}', [ControlePresenceController::class, 'trancherJustification'])->name('justifications.trancher');
            Route::delete('/justifications/{justification}', [ControlePresenceController::class, 'destroyJustification'])->name('justifications.destroy');
            Route::get('/justifications/{justification}/piece', [ControlePresenceController::class, 'pieceJustification'])->name('justifications.piece');
            Route::post('/corrections', [ControlePresenceController::class, 'storeCorrection'])->name('corrections.store');

            Route::get('/pointeuses', [ReglagesPresenceController::class, 'pointeuses'])->name('pointeuses');
            Route::post('/pointeuses', [ReglagesPresenceController::class, 'storePointeuse'])->name('pointeuses.store');
            Route::put('/pointeuses/{pointeuse}', [ReglagesPresenceController::class, 'updatePointeuse'])->name('pointeuses.update');
            Route::post('/pointeuses/{pointeuse}/jeton', [ReglagesPresenceController::class, 'nouveauJeton'])->name('pointeuses.jeton');
            Route::delete('/pointeuses/{pointeuse}', [ReglagesPresenceController::class, 'destroyPointeuse'])->name('pointeuses.destroy');
            Route::post('/badgeages/{badgeage}/associer', [ReglagesPresenceController::class, 'associer'])->name('badgeages.associer');
            Route::put('/reglages', [ReglagesPresenceController::class, 'reglages'])->name('reglages');

            Route::get('/horaires', [ReglagesPresenceController::class, 'horaires'])->name('horaires');
            Route::post('/horaires', [ReglagesPresenceController::class, 'storeHoraire'])->name('horaires.store');
            Route::put('/horaires/{horaire}', [ReglagesPresenceController::class, 'updateHoraire'])->name('horaires.update');
            Route::delete('/horaires/{horaire}', [ReglagesPresenceController::class, 'destroyHoraire'])->name('horaires.destroy');
            Route::put('/employeurs/{employeur}/horaire', [ReglagesPresenceController::class, 'horaireEmployeur'])->name('horaires.employeur');
        });
        Route::put('/dossier/{user}/presence', [ControlePresenceController::class, 'identifiantsAgent'])->name('presence.agent');

        // Matricules et fichier du personnel.
        Route::get('/matricules/a-pourvoir', [PersonnelController::class, 'matriculesAPourvoir'])->name('matricules.apourvoir');
        Route::get('/matricules/prochain', [PersonnelController::class, 'prochainMatricule'])->name('matricules.prochain');
        Route::post('/matricules', [PersonnelController::class, 'attribuerMatricules'])->name('matricules.attribuer');
        Route::get('/export', [PersonnelController::class, 'exporter'])->name('export');
        Route::get('/dossier/{user}', [PersonnelController::class, 'show'])->name('agents.show');
        Route::put('/dossier/{user}', [PersonnelController::class, 'update'])->name('agents.update');

        Route::post('/dossier/{user}/diplomes', [PersonnelController::class, 'storeDiplome'])->name('diplomes.store');
        Route::put('/diplomes/{diplome}', [PersonnelController::class, 'updateDiplome'])->name('diplomes.update');
        Route::delete('/diplomes/{diplome}', [PersonnelController::class, 'destroyDiplome'])->name('diplomes.destroy');

        Route::post('/dossier/{user}/contrats', [PersonnelController::class, 'storeContrat'])->name('contrats.store');
        Route::put('/contrats/{contrat}', [PersonnelController::class, 'updateContrat'])->name('contrats.update');
        Route::delete('/contrats/{contrat}', [PersonnelController::class, 'destroyContrat'])->name('contrats.destroy');

        Route::post('/dossier/{user}/documents', [PersonnelController::class, 'storeDocument'])->name('documents.store');
        Route::get('/documents/{document}', [PersonnelController::class, 'telechargerDocument'])->name('documents.telecharger');
        Route::delete('/documents/{document}', [PersonnelController::class, 'destroyDocument'])->name('documents.destroy');
        // La RH tranche ce que l'agent a soumis depuis « Mon profil ».
        Route::put('/pieces/{genre}/{piece}', [PersonnelController::class, 'trancherPiece'])->name('pieces.trancher');

        Route::post('/dossier/{user}/carriere', [PersonnelController::class, 'storeEvenement'])->name('evenements.store');
        Route::delete('/carriere/{evenement}', [PersonnelController::class, 'destroyEvenement'])->name('evenements.destroy');

        // ------------------------------------------------------- paie
        Route::put('/dossier/{user}/rattachement', [PersonnelController::class, 'rattacher'])->name('rattachement');

        // ------------------------------------------------------- paie
        Route::get('/paie', [PaieController::class, 'index'])->name('paie.index');
        Route::post('/paie/generer', [PaieController::class, 'generer'])->name('paie.generer');
        Route::post('/paie/lot', [PaieController::class, 'traiterLot'])->name('paie.lot');
        Route::get('/bulletins', [PaieController::class, 'registre'])->name('bulletins');
        Route::get('/paie/bulletins/{bulletin}', [PaieController::class, 'show'])->name('paie.bulletin');
        Route::get('/paie/bulletins/{bulletin}/pdf', [PaieController::class, 'pdf'])->name('paie.bulletin.pdf');
        Route::post('/paie/bulletins/{bulletin}/recalculer', [PaieController::class, 'recalculer'])->name('paie.recalculer');
        Route::post('/paie/bulletins/{bulletin}/valider', [PaieController::class, 'valider'])->name('paie.valider');
        Route::post('/paie/bulletins/{bulletin}/payer', [PaieController::class, 'payer'])->name('paie.payer');
        Route::put('/paie/bulletins/{bulletin}/note', [PaieController::class, 'annoter'])->name('paie.note');
        Route::delete('/paie/bulletins/{bulletin}', [PaieController::class, 'destroy'])->name('paie.bulletin.destroy');
        Route::post('/paie/bulletins/{bulletin}/relancer', [PaieController::class, 'relancer'])->name('paie.relancer');
        Route::delete('/paie/periode', [PaieController::class, 'viderMois'])->name('paie.vider');
        Route::get('/contrats/{contrat}/bulletin', [PaieController::class, 'apercuContrat'])->name('contrat.bulletin');
        Route::post('/contrats/{contrat}/ajustements', [PaieController::class, 'storeAjustement'])->name('ajustements.store');
        // Proposee par le controle de presence, posee seulement sur demande.
        Route::post('/paie/bulletins/{bulletin}/retenue-absences', [PaieController::class, 'retenueAbsences'])->name('paie.retenue-absences');
        Route::delete('/ajustements/{ajustement}', [PaieController::class, 'destroyAjustement'])->name('ajustements.destroy');

        // ----------------------------------------------- referentiels
        /*
         * Une entree de menu par referentiel, comme dans IUM : employeurs,
         * categories & echelons, profils, indemnites, retenues. Les cinq
         * ouvrent le meme ecran sur la section demandee.
         */
        Route::get('/employeurs', [ReferentielController::class, 'employeurs'])->name('employeurs');
        Route::get('/categories', [ReferentielController::class, 'categories'])->name('categories');
        Route::get('/profils', [ReferentielController::class, 'profils'])->name('profils');
        Route::get('/profils/export', [ReferentielController::class, 'exporterProfils'])->name('profils.export');
        Route::get('/indemnites', [ReferentielController::class, 'indemnites'])->name('indemnites');
        Route::get('/retenues', [ReferentielController::class, 'retenues'])->name('retenues');

        Route::post('/employeurs', [ReferentielController::class, 'storeEmployeur'])->name('employeurs.store');
        Route::put('/employeurs/{employeur}', [ReferentielController::class, 'updateEmployeur'])->name('employeurs.update');
        Route::delete('/employeurs/{employeur}', [ReferentielController::class, 'destroyEmployeur'])->name('employeurs.destroy');
        Route::post('/categories', [ReferentielController::class, 'storeCategorie'])->name('categories.store');
        Route::put('/categories/{categorie}', [ReferentielController::class, 'updateCategorie'])->name('categories.update');
        Route::delete('/categories/{categorie}', [ReferentielController::class, 'destroyCategorie'])->name('categories.destroy');
        Route::post('/categories/{categorie}/echelons', [ReferentielController::class, 'storeEchelon'])->name('echelons.store');
        Route::put('/echelons/{echelon}', [ReferentielController::class, 'updateEchelon'])->name('echelons.update');
        Route::delete('/echelons/{echelon}', [ReferentielController::class, 'destroyEchelon'])->name('echelons.destroy');
        Route::post('/indemnites', [ReferentielController::class, 'storeIndemnite'])->name('indemnites.store');
        Route::put('/indemnites/{indemnite}', [ReferentielController::class, 'updateIndemnite'])->name('indemnites.update');
        Route::delete('/indemnites/{indemnite}', [ReferentielController::class, 'destroyIndemnite'])->name('indemnites.destroy');
        Route::post('/retenues', [ReferentielController::class, 'storeRetenue'])->name('retenues.store');
        Route::put('/retenues/{retenue}', [ReferentielController::class, 'updateRetenue'])->name('retenues.update');
        Route::delete('/retenues/{retenue}', [ReferentielController::class, 'destroyRetenue'])->name('retenues.destroy');
        Route::post('/profils', [ReferentielController::class, 'storeProfil'])->name('profils.store');
        Route::put('/profils/{profil}', [ReferentielController::class, 'updateProfil'])->name('profils.update');
        Route::delete('/profils/{profil}', [ReferentielController::class, 'destroyProfil'])->name('profils.destroy');
    });
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

    Route::get('applications/{application}/acces', [ApplicationController::class, 'access'])
        ->name('applications.access');
    Route::put('applications/{application}/acces', [ApplicationController::class, 'updateAccess'])
        ->name('applications.access.update');
    Route::post('applications/{application}/synchroniser', [ApplicationController::class, 'synchronize'])
        ->name('applications.sync');
    Route::resource('applications', ApplicationController::class)->except('show');

    // Avant la ressource : « users/matricules » n'est pas un identifiant.
    // La liste du personnel en PDF : noms, matricules et adresses.
    Route::get('users/liste', [UserController::class, 'listePdf'])->name('users.liste');
    Route::post('users/matricules', [UserController::class, 'attribuerMatricules'])->name('users.matricules');
    Route::post('users/{user}/valider', [UserController::class, 'approve'])->name('users.approve');
    Route::post('users/{user}/refuser', [UserController::class, 'reject'])->name('users.reject');
    Route::post('users/{user}/renvoyer', [UserController::class, 'renvoyerCourriel'])->name('users.renvoyer');
    Route::resource('users', UserController::class)->except('show');
    Route::post('posts/{post}/visibilite', [AdminPostController::class, 'toggleVisibility'])->name('posts.visibility');
    Route::resource('posts', AdminPostController::class)->except('show');

    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    /*
     * Les modules servis par le portail : ce qui est en service, qui y a
     * acces, et par ou on les administre.
     */
    Route::get('modules', [ModuleController::class, 'index'])->name('modules.index');
    Route::post('modules/{application}/etat', [ModuleController::class, 'toggle'])->name('modules.toggle');
    Route::post('modules/{application}/attribuer', [ModuleController::class, 'attribuerATous'])
        ->name('modules.attribuer');

    /*
     * Envoi des courriels : reglages du relais et essai.
     */
    Route::get('email', [ReglageEmailController::class, 'index'])->name('email.index');
    Route::put('email', [ReglageEmailController::class, 'update'])->name('email.update');
    Route::post('email/essai', [ReglageEmailController::class, 'tester'])->name('email.test');

    // Modeles : relire et essayer chaque courriel de la plateforme.
    Route::get('email/modeles', [ModeleEmailController::class, 'index'])->name('email.modeles');
    Route::get('email/modeles/{cle}/apercu', [ModeleEmailController::class, 'apercu'])->name('email.apercu');
    Route::post('email/modeles/{cle}/envoyer', [ModeleEmailController::class, 'envoyer'])->name('email.envoyer');

    Route::get('journal', [AccessLogController::class, 'index'])->name('logs.index');
    Route::get('journal/export', [AccessLogController::class, 'exporter'])->name('logs.export');
});
