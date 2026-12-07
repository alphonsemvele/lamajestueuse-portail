<?php

namespace Tests\Feature\Modules;

use App\Models\Agent;
use App\Models\Ajustement;
use App\Models\Application;
use App\Models\Badgeage;
use App\Models\Bulletin;
use App\Models\CategorieRh;
use App\Models\CheckIn;
use App\Models\Contrat;
use App\Models\CorrectionPresence;
use App\Models\Echelon;
use App\Models\Employeur;
use App\Models\HoraireTravail;
use App\Models\JustificationAbsence;
use App\Models\Pointeuse;
use App\Models\ReglagePresence;
use App\Models\User;
use App\Services\Presence\CalculPresence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Le controle de presence cote RH : le calcul des journees, les ecrans, les
 * droits, et le lien avec la paie.
 *
 * On se place le jeudi 19 novembre 2026 a 18 h, heure de Douala. Le
 * lundi 16 est le premier jour suivi.
 */
class ControlePresenceTest extends TestCase
{
    use RefreshDatabase;

    private Application $module;

    private Application $appIum;

    private Application $appIfpm;

    private Employeur $ium;

    private Employeur $ifpm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setTimezone('Africa/Douala')->setDate(2026, 11, 19)->setTime(18, 0));
        config()->set('presence.debut_suivi', '2026-11-16');

        $this->module = Application::factory()->module('personnel')->create(['name' => 'Personnel & paie']);
        Application::factory()->module('arrivee_depart')->create(['name' => 'Arrivée / Départ']);
        $this->appIum = Application::factory()->create(['name' => 'IUM']);
        $this->appIfpm = Application::factory()->create(['name' => 'IFPM']);

        $this->ium = Employeur::create(['nom' => 'Institut Universitaire', 'sigle' => 'IUM', 'application_id' => $this->appIum->id]);
        $this->ifpm = Employeur::create(['nom' => 'Institut de Formation', 'sigle' => 'IFPM', 'application_id' => $this->appIfpm->id]);
    }

    private function gestionnaire(string $role = 'rh', Employeur ...$entites): User
    {
        $user = User::factory()->create(['dans_le_personnel' => false]);
        $user->applications()->attach($this->module, ['role_in_app' => $role, 'roles' => json_encode([$role])]);
        $user->employeursRh()->attach(collect($entites ?: [$this->ium])->pluck('id')->all());

        return $user;
    }

    private function agent(string $nom = 'NKOA', ?Application $institut = null): User
    {
        $user = User::factory()->create(['lastname' => $nom, 'created_at' => '2026-01-01 00:00:00']);
        $user->applications()->attach($institut ?? $this->appIum);

        return $user;
    }

    /** Une journee, heures de Douala. */
    private function journee(User $user, string $jour, ?string $arrivee, ?string $sortie = null, string $source = 'pointeuse'): void
    {
        $utc = fn (?string $h) => $h ? CarbonImmutable::parse("$jour $h", 'Africa/Douala')->utc() : null;

        CheckIn::create([
            'user_id' => $user->id, 'work_date' => $jour, 'source' => $source,
            'checked_in_at' => $utc($arrivee), 'checked_out_at' => $utc($sortie),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function semaine(User $user): array
    {
        return collect(app(CalculPresence::class)->jours($user, '2026-11-14', '2026-11-21'))->keyBy('date')->all();
    }

    // ----------------------------------------------------------------- calcul

    public function test_le_calcul_distingue_present_retard_depart_anticipe_et_absent(): void
    {
        $agent = $this->agent();
        $this->journee($agent, '2026-11-16', '07:55', '17:02');
        $this->journee($agent, '2026-11-17', '08:40', '17:10');
        $this->journee($agent, '2026-11-18', '08:10', '15:30');

        $jours = $this->semaine($agent);

        $this->assertSame('non_suivi', $jours['2026-11-14']['statut']);
        $this->assertSame('present', $jours['2026-11-16']['statut']);
        $this->assertSame('07:55', $jours['2026-11-16']['arrivee']);
        $this->assertSame(547, $jours['2026-11-16']['minutesTravaillees']);
        $this->assertSame('retard', $jours['2026-11-17']['statut']);
        $this->assertSame(40, $jours['2026-11-17']['retard']);
        // 10 minutes de retard : dans la tolerance de 15.
        $this->assertSame('depart_anticipe', $jours['2026-11-18']['statut']);
        $this->assertSame(0, $jours['2026-11-18']['retard']);
        $this->assertSame(90, $jours['2026-11-18']['departAnticipe']);
        $this->assertSame('absent', $jours['2026-11-19']['statut']);
        $this->assertSame('a_venir', $jours['2026-11-20']['statut']);
        $this->assertSame('a_venir', $jours['2026-11-21']['statut']);
    }

    public function test_une_justification_validee_couvre_l_absence_et_pas_celle_en_attente(): void
    {
        $agent = $this->agent();
        JustificationAbsence::create(['user_id' => $agent->id, 'type' => 'maladie', 'du' => '2026-11-16', 'au' => '2026-11-17', 'statut' => 'validee']);
        JustificationAbsence::create(['user_id' => $agent->id, 'type' => 'permission', 'du' => '2026-11-18', 'au' => '2026-11-18', 'statut' => 'en_attente']);

        $jours = $this->semaine($agent);

        $this->assertSame('justifie', $jours['2026-11-16']['statut']);
        $this->assertSame('Maladie', $jours['2026-11-17']['justification']);
        $this->assertSame('absent', $jours['2026-11-18']['statut']);
        $this->assertTrue($jours['2026-11-18']['justificationEnAttente']);
    }

    public function test_le_week_end_et_les_feries_ne_sont_pas_des_absences(): void
    {
        config()->set('presence.debut_suivi', '2026-11-01');
        $agent = $this->agent();

        $jours = collect(app(CalculPresence::class)->jours($agent, '2026-11-01', '2026-11-02'))->keyBy('date');
        $this->assertSame('non_ouvre', $jours['2026-11-01']['statut']);
        $this->assertSame('absent', $jours['2026-11-02']['statut']);

        config()->set('presence.feries_mobiles', ['2026-11-17']);
        $this->assertSame('ferie', $this->semaine($agent)['2026-11-17']['statut']);
    }

    public function test_l_horaire_de_l_agent_prime_sur_celui_de_l_employeur_puis_sur_le_defaut(): void
    {
        $agent = $this->agent();
        $this->journee($agent, '2026-11-16', '07:20');

        HoraireTravail::create(['nom' => 'Défaut', 'heure_arrivee' => '07:00', 'heure_depart' => '15:00', 'tolerance_minutes' => 0, 'jours_ouvres' => [1, 2, 3, 4, 5], 'par_defaut' => true]);
        $this->assertSame(20, $this->semaine($agent)['2026-11-16']['retard']);

        $employeur = HoraireTravail::create(['nom' => 'IUM', 'heure_arrivee' => '07:30', 'heure_depart' => '16:00', 'tolerance_minutes' => 0, 'jours_ouvres' => [1, 2, 3, 4, 5, 6]]);
        $this->ium->update(['horaire_travail_id' => $employeur->id]);
        $this->assertSame('present', $this->semaine($agent->refresh())['2026-11-16']['statut']);

        $propre = HoraireTravail::create(['nom' => 'Garde', 'heure_arrivee' => '06:00', 'heure_depart' => '14:00', 'tolerance_minutes' => 5, 'jours_ouvres' => [1]]);
        $agent->update(['horaire_travail_id' => $propre->id]);
        $jours = $this->semaine($agent->refresh());
        $this->assertSame(80, $jours['2026-11-16']['retard']);
        $this->assertSame('non_ouvre', $jours['2026-11-17']['statut']);
    }

    public function test_la_synthese_du_mois(): void
    {
        $agent = $this->agent();
        $this->journee($agent, '2026-11-16', '07:55', '17:00');
        $this->journee($agent, '2026-11-17', '08:40', '17:00');
        JustificationAbsence::create(['user_id' => $agent->id, 'type' => 'mission', 'du' => '2026-11-18', 'au' => '2026-11-18', 'statut' => 'validee']);

        $synthese = app(CalculPresence::class)->synthese($agent, 11, 2026);

        $this->assertSame(4, $synthese['joursOuvres']);
        // Du lundi 16 au lundi 30 : onze jours ouvres suivis.
        $this->assertSame(11, $synthese['joursOuvresDuMois']);
        $this->assertSame(2, $synthese['presents']);
        $this->assertSame(1, $synthese['absencesJustifiees']);
        $this->assertSame(1, $synthese['absencesNonJustifiees']);
        $this->assertSame(1, $synthese['retards']);
        $this->assertSame(40, $synthese['minutesRetard']);
        $this->assertEquals(17.4, $synthese['heures']);
    }

    // ------------------------------------------------------------------ ecrans

    public function test_le_tableau_du_jour_se_limite_au_perimetre(): void
    {
        $present = $this->agent('ABENA');
        $this->agent('BELLA');
        $this->agent('ETOGA', $this->appIfpm);
        $this->journee($present, '2026-11-19', '08:30');

        $this->actingAs($this->gestionnaire('rh', $this->ium))
            ->get(route('personnel.controle.jour'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('modules/personnel/controle/jour')
                ->has('lignes', 2)
                ->where('lignes.0.statut', 'absent')
                ->where('compte.presents', 1)
                ->where('compte.retards', 1)
                ->where('compte.absents', 1));
    }

    public function test_un_gestionnaire_ne_filtre_pas_sur_une_entite_hors_perimetre(): void
    {
        $this->actingAs($this->gestionnaire('rh', $this->ium))
            ->get(route('personnel.controle.jour', ['employeur' => $this->ifpm->id]))
            ->assertForbidden();
    }

    public function test_un_employe_ordinaire_n_entre_pas(): void
    {
        $this->actingAs($this->agent())->get(route('personnel.controle.jour'))->assertForbidden();
        $this->actingAs($this->agent())->get(route('personnel.controle.registre'))->assertForbidden();
    }

    public function test_le_registre_du_mois_et_son_export(): void
    {
        $agent = $this->agent('ABENA');
        $this->journee($agent, '2026-11-16', '08:40', '17:00');
        $rh = $this->gestionnaire('rh', $this->ium);

        $this->actingAs($rh)->get(route('personnel.controle.registre', ['mois' => 11, 'annee' => 2026]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('jours', 30)
                ->has('lignes', 1)
                ->where('lignes.0.jours.15.statut', 'retard')
                ->where('lignes.0.synthese.absencesNonJustifiees', 3));

        $reponse = $this->actingAs($rh)->get(route('personnel.controle.registre.export', ['mois' => 11, 'annee' => 2026]));
        $reponse->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $reponse->streamedContent();
        $this->assertStringContainsString('Absences non justifiées', $csv);
        $this->assertStringContainsString(';R;A;A;A;', $csv);
    }

    public function test_la_rh_enregistre_et_tranche_une_justification(): void
    {
        Storage::fake('local');
        $agent = $this->agent();
        $rh = $this->gestionnaire();

        $this->actingAs($rh)->post(route('personnel.controle.justifications.store'), [
            'user_id' => $agent->id, 'type' => 'maladie', 'du' => '2026-11-18', 'au' => '2026-11-19',
            'motif' => 'Certificat du Dr Mballa', 'statut' => 'en_attente',
            'piece' => UploadedFile::fake()->create('certificat.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $justification = JustificationAbsence::sole();
        $this->assertSame('en_attente', $justification->statut);
        Storage::disk('local')->assertExists($justification->piece);

        $this->actingAs($rh)->put(route('personnel.controle.justifications.trancher', $justification), ['decision' => 'validee'])
            ->assertSessionHasNoErrors();

        $this->assertSame('validee', $justification->refresh()->statut);
        $this->assertSame($rh->id, $justification->decide_par);
        $this->assertSame('justifie', $this->semaine($agent)['2026-11-18']['statut']);

        $this->actingAs($rh)->get(route('personnel.controle.justifications.piece', $justification))->assertOk();
    }

    public function test_une_justification_hors_perimetre_est_refusee(): void
    {
        $autre = $this->agent('ETOGA', $this->appIfpm);

        $this->actingAs($this->gestionnaire('rh', $this->ium))->post(route('personnel.controle.justifications.store'), [
            'user_id' => $autre->id, 'type' => 'conge', 'du' => '2026-11-18', 'au' => '2026-11-19',
        ])->assertForbidden();
    }

    public function test_une_correction_est_tracee_et_tient_face_a_la_pointeuse(): void
    {
        $agent = $this->agent();
        $this->journee($agent, '2026-11-18', null, '17:00');
        $rh = $this->gestionnaire();

        $this->actingAs($rh)->post(route('personnel.controle.corrections.store'), [
            'user_id' => $agent->id, 'jour' => '2026-11-18', 'heure_arrivee' => '07:50', 'motif' => 'Oubli de badge, vu par le surveillant',
        ])->assertSessionHasNoErrors();

        $correction = CorrectionPresence::sole();
        $this->assertSame($rh->id, $correction->saisi_par);
        $this->assertSame('17:00', $correction->avant['sortie']);

        $ligne = CheckIn::sole();
        $this->assertSame('correction', $ligne->source);
        $this->assertSame('present', $this->semaine($agent)['2026-11-18']['statut']);

        // Un passage arrive ensuite : la journee corrigee ne bouge pas.
        $pointeuse = Pointeuse::create(['nom' => 'Entrée']);
        $this->postJson('/api/pointeuses/'.$pointeuse->jeton.'/evenements', [
            'major' => 5, 'minor' => 75, 'time' => '2026-11-18T10:00:00+01:00', 'serialNo' => 1,
            'employeeNoString' => $agent->numeroDansLaPointeuse(),
        ])->assertOk();

        $this->assertSame('07:50', $this->semaine($agent)['2026-11-18']['arrivee']);
    }

    public function test_on_ne_corrige_pas_une_journee_future(): void
    {
        $this->actingAs($this->gestionnaire())->post(route('personnel.controle.corrections.store'), [
            'user_id' => $this->agent()->id, 'jour' => '2026-11-25', 'heure_arrivee' => '08:00', 'motif' => 'Essai',
        ])->assertSessionHasErrors('jour');
    }

    public function test_un_simple_consultant_ne_corrige_rien(): void
    {
        $lecteur = User::factory()->create();
        $lecteur->applications()->attach($this->module);

        $this->actingAs($lecteur)->post(route('personnel.controle.corrections.store'), [
            'user_id' => $this->agent()->id, 'jour' => '2026-11-18', 'heure_arrivee' => '08:00', 'motif' => 'Essai',
        ])->assertForbidden();
    }

    // ------------------------------------------------------ pointeuses, horaires

    public function test_la_drh_cree_une_pointeuse_et_obtient_son_adresse(): void
    {
        $drh = $this->gestionnaire('drh', $this->ium);

        $this->actingAs($drh)->post(route('personnel.controle.pointeuses.store'), [
            'nom' => 'Entrée IUM', 'modele' => 'DS-K1T321MFWX', 'employeur_id' => $this->ium->id,
        ])->assertSessionHasNoErrors();

        $pointeuse = Pointeuse::sole();
        $this->assertSame(48, strlen($pointeuse->jeton));

        $this->actingAs($drh)->get(route('personnel.controle.pointeuses'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pointeuses.0.url', url('/api/pointeuses/'.$pointeuse->jeton.'/evenements'))
                ->where('estPilote', true));

        $ancien = $pointeuse->jeton;
        $this->actingAs($drh)->post(route('personnel.controle.pointeuses.jeton', $pointeuse));
        $this->assertNotSame($ancien, $pointeuse->refresh()->jeton);
        $this->postJson('/api/pointeuses/'.$ancien.'/evenements', ['eventType' => 'heartBeat'])->assertNotFound();
    }

    public function test_un_gestionnaire_limite_ne_touche_pas_a_la_pointeuse_d_une_autre_entite(): void
    {
        $pointeuse = Pointeuse::create(['nom' => 'Entrée IFPM', 'employeur_id' => $this->ifpm->id]);
        $rh = $this->gestionnaire('rh', $this->ium);

        $this->actingAs($rh)->post(route('personnel.controle.pointeuses.jeton', $pointeuse))->assertForbidden();
        $this->actingAs($rh)->get(route('personnel.controle.pointeuses'))
            ->assertInertia(fn (Assert $page) => $page->has('pointeuses', 0)->where('reglages', null));
        $this->actingAs($rh)->put(route('personnel.controle.reglages'), ['reseaux' => '203.0.113.10'])->assertForbidden();
    }

    public function test_les_reglages_refusent_une_adresse_mal_formee(): void
    {
        $admin = User::factory()->superadmin()->create();

        $this->actingAs($admin)->put(route('personnel.controle.reglages'), ['reseaux' => "203.0.113.10\n10.0.0.0/33"])
            ->assertSessionHasErrors('reseaux');

        $this->actingAs($admin)->put(route('personnel.controle.reglages'), ['reseaux' => '203.0.113.10, 2001:db8::/32', 'proposer_retenue' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(['203.0.113.10', '2001:db8::/32'], ReglagePresence::actuels()->reseaux());
        $this->assertTrue(ReglagePresence::actuels()->proposer_retenue_absences);
    }

    public function test_un_numero_inconnu_s_associe_a_un_agent_et_ses_passages_le_suivent(): void
    {
        $agent = $this->agent();
        $pointeuse = Pointeuse::create(['nom' => 'Entrée', 'employeur_id' => $this->ium->id]);

        foreach ([['2026-11-18T07:55:00+01:00', 1], ['2026-11-18T17:05:00+01:00', 2]] as [$heure, $serial]) {
            $this->postJson('/api/pointeuses/'.$pointeuse->jeton.'/evenements', [
                'major' => 5, 'minor' => 38, 'time' => $heure, 'serialNo' => $serial, 'employeeNoString' => '4242',
            ])->assertOk();
        }

        $this->assertSame(0, CheckIn::count());

        $this->actingAs($this->gestionnaire('rh', $this->ium))
            ->post(route('personnel.controle.badgeages.associer', Badgeage::first()), ['user_id' => $agent->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('4242', $agent->refresh()->numero_pointeuse);
        $this->assertSame(2, Badgeage::where('user_id', $agent->id)->count());
        $this->assertSame('present', $this->semaine($agent)['2026-11-18']['statut']);
    }

    public function test_la_fiche_de_l_agent_regle_ses_identifiants_de_pointeuse(): void
    {
        $agent = $this->agent();
        $autre = $this->agent('BELLA');
        $autre->update(['numero_carte' => '99887766']);
        $rh = $this->gestionnaire();

        $this->actingAs($rh)->put(route('personnel.presence.agent', $agent), ['numero_carte' => '99887766'])
            ->assertSessionHasErrors('numero_carte');

        $this->actingAs($rh)->put(route('personnel.presence.agent', $agent), ['numero_pointeuse' => '17', 'numero_carte' => '1710198628'])
            ->assertSessionHasNoErrors();

        $this->assertSame('17', $agent->refresh()->numeroDansLaPointeuse());

        $this->actingAs($rh)->get(route('personnel.agents.show', $agent))
            ->assertInertia(fn (Assert $page) => $page
                ->where('presence.identifiants.numeroPointeuse', '17')
                ->where('presence.mois', '2026-11')
                ->has('presence.jours', 30));
    }

    public function test_un_horaire_par_defaut_chasse_l_autre(): void
    {
        $rh = $this->gestionnaire();
        $donnees = ['heure_arrivee' => '07:30', 'heure_depart' => '16:30', 'tolerance_minutes' => 10, 'jours_ouvres' => [1, 2, 3, 4, 5], 'par_defaut' => true];

        $this->actingAs($rh)->post(route('personnel.controle.horaires.store'), ['nom' => 'A'] + $donnees)->assertSessionHasNoErrors();
        $this->actingAs($rh)->post(route('personnel.controle.horaires.store'), ['nom' => 'B'] + $donnees)->assertSessionHasNoErrors();

        $this->assertSame(['B'], HoraireTravail::where('par_defaut', true)->pluck('nom')->all());

        $this->actingAs($rh)->put(route('personnel.controle.horaires.employeur', $this->ium), ['horaire_travail_id' => HoraireTravail::first()->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($rh)->put(route('personnel.controle.horaires.employeur', $this->ifpm), ['horaire_travail_id' => null])
            ->assertForbidden();
    }

    // ---------------------------------------------------------------- employe

    public function test_l_employe_voit_ses_presences_du_mois(): void
    {
        $agent = $this->agent();
        $this->journee($agent, '2026-11-17', '08:40', '17:00');

        $this->actingAs($agent)->get(route('mes-passages.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('modules/mes-passages/index')
                ->where('presence.synthese.retards', 1)
                ->where('presence.jours.16.arrivee', '08:40'));
    }

    // -------------------------------------------------------------------- paie

    /** Un brouillon de novembre pour l'agent, a 220 000 F de base. */
    private function bulletin(User $agent): Bulletin
    {
        $categorie = CategorieRh::create(['libelle' => 'Enseignants']);
        $echelon = Echelon::create(['categorie_rh_id' => $categorie->id, 'numero' => 1, 'salaire' => 220000]);
        $dossier = Agent::create(['user_id' => $agent->id]);
        $contrat = Contrat::create([
            'agent_id' => $dossier->id, 'employeur_id' => $this->ium->id, 'type' => 'cdi', 'date_debut' => '2026-01-01',
            'quotite' => 100, 'echelon_id' => $echelon->id, 'statut' => 'actif',
        ]);

        return Bulletin::create([
            'contrat_id' => $contrat->id, 'employeur_id' => $this->ium->id, 'agent_id' => $dossier->id,
            'mois' => 11, 'annee' => 2026, 'statut' => 'brouillon',
            'salaire_base' => 220000, 'total_indemnites' => 0, 'total_retenues' => 0, 'salaire_net' => 220000, 'detail' => [],
        ]);
    }

    public function test_le_bulletin_montre_la_presence_sans_rien_retenir_par_defaut(): void
    {
        $agent = $this->agent();
        $bulletin = $this->bulletin($agent);
        $drh = $this->gestionnaire('drh');

        $this->actingAs($drh)->get(route('personnel.paie.bulletin', $bulletin))
            ->assertInertia(fn (Assert $page) => $page
                ->where('presence.absencesNonJustifiees', 4)
                ->where('retenueAbsences', null)
                ->where('retenueAbsencesActivee', false));

        $this->actingAs($drh)->post(route('personnel.paie.retenue-absences', $bulletin))->assertSessionHasErrors('ajustement');
        $this->assertSame(0, Ajustement::count());
        $this->assertSame(220000.0, (float) $bulletin->refresh()->salaire_net);
    }

    public function test_la_retenue_activee_se_propose_et_ne_se_pose_que_sur_demande(): void
    {
        ReglagePresence::create(['proposer_retenue_absences' => true]);
        $agent = $this->agent();
        $this->journee($agent, '2026-11-16', '07:55', '17:00');
        $bulletin = $this->bulletin($agent);
        $drh = $this->gestionnaire('drh');

        // 3 absences sur les 11 jours ouvres suivis de novembre : 220 000 / 11 x 3.
        $this->actingAs($drh)->get(route('personnel.paie.bulletin', $bulletin))
            ->assertInertia(fn (Assert $page) => $page
                ->where('retenueAbsences.jours', 3)
                ->where('retenueAbsences.joursOuvres', 11)
                ->where('retenueAbsences.montant', 60000));

        // Proposee, rien n'est encore retenu.
        $this->assertSame(0, Ajustement::count());

        $this->actingAs($drh)->post(route('personnel.paie.retenue-absences', $bulletin))->assertSessionHasNoErrors();

        $ajustement = Ajustement::sole();
        $this->assertSame('retenue', $ajustement->type);
        $this->assertSame('Absences non justifiées (3 j)', $ajustement->libelle);
        $this->assertSame(160000.0, (float) $bulletin->refresh()->salaire_net);

        // Une seconde demande ne retient pas deux fois.
        $this->actingAs($drh)->post(route('personnel.paie.retenue-absences', $bulletin))->assertSessionHasErrors('ajustement');
        $this->assertSame(1, Ajustement::count());
    }
}
