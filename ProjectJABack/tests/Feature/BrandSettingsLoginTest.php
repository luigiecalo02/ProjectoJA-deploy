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

class BrandSettingsLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_hero_copy_saved_with_organization_context_is_used_on_public_login(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);

        $org = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Dunamis',
            'codigo' => 'DUN-'.uniqid(),
            'estado' => true,
        ]);

        $admin = User::factory()->create(['email' => 'brand-admin@test.local']);
        $admin->forceFill([
            'is_admin' => true,
            'is_super' => true,
            'active_organizacion_id' => $org->id,
        ])->save();

        $copy = AppSetting::defaultHeroCopy();
        $copy['desktop']['line2'] = 'Mision JA';
        $copy['mobile']['line2'] = 'Mision JA';
        $copy['desktop']['copyX'] = 42;
        $copy['desktop']['copyY'] = 28;
        $copy['desktop']['copySize'] = 1.25;
        $copy['desktop']['featuresX'] = 8;
        $copy['desktop']['featuresY'] = 70;
        $copy['desktop']['featuresSize'] = 1.15;
        $copy['desktop']['features'][0]['x'] = 8;
        $copy['desktop']['features'][0]['y'] = 70;
        $copy['desktop']['features'][0]['size'] = 1.15;
        $copy['desktop']['features'][1]['x'] = 36;
        $copy['desktop']['features'][1]['y'] = 68;
        $copy['desktop']['features'][1]['size'] = 1.2;
        $copy['desktop']['features'][2]['x'] = 62;
        $copy['desktop']['features'][2]['y'] = 72;
        $copy['desktop']['features'][2]['size'] = 0.9;

        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/settings/brand/hero-copy', $copy)
            ->assertOk()
            ->assertJsonPath('data.login_hero_copy.desktop.line2', 'Mision JA')
            ->assertJsonPath('data.login_hero_copy.desktop.copyX', 42)
            ->assertJsonPath('data.login_hero_copy.desktop.copyY', 28)
            ->assertJsonPath('data.login_hero_copy.desktop.copySize', 1.25)
            ->assertJsonPath('data.login_hero_copy.desktop.featuresX', 8)
            ->assertJsonPath('data.login_hero_copy.desktop.featuresY', 70)
            ->assertJsonPath('data.login_hero_copy.desktop.featuresSize', 1.15)
            ->assertJsonPath('data.login_hero_copy.desktop.features.0.x', 8)
            ->assertJsonPath('data.login_hero_copy.desktop.features.1.x', 36)
            ->assertJsonPath('data.login_hero_copy.desktop.features.1.size', 1.2)
            ->assertJsonPath('data.login_hero_copy.desktop.features.2.y', 72)
            ->assertJsonPath('data.login_hero_copy.desktop.features.2.size', 0.9);

        $this->assertSame(
            'Mision JA',
            AppSetting::platform()->fresh()->loader_presets[AppSetting::HERO_COPY_KEY]['desktop']['line2'] ?? null,
        );

        auth()->forgetGuards();

        $this->getJson('/api/v1/settings/brand')
            ->assertOk()
            ->assertJsonPath('data.login_hero_copy.desktop.line2', 'Mision JA');
    }

    public function test_recovers_brand_saved_on_tenant_settings(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);

        $org = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Legacy',
            'codigo' => 'LEG-'.uniqid(),
            'estado' => true,
        ]);

        $copy = AppSetting::defaultHeroCopy();
        $copy['desktop']['line1'] = 'Portada guardada';

        $tenant = AppSetting::forOrganizacion($org->id);
        $tenant->login_hero_path = 'brand/login_hero/portada.jpg';
        $tenant->loader_presets = [
            AppSetting::HERO_COPY_KEY => $copy,
        ];
        $tenant->save();

        $platform = AppSetting::platform();
        $platform->login_hero_path = null;
        $platform->loader_presets = null;
        $platform->save();

        $this->getJson('/api/v1/settings/brand')
            ->assertOk()
            ->assertJsonPath('data.login_hero_url', '/api/v1/settings/brand/file/brand/login_hero/portada.jpg')
            ->assertJsonPath('data.login_hero_copy.desktop.line1', 'Portada guardada');

        $this->assertSame(
            'brand/login_hero/portada.jpg',
            AppSetting::platform()->fresh()->login_hero_path,
        );
    }
}
