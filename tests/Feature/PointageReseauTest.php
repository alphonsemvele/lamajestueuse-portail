<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\CheckIn;
use App\Models\Pointeuse;
use App\Models\ReglagePresence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Le bouton « Pointer » ne marche que depuis le reseau de l'etablissement :
 * son adresse publique de sortie, ou une plage declaree.
 */
class PointageReseauTest extends TestCase
{
    use RefreshDatabase;

    private User $employe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employe = User::factory()->create();
        // Adresses de documentation (RFC 5737 / 3849) : aucune n'est reelle.
        config()->set('presence.reseaux_autorises', ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);
        config()->set('presence.libre_si_non_configure', false);
    }

    private function pointerDepuis(string $ip)
    {
        return $this->actingAs($this->employe)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from('/')
            ->post(route('checkin.store'));
    }

    public function test_le_pointage_passe_depuis_l_adresse_de_l_etablissement(): void
    {
        $this->pointerDepuis('203.0.113.10')->assertRedirect('/')->assertSessionHasNoErrors();

        $this->assertNotNull(CheckIn::sole()->checked_in_at);
        $this->assertSame('manuel', CheckIn::sole()->source);
    }

    public function test_le_pointage_est_refuse_ailleurs_et_la_tentative_est_tracee(): void
    {
        $this->pointerDepuis('192.0.2.77')
            ->assertRedirect('/')
            ->assertSessionHasErrors(['pointage' => 'Le pointage n’est possible que depuis le réseau de l’établissement.']);

        $this->assertSame(0, CheckIn::count());
        $trace = AccessLog::where('action', 'pointage_refuse')->sole();
        $this->assertSame('192.0.2.77', $trace->ip_address);
        $this->assertSame($this->employe->id, $trace->user_id);
    }

    public function test_une_plage_cidr_est_acceptee(): void
    {
        $this->pointerDepuis('198.51.100.200')->assertSessionHasNoErrors();
        $this->assertSame(1, CheckIn::count());
    }

    public function test_l_ipv6_est_comprise(): void
    {
        $this->pointerDepuis('2001:db8:1::5')->assertSessionHasNoErrors();
        $this->pointerDepuis('2001:db9::5')->assertSessionHasErrors('pointage');
    }

    public function test_les_reseaux_saisis_par_la_rh_comptent_aussi(): void
    {
        config()->set('presence.reseaux_autorises', []);
        ReglagePresence::create(['reseaux_autorises' => "192.0.2.0/28\n"]);

        $this->pointerDepuis('192.0.2.5')->assertSessionHasNoErrors();
        $this->assertSame(1, CheckIn::count());
    }

    public function test_sans_reseau_configure_le_pointage_est_refuse(): void
    {
        config()->set('presence.reseaux_autorises', []);

        $this->pointerDepuis('203.0.113.10')->assertSessionHasErrors('pointage');
        $this->assertSame(0, CheckIn::count());
    }

    public function test_sans_reseau_configure_le_developpement_peut_choisir_de_laisser_passer(): void
    {
        config()->set('presence.reseaux_autorises', []);
        config()->set('presence.libre_si_non_configure', true);

        $this->pointerDepuis('192.0.2.77')->assertSessionHasNoErrors();
    }

    public function test_un_en_tete_x_forwarded_for_d_un_inconnu_n_est_pas_cru(): void
    {
        $this->actingAs($this->employe)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])
            ->withHeader('X-Forwarded-For', '203.0.113.10')
            ->from('/')
            ->post(route('checkin.store'))
            ->assertSessionHasErrors('pointage');
    }

    public function test_le_tableau_de_bord_dit_si_le_pointage_est_possible(): void
    {
        $this->actingAs($this->employe)->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('pointageAutorise', false));

        $this->actingAs($this->employe)->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('pointageAutorise', true));
    }

    public function test_la_pointeuse_n_est_pas_concernee_par_la_restriction(): void
    {
        $pointeuse = Pointeuse::create(['nom' => 'Entrée']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])
            ->postJson('/api/pointeuses/'.$pointeuse->jeton.'/evenements', ['eventType' => 'heartBeat'])
            ->assertOk();
    }
}
