<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventParticipationEstadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
    }

    public function test_director_sees_preparation_nodes_and_cannot_open_or_see_disabled(): void
    {
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Estados',
            'codigo' => 'CLBEST',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Estados',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee estados',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        $active = $this->createChild($root['id'], $clubOrg->id, 'Actividad activa', Event::ESTADO_PUBLICADO);
        $prep = $this->createChild($root['id'], $clubOrg->id, 'Actividad en preparación', Event::ESTADO_BORRADOR, true);
        $prepChild = $this->createChild($prep['id'], $clubOrg->id, 'Hija oculta por preparación', Event::ESTADO_PUBLICADO);
        $hidden = $this->createChild($root['id'], $clubOrg->id, 'Actividad oculta', Event::ESTADO_DESHABILITADO);

        $director = $this->clubDirector($clubOrg, 'dir-estados@test.local');
        Sanctum::actingAs($director);

        $payload = $this->getJson('/api/v1/events/'.$root['id'].'/participation')
            ->assertOk()
            ->json('data.evento.hijos');

        $names = collect($payload)->pluck('name')->all();
        $this->assertContains('Actividad activa', $names);
        $this->assertContains('Actividad en preparación', $names);
        $this->assertNotContains('Actividad oculta', $names);
        $this->assertNotContains('Hija oculta por preparación', $names);

        $prepNode = collect($payload)->firstWhere('id', $prep['id']);
        $this->assertSame(Event::ESTADO_BORRADOR, $prepNode['estado'] ?? null);
        $this->assertSame([], $prepNode['hijos'] ?? null);

        $this->postJson('/api/v1/events/'.$prep['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/prep',
        ])->assertStatus(422);

        $this->postJson('/api/v1/events/'.$prepChild['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/prep-child',
        ])->assertStatus(422);

        $this->postJson('/api/v1/events/'.$hidden['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/hidden',
        ])->assertForbidden();

        $this->postJson('/api/v1/events/'.$active['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/ok',
        ])->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function createChild(int $parentId, int $orgId, string $name, string $estado, bool $tieneSubeventos = false): array
    {
        return $this->postJson('/api/v1/events', [
            'name' => $name,
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'evento_padre_id' => $parentId,
            'organizacion_id' => $orgId,
            'estado' => $estado,
            'is_active' => $estado === Event::ESTADO_PUBLICADO,
            'tiene_subeventos' => $tieneSubeventos,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'es_calificable' => true,
            'puntaje_maximo' => 100,
        ])->assertCreated()->json('data');
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'estados-admin@test.local']);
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
            'apellido1' => 'Estados',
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
