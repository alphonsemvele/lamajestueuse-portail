<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le controle de presence : les pointeuses, ce qu'elles annoncent, et ce
 * que le service RH en fait.
 *
 * La presence d'une journee reste dans check_ins — la meme table que le
 * bouton « Pointer » du tableau de bord. Une colonne dit d'ou elle vient :
 * du bouton, d'une pointeuse, ou d'une correction de la RH. Les passages
 * bruts, eux, sont gardes a part et ne se modifient jamais : c'est la piece
 * a laquelle on revient en cas de doute.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('horaires_travail', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->string('heure_arrivee', 5);
            $table->string('heure_depart', 5);
            $table->unsignedSmallInteger('tolerance_minutes')->default(15);
            // Jours ouvres en numerotation ISO : 1 = lundi … 7 = dimanche.
            $table->json('jours_ouvres');
            $table->boolean('par_defaut')->default(false);
            $table->timestamps();
        });

        Schema::create('pointeuses', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->string('modele')->nullable();
            $table->string('numero_serie')->nullable();
            $table->foreignId('employeur_id')->nullable()->constrained()->nullOnDelete();
            // L'adresse locale de l'appareil, pour le rattrapage seulement :
            // le portail ne l'atteint que s'il est sur le meme reseau.
            $table->string('adresse_locale')->nullable();
            // Le secret que l'appareil porte dans l'URL ou il pousse.
            $table->string('jeton', 64)->unique();
            $table->boolean('actif')->default(true);
            $table->timestamp('dernier_contact_le')->nullable();
            $table->string('derniere_ip', 45)->nullable();
            $table->unsignedBigInteger('dernier_serial')->nullable();
            $table->timestamps();
        });

        Schema::create('badgeages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointeuse_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('serial_no')->nullable();
            // Une meme annonce rejouee ne compte qu'une fois : la cle tient la
            // pointeuse et son numero d'evenement, ou a defaut le contenu.
            $table->string('cle', 80)->unique();
            $table->string('numero_employe', 32)->nullable()->index();
            $table->string('numero_carte', 32)->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Heure legale du Cameroun, quel que soit le fuseau de l'appareil.
            $table->dateTime('horodatage')->index();
            $table->date('jour')->index();
            $table->unsignedSmallInteger('major')->nullable();
            $table->unsignedSmallInteger('minor')->nullable();
            $table->string('mode_verification', 60)->nullable();
            $table->string('sens', 12)->nullable();
            $table->string('source', 12)->default('push');
            $table->json('charge')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'jour']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Le numero de la personne dans la pointeuse, quand il differe des
            // chiffres de son matricule ; et sa carte, quand elle en a une.
            $table->string('numero_pointeuse', 32)->nullable()->unique();
            $table->string('numero_carte', 32)->nullable()->unique();
            $table->foreignId('horaire_travail_id')->nullable()->constrained('horaires_travail')->nullOnDelete();
        });

        Schema::table('employeurs', function (Blueprint $table) {
            $table->foreignId('horaire_travail_id')->nullable()->constrained('horaires_travail')->nullOnDelete();
        });

        Schema::table('check_ins', function (Blueprint $table) {
            // manuel : le bouton du tableau de bord ; pointeuse : un appareil ;
            // correction : la RH a tranche.
            $table->string('source', 12)->default('manuel');
            $table->unsignedSmallInteger('passages')->default(0);
        });

        Schema::create('justifications_absence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->date('du');
            $table->date('au');
            $table->string('motif', 500)->nullable();
            $table->string('piece')->nullable();
            $table->string('piece_nom')->nullable();
            $table->string('statut', 12)->default('en_attente');
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'du', 'au']);
        });

        Schema::create('corrections_presence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('jour');
            $table->string('heure_arrivee', 5)->nullable();
            $table->string('heure_depart', 5)->nullable();
            $table->string('motif', 500);
            // Ce que la journee portait avant : la correction se relit.
            $table->json('avant')->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'jour']);
        });

        Schema::create('reglages_presence', function (Blueprint $table) {
            $table->id();
            // Adresses ou plages, une par ligne, en plus de celles du .env.
            $table->text('reseaux_autorises')->nullable();
            // Desactive tant que la RH ne l'a pas choisi explicitement.
            $table->boolean('proposer_retenue_absences')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reglages_presence');
        Schema::dropIfExists('corrections_presence');
        Schema::dropIfExists('justifications_absence');

        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['source', 'passages']);
        });

        Schema::table('employeurs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('horaire_travail_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('horaire_travail_id');
            $table->dropUnique(['numero_pointeuse']);
            $table->dropUnique(['numero_carte']);
            $table->dropColumn(['numero_pointeuse', 'numero_carte']);
        });

        Schema::dropIfExists('badgeages');
        Schema::dropIfExists('pointeuses');
        Schema::dropIfExists('horaires_travail');
    }
};
