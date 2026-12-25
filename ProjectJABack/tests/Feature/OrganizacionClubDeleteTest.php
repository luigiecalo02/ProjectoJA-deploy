<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use Database\Seeders\OrganizacionCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizacionClubDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(OrganizacionCatalogSeeder::class);
        Sanctum::actingAs($this->admin());
    }

    public function test_preview_warns_that_empty_related_club_will_also_be_deleted(): void
    {
        [$org, $club] = $this->createClubOrg('Club Vacio');

        $this->getJson('/api/v1/organizaciones/'.$org->id.'/eliminar-preview')
            ->assertOk()
            ->assertJsonPath('data.puede_eliminar', true)
            ->assertJsonPath('data.eliminara_club', true)
            ->assertJsonPath('data.club.id', $club->id)
            ->assertJsonPath('data.integrantes', [])
            ->assertJsonPath('data.personas', [])
            ->assertJsonPath('data.usuarios', []);
    }

    public function test_deleting_club_organization_without_assignments_also_deletes_club(): void
    {
        [$org, $club] = $this->createClubOrg('Club Libre');

        $this->deleteJson('/api/v1/organizaciones/'.$org->id)
            ->assertOk();

        $this->assertDatabaseMissing('organizacion', ['id' => $org->id]);
        $this->assertSoftDeleted('clubes', ['id' => $club->id]);
        $this->assertNull($club->fresh()->organizacion_id);
    }

    public function test_cannot_delete_club_organization_with_integrante(): void
    {
        [$org, $club] = $this->createClubOrg('Club Con Integrante');
        $persona = $this->createPersona('Ana', 'Integrante');
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);

        $this->getJson('/api/v1/organizaciones/'.$org->id.'/eliminar-preview')
            ->assertOk()
            ->assertJsonPath('data.puede_eliminar', false)
            ->assertJsonPath('data.eliminara_club', false)
            ->assertJsonPath('data.integrantes.0.nombre', 'Ana Integrante')
            ->assertJsonPath(
                'data.mensaje',
                'No se puede eliminar porque existen integrantes, usuarios o personas asignadas.',
            );

        $this->deleteJson('/api/v1/organizaciones/'.$org->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['organizacion']);

        $this->assertDatabaseHas('organizacion', ['id' => $org->id]);
        $this->assertDatabaseHas('clubes', ['id' => $club->id, 'deleted_at' => null]);
    }

    public function test_cannot_delete_club_organization_with_assigned_user(): void
    {
        [$org, $club] = $this->createClubOrg('Club Con Usuario');
        $user = User::factory()->create([
            'name' => 'Usuario Club',
            'active_organizacion_id' => $org->id,
        ]);
        $club->users()->attach($user->id);

        $this->getJson('/api/v1/organizaciones/'.$org->id.'/eliminar-preview')
            ->assertOk()
            ->assertJsonPath('data.puede_eliminar', false)
            ->assertJsonPath('data.usuarios.0.nombre', 'Usuario Club');

        $this->deleteJson('/api/v1/organizaciones/'.$org->id)
            ->assertStatus(422);

        $this->assertDatabaseHas('organizacion', ['id' => $org->id]);
        $this->assertDatabaseHas('clubes', ['id' => $club->id, 'deleted_at' => null]);
    }

    public function test_cannot_delete_club_organization_with_inactive_persona(): void
    {
        [$org] = $this->createClubOrg('Club Con Persona');
        $persona = $this->createPersona('Luis', 'Asignado');
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->toDateString(),
            'estado' => false,
        ]);

        $this->getJson('/api/v1/organizaciones/'.$org->id.'/eliminar-preview')
            ->assertOk()
            ->assertJsonPath('data.puede_eliminar', false)
            ->assertJsonPath('data.integrantes', [])
            ->assertJsonPath('data.personas.0.nombre', 'Luis Asignado');

        $this->deleteJson('/api/v1/organizaciones/'.$org->id)
            ->assertStatus(422);
    }

    public function test_bulk_preview_lists_blocked_organizations_and_allows_empty_ones(): void
    {
        $empty = $this->createOrg('Iglesia Vacia', Organizacion::TIPO_IGLESIA);
        [$busy] = $this->createClubOrg('Club Con Datos');
        $persona = $this->createPersona('Marta', 'Dato');
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $busy->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);

        $this->postJson('/api/v1/organizaciones/eliminar-preview', [
            'ids' => [$empty->id, $busy->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.eliminables.0.id', $empty->id)
            ->assertJsonPath('data.bloqueadas.0.id', $busy->id)
            ->assertJsonPath('data.bloqueadas.0.integrantes.0.nombre', 'Marta Dato');
    }

    public function test_bulk_delete_removes_empty_organizations_and_keeps_blocked_ones(): void
    {
        $empty = $this->createOrg('Distrito Vacio', Organizacion::TIPO_DISTRITO);
        [$busy] = $this->createClubOrg('Club Conservado');
        $persona = $this->createPersona('Pablo', 'Activo');
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $busy->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);

        $this->postJson('/api/v1/organizaciones/eliminar-masivo', [
            'ids' => [$empty->id, $busy->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.eliminadas.0.id', $empty->id)
            ->assertJsonPath('data.bloqueadas.0.id', $busy->id);

        $this->assertDatabaseMissing('organizacion', ['id' => $empty->id]);
        $this->assertDatabaseHas('organizacion', ['id' => $busy->id]);
    }

    public function test_deleting_non_club_organization_keeps_generic_flow(): void
    {
        $org = $this->createOrg('Union Libre', Organizacion::TIPO_UNION);

        $this->getJson('/api/v1/organizaciones/'.$org->id.'/eliminar-preview')
            ->assertOk()
            ->assertJsonPath('data.puede_eliminar', true)
            ->assertJsonPath('data.eliminara_club', false)
            ->assertJsonPath('data.club', null);

        $this->deleteJson('/api/v1/organizaciones/'.$org->id)
            ->assertOk();

        $this->assertDatabaseMissing('organizacion', ['id' => $org->id]);
    }

    /**
     * @return array{0: Organizacion, 1: Club}
     */
    private function createClubOrg(string $nombre): array
    {
        $org = $this->createOrg($nombre, Organizacion::TIPO_CLUB);
        $club = Club::query()->create([
            'organizacion_id' => $org->id,
            'nombre' => $nombre,
            'is_active' => true,
        ]);

        return [$org, $club];
    }

    private function createOrg(string $nombre, int $tipoId): Organizacion
    {
        return Organizacion::query()->create([
            'tipo_organizacion_id' => $tipoId,
            'nombre' => $nombre,
            'codigo' => strtoupper(substr(md5($nombre.microtime()), 0, 8)),
            'estado' => true,
        ]);
    }

    private function createPersona(string $nombre, string $apellido): Persona
    {
        return Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => $nombre,
            'apellido1' => $apellido,
        ]);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'org-delete-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }
}
