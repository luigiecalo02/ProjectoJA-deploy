<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionComprobante;
use App\Modules\Events\Models\TipoEvento;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Organizations\Models\TipoOrganizacion;
use App\Modules\Shared\Models\StoredFile;
use App\Modules\Terrains\Models\EventoTerreno;
use App\Modules\Terrains\Models\Terreno;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TipoEventoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LotTurnPaymentDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
        $this->seed(TipoEventoSeeder::class);
    }

    public function test_waiting_club_sees_own_and_current_turn_payment_dates(): void
    {
        $clubA = $this->createClubOrg('Club Turno A', 'CLBTA');
        $clubB = $this->createClubOrg('Club Turno B', 'CLBTB');

        Sanctum::actingAs($this->admin());
        $tipoId = (int) TipoEvento::query()->where('slug', 'camporee')->value('id');
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee turnos pago',
            'starts_at' => now()->addDays(10)->toDateTimeString(),
            'ends_at' => now()->addDays(12)->toDateTimeString(),
            'organizacion_id' => $clubB->id,
            'organizacion_ids' => [$clubA->id, $clubB->id],
            'tipo_evento_id' => $tipoId,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        $eventModel = Event::query()->whereKey($root['id'])->firstOrFail();
        $eventModel->update(['estado' => Event::ESTADO_PUBLICADO]);
        $conquistadores = TipoOrganizacion::query()->where('nombre', 'like', '%Conquistador%')->firstOrFail();
        $eventModel->tiposOrganizacion()->sync([$conquistadores->id]);

        $terreno = Terreno::query()->create([
            'nombre' => 'Terreno turnos',
            'estado' => Terreno::ESTADO_ACTIVO,
        ]);
        EventoTerreno::query()->create([
            'evento_id' => $root['id'],
            'terreno_id' => $terreno->id,
            'estado' => 'activo',
            'seleccion_lote_en_orden' => true,
        ]);

        $fechaA = now()->subDays(3)->seconds(0);
        $fechaB = now()->subDay()->seconds(0);
        $inscripcionA = $this->approveInscription($root['id'], $clubA->id, now()->subDays(2));
        $inscripcionB = $this->approveInscription($root['id'], $clubB->id, now()->subDay());
        $this->attachComprobante($inscripcionA, $fechaA);
        $this->attachComprobante($inscripcionB, $fechaB);

        $director = $this->clubDirector($clubB, 'dir-turno-b@test.local');
        Sanctum::actingAs($director);

        $event = collect($this->getJson('/api/v1/events?campamentos=1&solo_raiz=1')->assertOk()->json('data'))
            ->firstWhere('id', $root['id']);

        $this->assertNotNull($event);
        $this->assertTrue($event['espera_turno_lote_activo'] ?? false);
        $this->assertSame(2, $event['puesto_seleccion_lote'] ?? null);
        $this->assertSame(1, $event['turno_seleccion_lote'] ?? null);
        $this->assertSame($fechaB->toIso8601String(), $event['fecha_pago_seleccion_lote'] ?? null);
        $this->assertSame($fechaA->toIso8601String(), $event['fecha_pago_turno_lote'] ?? null);
    }

    private function createClubOrg(string $nombre, string $codigo): Organizacion
    {
        $org = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => $nombre,
            'codigo' => $codigo,
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $org->id,
            'nombre' => $nombre,
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        return $org;
    }

    private function approveInscription(int $eventoId, int $orgId, $revisadoAt): EventoInscripcion
    {
        return EventoInscripcion::query()->create([
            'evento_id' => $eventoId,
            'tipo' => EventoInscripcion::TIPO_CLUB,
            'organizacion_id' => $orgId,
            'estado' => EventoInscripcion::ESTADO_APROBADA,
            'revisado_at' => $revisadoAt,
        ]);
    }

    private function attachComprobante(EventoInscripcion $inscripcion, $createdAt): void
    {
        $file = StoredFile::query()->create([
            'name' => 'comprobante-'.$inscripcion->id.'.jpg',
            'path' => 'comprobantes/'.$inscripcion->id.'.jpg',
            'size' => 1200,
            'mime_type' => 'image/jpeg',
        ]);
        $comprobante = EventoInscripcionComprobante::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'file_id' => $file->id,
            'valor' => 75000,
            'estado' => EventoInscripcionComprobante::ESTADO_APROBADO,
        ]);
        $comprobante->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'turnos-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    private function clubDirector(Organizacion $org, string $email): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Director',
            'apellido1' => 'Turno',
            'correo' => $email,
        ]);
        $membership = PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);
        $roleId = (int) Role::query()->where('name', 'director')->value('id');
        PersonaOrganizacionRol::query()->create([
            'persona_organizacion_id' => $membership->id,
            'rol_id' => $roleId,
        ]);

        $user = User::factory()->create([
            'email' => $email,
            'persona_id' => $persona->id,
        ]);
        $user->forceFill([
            'active_organizacion_id' => $org->id,
            'active_rol_id' => $roleId,
        ])->save();
        $user->clearPermissionCache();

        return $user->fresh();
    }
}
