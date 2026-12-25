<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Settings\Models\AppSetting;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicFormAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_requires_configured_link(): void
    {
        $this->getJson('/api/v1/public/club-inscripcion/opciones')->assertNotFound();

        $settings = AppSetting::platform();
        $form = is_array($settings->public_form) ? $settings->public_form : [];
        $form['enabled'] = true;
        $form['access_code'] = 'registro-club';
        $settings->public_form = $form;
        $settings->save();

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=registro-club')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonMissingPath('data.access_code');

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=otro-codigo')
            ->assertNotFound();
    }

    public function test_link_saved_with_organization_context_works_for_guests(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);

        $org = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Dunamis',
            'codigo' => 'DUN-'.uniqid(),
            'estado' => true,
        ]);

        $admin = User::factory()->create(['email' => 'public-form-admin@test.local']);
        $admin->forceFill([
            'is_admin' => true,
            'is_super' => true,
            'active_organizacion_id' => $org->id,
        ])->save();

        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/settings/public-form', [
            'enabled' => true,
            'allow_request_asociacion' => true,
            'allow_request_distrito' => true,
            'allow_request_iglesia' => true,
            'allow_request_club' => true,
            'access_code' => 'registro-clubes',
        ])->assertOk();

        $this->assertSame(
            'registro-clubes',
            AppSetting::platform()->fresh()->public_form['access_code'] ?? null,
        );

        $this->putJson('/api/v1/settings/public-form', [
            'enabled' => true,
            'allow_request_asociacion' => true,
            'allow_request_distrito' => true,
            'allow_request_iglesia' => true,
            'allow_request_club' => true,
            'allow_role_director' => false,
            'allow_role_secretario' => true,
            'allow_role_tesorero' => false,
            'allow_tipo_conquistadores' => true,
            'allow_tipo_aventureros' => false,
            'allow_tipo_guias' => true,
            'access_code' => 'registro-clubes',
        ])->assertOk();

        auth()->forgetGuards();

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=registro-clubes')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.allow_role_director', false)
            ->assertJsonPath('data.allow_role_secretario', true)
            ->assertJsonPath('data.allow_role_tesorero', false)
            ->assertJsonPath('data.allow_tipo_conquistadores', true)
            ->assertJsonPath('data.allow_tipo_aventureros', false)
            ->assertJsonPath('data.allow_tipo_guias', true);
    }

    public function test_recovers_access_code_saved_on_tenant_settings(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);

        $org = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Legacy',
            'codigo' => 'LEG-'.uniqid(),
            'estado' => true,
        ]);

        $tenant = AppSetting::forOrganizacion($org->id);
        $tenant->public_form = [
            'enabled' => true,
            'allow_request_asociacion' => true,
            'allow_request_distrito' => true,
            'allow_request_iglesia' => true,
            'allow_request_club' => true,
            'access_code' => 'codigo-antiguo',
        ];
        $tenant->save();

        $platform = AppSetting::platform();
        $platform->public_form = [
            'enabled' => true,
            'access_code' => '',
        ];
        $platform->save();

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=codigo-antiguo')
            ->assertOk()
            ->assertJsonPath('data.enabled', true);

        $this->assertSame(
            'codigo-antiguo',
            AppSetting::platform()->fresh()->public_form['access_code'] ?? null,
        );
    }
}
