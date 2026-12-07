<?php

namespace Tests\Feature\Modules;

use App\Models\Badgeage;
use App\Models\Pointeuse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le rattrapage lit le journal de la pointeuse (ISAPI AcsEvent) depuis le
 * dernier numero connu. Aucun appareil n'est contacte : Http::fake repond a
 * sa place.
 */
class RattrapagePointeuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('hikvision.url', 'https://lecteur.test');
        config()->set('hikvision.utilisateur', 'admin');
        config()->set('hikvision.mot_de_passe', 'secret-de-test');
        config()->set('presence.rattrapage.par_page', 2);
        Http::preventStrayRequests();
    }

    /** @return array<string, mixed> */
    private function evenement(int $serial, int $minor = 75, string $numero = '260147'): array
    {
        return [
            'major' => 5, 'minor' => $minor, 'time' => '2026-11-13T07:5'.($serial % 10).':00+01:00',
            'employeeNoString' => $numero, 'serialNo' => $serial, 'currentVerifyMode' => 'faceOrFpOrCardOrPw',
        ];
    }

    private function page(array $evenements, bool $encore): array
    {
        return ['AcsEvent' => [
            'searchID' => 'x', 'responseStatusStrg' => $encore ? 'MORE' : 'OK',
            'numOfMatches' => count($evenements), 'totalMatches' => 3, 'InfoList' => $evenements,
        ]];
    }

    public function test_la_commande_rattrape_page_par_page_depuis_le_dernier_numero(): void
    {
        $agent = User::factory()->create(['matricule' => 'LM-260147']);
        $pointeuse = Pointeuse::create(['nom' => 'Entrée IUM', 'dernier_serial' => 40]);

        Http::fakeSequence('lecteur.test/ISAPI/AccessControl/AcsEvent*')
            ->push($this->page([$this->evenement(41), $this->evenement(42, 76)], true))
            ->push($this->page([$this->evenement(43)], false));

        $this->artisan('pointeuses:rattraper')->assertSuccessful();

        $this->assertSame([41, 43], Badgeage::orderBy('serial_no')->pluck('serial_no')->all());
        $this->assertSame($agent->id, Badgeage::first()->user_id);
        $this->assertSame('rattrapage', Badgeage::first()->source);
        $this->assertSame(43, $pointeuse->refresh()->dernier_serial);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $requete) => $requete['AcsEventCond']['beginSerialNo'] === 41
            && $requete['AcsEventCond']['major'] === 5
            && $requete['AcsEventCond']['searchResultPosition'] === 0);
        Http::assertSent(fn (Request $requete) => $requete['AcsEventCond']['searchResultPosition'] === 2);
    }

    public function test_un_appareil_qui_ignore_le_numero_de_depart_ne_cree_pas_de_doublon(): void
    {
        $pointeuse = Pointeuse::create(['nom' => 'Entrée IUM', 'dernier_serial' => 41]);

        Http::fake(['lecteur.test/*' => Http::response($this->page([$this->evenement(40), $this->evenement(41), $this->evenement(42)], false))]);

        $this->artisan('pointeuses:rattraper', ['pointeuse' => $pointeuse->id])->assertSuccessful();

        $this->assertSame([42], Badgeage::pluck('serial_no')->all());
    }

    public function test_relancer_le_rattrapage_n_ajoute_rien(): void
    {
        Pointeuse::create(['nom' => 'Entrée IUM']);
        Http::fake(['lecteur.test/*' => Http::response($this->page([$this->evenement(1), $this->evenement(2)], false))]);

        $this->artisan('pointeuses:rattraper', ['--depuis' => 0])->assertSuccessful();
        $this->artisan('pointeuses:rattraper', ['--depuis' => 0])->assertSuccessful();

        $this->assertSame(2, Badgeage::count());
    }

    public function test_l_adresse_propre_a_la_pointeuse_l_emporte_sur_celle_du_env(): void
    {
        Pointeuse::create(['nom' => 'Annexe', 'adresse_locale' => 'https://annexe.test']);
        Http::fake(['annexe.test/*' => Http::response($this->page([], false))]);

        $this->artisan('pointeuses:rattraper')->assertSuccessful();

        Http::assertSent(fn (Request $requete) => str_starts_with($requete->url(), 'https://annexe.test/ISAPI/AccessControl/AcsEvent'));
    }

    public function test_sans_mot_de_passe_on_ne_sort_pas_sur_le_reseau(): void
    {
        config()->set('hikvision.mot_de_passe', null);
        Pointeuse::create(['nom' => 'Entrée IUM']);

        $this->artisan('pointeuses:rattraper')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_un_refus_d_identifiants_est_signale(): void
    {
        Pointeuse::create(['nom' => 'Entrée IUM']);
        Http::fake(['lecteur.test/*' => Http::response('', 401)]);

        $this->artisan('pointeuses:rattraper')
            ->expectsOutputToContain('refusé l’identifiant')
            ->assertFailed();
    }
}
