<?php

namespace Tests\Feature;

use App\Models\TradeSeries;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebUiRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_guest_is_redirected_to_login_and_login_page_renders(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('International Trade Info System');
    }

    public function test_operator_rbac_and_pages_render(): void
    {
        $operator = User::where('email', 'operator@trade.gov.id')->firstOrFail();
        $series = TradeSeries::firstOrFail();

        $this->actingAs($operator)->get('/dashboard')->assertOk()->assertSee('Dashboard Perdagangan Internasional');
        $this->actingAs($operator)->get('/trades')->assertOk();
        $this->actingAs($operator)->get('/trades/create')->assertOk();
        $this->actingAs($operator)->get('/trades/upload')->assertOk();
        $this->actingAs($operator)->get('/trades/' . $series->id)->assertOk();
        $this->actingAs($operator)->get('/ai-assistant')->assertOk();

        // Operator cannot access Verifikator queue
        $this->actingAs($operator)->get('/verifications')->assertStatus(403);
    }

    public function test_verifikator_rbac_and_pages_render(): void
    {
        $verifikator = User::where('email', 'verifikator@trade.gov.id')->firstOrFail();

        $this->actingAs($verifikator)->get('/dashboard')->assertOk();
        $this->actingAs($verifikator)->get('/trades')->assertOk();
        $this->actingAs($verifikator)->get('/verifications')->assertOk()->assertSee('Antrean Verifikasi');
        $this->actingAs($verifikator)->get('/ai-assistant')->assertOk();

        // Verifikator cannot access Operator input/upload forms
        $this->actingAs($verifikator)->get('/trades/create')->assertStatus(403);
        $this->actingAs($verifikator)->get('/trades/upload')->assertStatus(403);
    }

    public function test_viewer_rbac_and_pages_render(): void
    {
        $viewer = User::where('email', 'viewer@trade.gov.id')->firstOrFail();

        $this->actingAs($viewer)->get('/dashboard')->assertOk();
        $this->actingAs($viewer)->get('/trades')->assertOk()->assertSee('hak akses Viewer');
        $this->actingAs($viewer)->get('/ai-assistant')->assertOk();

        // Viewer cannot access Operator or Verifikator routes
        $this->actingAs($viewer)->get('/trades/create')->assertStatus(403);
        $this->actingAs($viewer)->get('/trades/upload')->assertStatus(403);
        $this->actingAs($viewer)->get('/verifications')->assertStatus(403);
    }
}
