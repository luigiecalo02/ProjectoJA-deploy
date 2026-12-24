<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Settings\Models\CuentaBancaria;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CuentasBancariasApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'cuentas-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    public function test_admin_can_create_and_assign_bank_account_to_event(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->admin());

        $created = $this->postJson('/api/v1/settings/cuentas-bancarias', [
            'nombre' => 'Cuenta camporee',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => 'ahorros',
            'numero_cuenta' => '123456789',
            'titular' => 'Asociación JA',
            'identificacion_titular' => '900123456',
        ]);

        $created->assertCreated()
            ->assertJsonPath('data.nombre', 'Cuenta camporee')
            ->assertJsonPath('data.tipo_cuenta', 'ahorros')
            ->assertJsonPath('data.numero_cuenta', '123456789')
            ->assertJsonPath('data.logo_forma', 'cuadrado');

        $cuentaId = (int) $created->json('data.id');
        $qr = UploadedFile::fake()->image('qr.jpg', 400, 400);
        $this->post("/api/v1/settings/cuentas-bancarias/{$cuentaId}/qr", [
            'qr' => $qr,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.id', $cuentaId);

        $this->assertNotNull($created->json('data.id'));
        $this->assertNotNull(CuentaBancaria::query()->find($cuentaId)?->qr_file_id);

        $logo = UploadedFile::fake()->image('logo.png', 200, 200);
        $this->post("/api/v1/settings/cuentas-bancarias/{$cuentaId}/logo", [
            'logo' => $logo,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.id', $cuentaId);
        $this->assertNotNull(CuentaBancaria::query()->find($cuentaId)?->logo_file_id);

        $this->putJson("/api/v1/settings/cuentas-bancarias/{$cuentaId}", [
            'nombre' => 'Cuenta camporee',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => 'ahorros',
            'numero_cuenta' => '123456789',
            'titular' => 'Asociación JA',
            'identificacion_titular' => '900123456',
            'logo_forma' => 'rectangular',
        ])->assertOk()->assertJsonPath('data.logo_forma', 'rectangular');

        $union = Organizacion::query()->create([
            'organizacion_padre_id' => null,
            'tipo_organizacion_id' => Organizacion::TIPO_UNION,
            'nombre' => 'Unión Cuentas',
            'codigo' => 'UNCTAS',
            'estado' => true,
        ]);

        $event = $this->postJson('/api/v1/events', [
            'name' => 'Evento con pago',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'requiere_pago' => true,
            'cuenta_bancaria_id' => $cuentaId,
        ]);

        $event->assertCreated()
            ->assertJsonPath('data.cuenta_bancaria_id', $cuentaId)
            ->assertJsonPath('data.cuenta_bancaria.numero_cuenta', '123456789');

        $this->assertDatabaseHas('events', [
            'id' => $event->json('data.id'),
            'cuenta_bancaria_id' => $cuentaId,
        ]);
        $this->assertDatabaseHas('evento_cuenta_bancaria', [
            'evento_id' => $event->json('data.id'),
            'cuenta_bancaria_id' => $cuentaId,
        ]);
        $this->assertInstanceOf(Event::class, Event::query()->find($event->json('data.id')));
    }

    public function test_event_can_have_several_bank_accounts(): void
    {
        Sanctum::actingAs($this->admin());

        $primera = $this->postJson('/api/v1/settings/cuentas-bancarias', [
            'nombre' => 'Cuenta iglesia',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => 'ahorros',
            'numero_cuenta' => '111',
        ])->assertCreated()->json('data.id');
        $segunda = $this->postJson('/api/v1/settings/cuentas-bancarias', [
            'nombre' => 'Cuenta asociación',
            'banco' => 'Davivienda',
            'tipo_cuenta' => 'corriente',
            'numero_cuenta' => '222',
        ])->assertCreated()->json('data.id');

        $union = Organizacion::query()->create([
            'organizacion_padre_id' => null,
            'tipo_organizacion_id' => Organizacion::TIPO_UNION,
            'nombre' => 'Unión Varias Cuentas',
            'codigo' => 'UNVCT',
            'estado' => true,
        ]);

        $created = $this->postJson('/api/v1/events', [
            'name' => 'Evento con varias cuentas',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'requiere_pago' => true,
            'cuenta_bancaria_ids' => [$primera, $segunda],
        ])->assertCreated();

        $created
            ->assertJsonPath('data.cuenta_bancaria_id', $primera)
            ->assertJsonPath('data.cuenta_bancaria_ids.0', $primera)
            ->assertJsonPath('data.cuenta_bancaria_ids.1', $segunda)
            ->assertJsonPath('data.cuentas_bancarias.0.numero_cuenta', '111')
            ->assertJsonPath('data.cuentas_bancarias.1.numero_cuenta', '222');

        $eventId = (int) $created->json('data.id');
        $this->putJson("/api/v1/events/{$eventId}", [
            'cuenta_bancaria_ids' => [$segunda, $primera],
        ])->assertOk()
            ->assertJsonPath('data.cuenta_bancaria_id', $segunda)
            ->assertJsonPath('data.cuentas_bancarias.0.numero_cuenta', '222');

        $this->assertDatabaseHas('evento_cuenta_bancaria', [
            'evento_id' => $eventId,
            'cuenta_bancaria_id' => $primera,
        ]);
        $this->assertDatabaseHas('evento_cuenta_bancaria', [
            'evento_id' => $eventId,
            'cuenta_bancaria_id' => $segunda,
        ]);
    }

    public function test_subevent_with_value_can_select_bank_accounts(): void
    {
        Sanctum::actingAs($this->admin());

        $cuentaId = (int) $this->postJson('/api/v1/settings/cuentas-bancarias', [
            'nombre' => 'Cuenta subevento',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => 'ahorros',
            'numero_cuenta' => '333',
        ])->assertCreated()->json('data.id');

        $union = Organizacion::query()->create([
            'organizacion_padre_id' => null,
            'tipo_organizacion_id' => Organizacion::TIPO_UNION,
            'nombre' => 'Unión Subevento Cuentas',
            'codigo' => 'UNSUBC',
            'estado' => true,
        ]);

        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee cuentas',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
        ])->assertCreated()->json('data');

        $child = $this->postJson('/api/v1/events', [
            'name' => 'Actividad con valor',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $union->id,
            'requiere_pago' => true,
            'precio' => 25000,
            'cuenta_bancaria_ids' => [$cuentaId],
        ])->assertCreated();

        $child
            ->assertJsonPath('data.requiere_pago', true)
            ->assertJsonPath('data.cuenta_bancaria_id', $cuentaId)
            ->assertJsonPath('data.cuenta_bancaria_ids.0', $cuentaId);

        $this->assertDatabaseHas('evento_cuenta_bancaria', [
            'evento_id' => $child->json('data.id'),
            'cuenta_bancaria_id' => $cuentaId,
        ]);
    }
}
