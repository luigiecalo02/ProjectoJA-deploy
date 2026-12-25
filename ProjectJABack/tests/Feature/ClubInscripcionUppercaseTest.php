<?php

namespace Tests\Feature;

use App\Modules\Clubs\Models\Club;
use App\Modules\Organizations\Models\Ciudad;
use App\Modules\Organizations\Models\Departamento;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\Pais;
use App\Modules\Settings\Models\AppSetting;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClubInscripcionUppercaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_request_saves_organization_and_club_names_in_uppercase(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);

        $settings = AppSetting::platform();
        $form = is_array($settings->public_form) ? $settings->public_form : [];
        $form['enabled'] = true;
        $form['allow_request_asociacion'] = true;
        $form['allow_request_distrito'] = true;
        $form['allow_request_iglesia'] = true;
        $form['allow_request_club'] = true;
        $form['access_code'] = 'registro-club';
        $settings->public_form = $form;
        $settings->save();

        $pais = Pais::query()->create(['codigo' => 'CO', 'nombre' => 'Colombia']);
        $departamento = Departamento::query()->create([
            'pais_id' => $pais->id,
            'codigo' => 'COR',
            'nombre' => 'Córdoba',
        ]);
        $ciudad = Ciudad::query()->create([
            'departamento_id' => $departamento->id,
            'codigo' => 'MTR',
            'nombre' => 'Montería',
        ]);
        $union = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_UNION,
            'pais_id' => $pais->id,
            'nombre' => 'Unión Norte',
            'codigo' => 'UNI-TEST',
            'estado' => true,
        ]);

        $this->postJson('/api/v1/public/club-inscripcion?acceso=registro-club', [
            'solicitud_asociacion' => [
                'union_id' => $union->id,
                'nombre' => 'asociación caribe',
                'departamento_ids' => [$departamento->id],
            ],
            'solicitud_distrito' => [
                'nombre' => 'distrito montería',
                'departamento_ids' => [$departamento->id],
                'ciudad_ids' => [$ciudad->id],
            ],
            'solicitud_iglesia' => [
                'nombre' => 'iglesia central',
                'direccion' => 'calle 10 # 5-20',
                'departamento_id' => $departamento->id,
                'ciudad_id' => $ciudad->id,
            ],
            'club' => [
                'nombre' => 'club orión',
                'nombre_corto' => 'orión',
                'tipo' => 'conquistadores',
            ],
            'usuario' => [
                'cargo' => 'director',
                'email' => 'director-upper@test.local',
                'password' => 'Password1!',
                'password_confirmation' => 'Password1!',
                'persona' => [
                    'tipo_identificacion' => 'CC',
                    'identificacion' => '1099887766',
                    'nombre1' => 'Luis',
                    'apellido1' => 'Castro',
                ],
            ],
        ])->assertCreated();

        $this->assertSame(
            'ASOCIACIÓN CARIBE',
            Organizacion::query()->where('tipo_organizacion_id', Organizacion::TIPO_ASOCIACION)->value('nombre'),
        );
        $this->assertSame(
            'DISTRITO MONTERÍA',
            Organizacion::query()->where('tipo_organizacion_id', Organizacion::TIPO_DISTRITO)->value('nombre'),
        );
        $iglesia = Organizacion::query()->where('tipo_organizacion_id', Organizacion::TIPO_IGLESIA)->first();
        $this->assertNotNull($iglesia);
        $this->assertSame('IGLESIA CENTRAL', $iglesia->nombre);
        $this->assertSame('CALLE 10 # 5-20', $iglesia->direccion);

        $club = Club::query()->where('nombre', 'CLUB ORIÓN')->first();
        $this->assertNotNull($club);
        $this->assertSame('ORIÓN', $club->nombre_corto);
        $this->assertSame(
            'CLUB ORIÓN',
            Organizacion::query()->where('id', $club->organizacion_id)->value('nombre'),
        );
    }
}
