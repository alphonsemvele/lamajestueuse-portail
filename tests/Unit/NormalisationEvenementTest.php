<?php

namespace Tests\Unit;

use App\Services\Presence\NormalisationEvenement;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * La lecture des annonces Hikvision, hors de toute base : les formes que
 * l'appareil emploie, et ce qu'on en retient.
 */
class NormalisationEvenementTest extends TestCase
{
    private NormalisationEvenement $lecture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lecture = new NormalisationEvenement;
    }

    public function test_un_evenement_acs_event_est_lu_et_ramene_a_l_heure_de_douala(): void
    {
        // Releve reel : horloge de l'appareil encore en UTC+8.
        $lu = $this->lecture->normaliser([
            'major' => 5, 'minor' => 1, 'time' => '2026-11-12T21:59:54+08:00', 'cardNo' => '1710198628',
            'cardType' => 1, 'cardReaderNo' => 1, 'doorNo' => 1, 'employeeNoString' => '1', 'serialNo' => 34,
            'userType' => 'normal', 'currentVerifyMode' => 'faceOrFpOrCardOrPw', 'mask' => 'unknown',
        ]);

        $this->assertSame('passage', $lu['nature']);
        $this->assertSame('1', $lu['numero_employe']);
        $this->assertSame('1710198628', $lu['numero_carte']);
        $this->assertSame(34, $lu['serial']);
        $this->assertSame('2026-11-12 14:59:54', $lu['horodatage']->format('Y-m-d H:i:s'));
        $this->assertSame('Africa/Douala', $lu['horodatage']->getTimezone()->getName());
    }

    public function test_un_visage_non_reconnu_n_est_pas_un_passage(): void
    {
        $lu = $this->lecture->normaliser([
            'major' => 5, 'minor' => 76, 'time' => '2026-11-12T22:27:08+08:00', 'serialNo' => 41,
            'currentVerifyMode' => 'faceOrFpOrCardOrPw', 'mask' => 'no', 'FaceRect' => ['height' => 0.3],
        ]);

        $this->assertSame('ignore', $lu['nature']);
    }

    public function test_une_porte_qui_se_referme_n_est_pas_un_passage(): void
    {
        $lu = $this->lecture->normaliser([
            'major' => 5, 'minor' => 22, 'time' => '2026-11-12T22:00:00+08:00', 'doorNo' => 1,
            'serialNo' => 36, 'currentVerifyMode' => 'invalid',
        ]);

        $this->assertSame('ignore', $lu['nature']);
    }

    public function test_un_succes_qui_ne_designe_personne_est_ignore(): void
    {
        $lu = $this->lecture->normaliser(['major' => 5, 'minor' => 75, 'time' => '2026-11-12T08:00:00+01:00', 'cardNo' => '0000']);

        $this->assertSame('ignore', $lu['nature']);
        $this->assertSame('ne designe personne', $lu['motif']);
    }

    public function test_l_enveloppe_de_l_envoi_est_lue_avec_son_sens(): void
    {
        $lu = $this->lecture->normaliser([
            'ipAddress' => '192.168.1.64',
            'dateTime' => '2026-11-13T07:58:12+01:00',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'deviceName' => 'Entrée IUM', 'majorEventType' => 5, 'subEventType' => 38,
                'employeeNoString' => '260147', 'serialNo' => 512, 'attendanceStatus' => 'checkIn',
                'currentVerifyMode' => 'cardOrFaceOrFp',
            ],
        ]);

        $this->assertSame('passage', $lu['nature']);
        $this->assertSame('entree', $lu['sens']);
        $this->assertSame('260147', $lu['numero_employe']);
        $this->assertSame('07:58:12', $lu['horodatage']->format('H:i:s'));
        $this->assertSame('Entrée IUM', $lu['appareil']);
    }

    public function test_une_heure_sans_decalage_est_celle_du_cameroun(): void
    {
        $this->assertSame('2026-11-13 07:58:12', $this->lecture->horodatage('2026-11-13T07:58:12')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-13 08:58:12', $this->lecture->horodatage('2026-11-13T07:58:12Z')->format('Y-m-d H:i:s'));
        $this->assertNull($this->lecture->horodatage('pas une date'));
    }

    public function test_un_battement_de_coeur_est_reconnu(): void
    {
        $lu = $this->lecture->normaliser(['ipAddress' => '192.168.1.64', 'eventType' => 'heartBeat', 'dateTime' => '2026-11-13T08:00:00+01:00']);

        $this->assertSame('battement', $lu['nature']);
    }

    public function test_un_envoi_multipart_livre_son_evenement(): void
    {
        $requete = Request::create('/api/pointeuses/x/evenements', 'POST', [
            'event_log' => json_encode(['eventType' => 'AccessControllerEvent', 'AccessControllerEvent' => ['subEventType' => 75, 'employeeNoString' => '7']]),
        ]);
        $requete->headers->set('Content-Type', 'multipart/form-data; boundary=x');

        $evenements = $this->lecture->extraire($requete);

        $this->assertCount(1, $evenements);
        $this->assertSame('7', $evenements[0]['AccessControllerEvent']['employeeNoString']);
    }

    public function test_une_liste_acs_event_se_deplie(): void
    {
        $requete = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'AcsEvent' => ['InfoList' => [['major' => 5, 'minor' => 1], ['major' => 5, 'minor' => 38]]],
        ]));

        $this->assertCount(2, $this->lecture->extraire($requete));
    }

    public function test_un_corps_json_sans_en_tete_est_lu_quand_meme(): void
    {
        $requete = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{"eventType":"heartBeat"}');

        $this->assertSame('heartBeat', $this->lecture->extraire($requete)[0]['eventType']);
    }
}
