<?php

namespace Tests\Feature\Modules;

use App\Models\Badgeage;
use App\Models\CheckIn;
use App\Models\Pointage;
use App\Models\Pointeuse;
use App\Models\User;
use App\Services\JetonRelais;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * La pointeuse pousse ses passages au portail : ce qui entre, ce qui est
 * garde, a qui on le rattache, et la presence qui en resulte.
 */
class ReceptionPointeuseTest extends TestCase
{
    use RefreshDatabase;

    private Pointeuse $pointeuse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pointeuse = Pointeuse::create(['nom' => 'Entrée IUM', 'modele' => 'DS-K1T321MFWX']);
    }

    private function url(?Pointeuse $pointeuse = null): string
    {
        return '/api/pointeuses/'.($pointeuse ?? $this->pointeuse)->jeton.'/evenements';
    }

    /** @return array<string, mixed> */
    private function envoi(string $numero = '260147', int $serial = 512, string $moment = '2026-11-13T07:58:12+01:00', int $minor = 75): array
    {
        return [
            'ipAddress' => '192.168.1.64',
            'macAddress' => 'aa:bb:cc:dd:ee:ff',
            'dateTime' => $moment,
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'deviceName' => 'Entrée IUM',
                'majorEventType' => 5,
                'subEventType' => $minor,
                'employeeNoString' => $numero,
                'serialNo' => $serial,
                'currentVerifyMode' => 'cardOrFaceOrFp',
                'attendanceStatus' => 'undefined',
            ],
        ];
    }

    public function test_un_envoi_json_est_archive_et_fait_la_presence_du_jour(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260147']);

        $this->postJson($this->url(), $this->envoi())
            ->assertOk()
            ->assertJson(['recu' => true, 'nouveaux' => 1]);

        $badgeage = Badgeage::sole();
        $this->assertSame($agent->id, $badgeage->user_id);
        $this->assertSame('2026-11-13 07:58:12', $badgeage->horodatage->format('Y-m-d H:i:s'));
        $this->assertSame(512, $this->pointeuse->refresh()->dernier_serial);
        $this->assertNotNull($this->pointeuse->dernier_contact_le);

        $presence = CheckIn::sole();
        $this->assertSame('pointeuse', $presence->source);
        $this->assertSame('2026-11-13', $presence->work_date->toDateString());
        // 07:58 a Douala, c'est 06:58 UTC.
        $this->assertSame('06:58', $presence->checked_in_at->utc()->format('H:i'));
        $this->assertNull($presence->checked_out_at);

        // Le journal du lecteur (ecran « Presence ») suit lui aussi.
        $this->assertSame(1, Pointage::count());
    }

    public function test_un_envoi_multipart_avec_photo_est_lu(): void
    {
        User::factory()->create(['matricule' => 'LM-260147']);

        $this->post($this->url(), [
            'event_log' => json_encode($this->envoi()),
            'Picture' => UploadedFile::fake()->image('visage.jpg'),
        ])->assertOk()->assertJson(['nouveaux' => 1]);

        $this->assertSame(1, Badgeage::count());
    }

    public function test_la_partie_access_controller_event_est_lue_aussi(): void
    {
        $this->post($this->url(), [
            'AccessControllerEvent' => json_encode($this->envoi('42', 9)),
        ])->assertOk()->assertJson(['nouveaux' => 1]);

        $this->assertSame('42', Badgeage::sole()->numero_employe);
    }

    public function test_le_premier_passage_fait_l_arrivee_et_le_dernier_la_sortie(): void
    {
        User::factory()->create(['matricule' => 'LM-260147']);

        // Dans le desordre, comme un rattrapage peut les apporter.
        $this->postJson($this->url(), $this->envoi(serial: 3, moment: '2026-11-13T17:05:00+01:00'))->assertOk();
        $this->postJson($this->url(), $this->envoi(serial: 1, moment: '2026-11-13T07:50:00+01:00'))->assertOk();
        $this->postJson($this->url(), $this->envoi(serial: 2, moment: '2026-11-13T12:30:00+01:00'))->assertOk();

        $presence = CheckIn::sole();
        $this->assertSame('06:50', $presence->checked_in_at->utc()->format('H:i'));
        $this->assertSame('16:05', $presence->checked_out_at->utc()->format('H:i'));
        $this->assertSame(3, $presence->passages);
    }

    public function test_un_meme_evenement_recu_deux_fois_ne_compte_qu_une(): void
    {
        $this->postJson($this->url(), $this->envoi())->assertOk()->assertJson(['nouveaux' => 1]);
        $this->postJson($this->url(), $this->envoi())->assertOk()->assertJson(['nouveaux' => 0, 'doublons' => 1]);

        $this->assertSame(1, Badgeage::count());
    }

    public function test_un_battement_de_coeur_recoit_200_et_ne_garde_rien(): void
    {
        $this->postJson($this->url(), ['eventType' => 'heartBeat', 'dateTime' => '2026-11-13T08:00:00+01:00'])
            ->assertOk()
            ->assertJson(['battements' => 1, 'nouveaux' => 0]);

        $this->assertSame(0, Badgeage::count());
        $this->assertNotNull($this->pointeuse->refresh()->dernier_contact_le);
    }

    public function test_un_echec_de_reconnaissance_recoit_200_et_ne_garde_rien(): void
    {
        $this->postJson($this->url(), $this->envoi(minor: 76))->assertOk()->assertJson(['ignores' => 1]);

        $this->assertSame(0, Badgeage::count());
    }

    public function test_une_annonce_illisible_recoit_200(): void
    {
        $this->call('POST', $this->url(), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'pas du json')
            ->assertOk()
            ->assertJson(['recus' => 0]);
    }

    public function test_un_jeton_inconnu_recoit_404(): void
    {
        $this->postJson('/api/pointeuses/'.str_repeat('z', 48).'/evenements', $this->envoi())->assertNotFound();
        $this->postJson('/api/pointeuses/court/evenements', $this->envoi())->assertNotFound();

        $this->assertSame(0, Badgeage::count());
    }

    public function test_une_pointeuse_desactivee_recoit_404(): void
    {
        $this->pointeuse->update(['actif' => false]);

        $this->postJson($this->url(), $this->envoi())->assertNotFound();
    }

    public function test_la_personne_se_retrouve_par_son_numero_dans_la_pointeuse(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260001', 'numero_pointeuse' => '77']);

        $this->postJson($this->url(), $this->envoi('77'))->assertOk();

        $this->assertSame($agent->id, Badgeage::sole()->user_id);
    }

    public function test_la_personne_se_retrouve_par_sa_carte(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260002', 'numero_carte' => '1710198628']);

        $this->postJson($this->url(), [
            'major' => 5, 'minor' => 1, 'time' => '2026-11-12T21:59:54+08:00', 'cardNo' => '1710198628', 'serialNo' => 34,
        ])->assertOk();

        $this->assertSame($agent->id, Badgeage::sole()->user_id);
        $this->assertSame('2026-11-12 14:59:54', Badgeage::sole()->horodatage->format('Y-m-d H:i:s'));
    }

    public function test_la_personne_se_retrouve_par_son_matricule_tel_quel(): void
    {
        $agent = User::factory()->create(['matricule' => '1100']);

        $this->postJson($this->url(), $this->envoi('1100'))->assertOk();

        $this->assertSame($agent->id, Badgeage::sole()->user_id);
    }

    public function test_un_numero_inconnu_est_garde_sans_titulaire_et_sans_presence(): void
    {
        $this->postJson($this->url(), $this->envoi('999999'))->assertOk();

        $this->assertNull(Badgeage::sole()->user_id);
        $this->assertSame(0, CheckIn::count());
    }

    public function test_le_pointage_manuel_du_matin_se_complete_a_la_pointeuse(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260147']);
        CheckIn::create([
            'user_id' => $agent->id, 'work_date' => '2026-11-13', 'source' => 'manuel',
            'checked_in_at' => '2026-11-13 06:40:00',
        ]);

        $this->postJson($this->url(), $this->envoi(moment: '2026-11-13T17:10:00+01:00'))->assertOk();

        $presence = CheckIn::sole();
        $this->assertSame('06:40', $presence->checked_in_at->utc()->format('H:i'));
        $this->assertSame('16:10', $presence->checked_out_at->utc()->format('H:i'));
    }

    public function test_une_journee_corrigee_par_la_rh_ne_bouge_plus(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260147']);
        CheckIn::create([
            'user_id' => $agent->id, 'work_date' => '2026-11-13', 'source' => 'correction',
            'checked_in_at' => '2026-11-13 07:00:00', 'checked_out_at' => '2026-11-13 16:00:00',
        ]);

        $this->postJson($this->url(), $this->envoi(moment: '2026-11-13T06:00:00+01:00'))->assertOk();

        $this->assertSame('07:00', CheckIn::sole()->checked_in_at->utc()->format('H:i'));
    }

    public function test_l_ancienne_adresse_du_lecteur_alimente_aussi_la_presence(): void
    {
        config()->set('hikvision.portail.secret', str_repeat('e', 64));
        $agent = User::factory()->create(['matricule' => 'LM-260147']);

        $this->postJson('/api/lecteur/pointage/'.JetonRelais::jetonPointage(), $this->envoi())->assertOk();

        $this->assertSame(1, Pointage::count());
        $this->assertSame($agent->id, Badgeage::sole()->user_id);
        $this->assertSame(1, CheckIn::count());
    }
}
