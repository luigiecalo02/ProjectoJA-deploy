<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Organizations\Models\Ciudad;
use App\Modules\Organizations\Models\Departamento;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\Pais;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Users\Models\Permission;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\UbicacionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClubsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
        $this->seed(UbicacionSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'clubs-admin@test.local']);
        $user->forceFill(['is_admin' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    private function createIglesia(): Organizacion
    {
        $paisId = Pais::query()->value('id');
        $departamentoId = Departamento::query()
            ->where('pais_id', $paisId)
            ->value('id');
        $ciudadId = Ciudad::query()
            ->where('departamento_id', $departamentoId)
            ->value('id');

        $union = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_UNION,
            'nombre' => 'Unión Test',
            'codigo' => 'UNI-T-'.uniqid(),
            'pais_id' => $paisId,
            'estado' => true,
        ]);
        $aso = Organizacion::query()->create([
            'organizacion_padre_id' => $union->id,
            'tipo_organizacion_id' => Organizacion::TIPO_ASOCIACION,
            'nombre' => 'Asociación Test',
            'codigo' => 'ASO-T-'.uniqid(),
            'pais_id' => $paisId,
            'estado' => true,
        ]);
        $dis = Organizacion::query()->create([
            'organizacion_padre_id' => $aso->id,
            'tipo_organizacion_id' => Organizacion::TIPO_DISTRITO,
            'nombre' => 'Distrito Test',
            'codigo' => 'DIS-T-'.uniqid(),
            'pais_id' => $paisId,
            'departamento_id' => $departamentoId,
            'ciudad_id' => $ciudadId,
            'estado' => true,
        ]);

        return Organizacion::query()->create([
            'organizacion_padre_id' => $dis->id,
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Test',
            'codigo' => 'IGL-T-'.uniqid(),
            'pais_id' => $paisId,
            'departamento_id' => $departamentoId,
            'ciudad_id' => $ciudadId,
            'direccion' => 'Calle 1',
            'estado' => true,
        ]);
    }

    public function test_admin_can_create_club_with_persona(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesia = $this->createIglesia();

        $response = $this->postJson('/api/v1/clubs', [
            'organizacion_id' => $iglesia->id,
            'nombre' => 'Club Esperanza',
            'distrito' => 'Centro',
            'ciudad' => 'Bogotá',
            'tipos' => ['conquistadores'],
        ])->assertCreated()
            ->assertJsonPath('data.nombre', 'Club Esperanza')
            ->assertJsonPath('data.tipos.0', 'conquistadores');

        $clubId = $response->json('data.id');
        $clubOrgId = $response->json('data.organizacion_id');
        $this->assertNotNull($clubOrgId);
        $this->assertDatabaseHas('organizacion', [
            'id' => $clubOrgId,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'organizacion_padre_id' => $iglesia->id,
        ]);

        $persona = $this->postJson('/api/v1/personas', [
            'tipo_identificacion' => 'CC',
            'identificacion' => '100200300',
            'nombre1' => 'Ana',
            'apellido1' => 'López',
            'correo' => 'ana@example.com',
            'sexo' => 'F',
            'organizacion_ids' => [$clubOrgId],
            'club_ids' => [$clubId],
        ])->assertCreated()->json('data');

        $this->getJson("/api/v1/clubs/{$clubId}")
            ->assertOk()
            ->assertJsonPath('data.personas.0.id', $persona['id']);
    }

    public function test_can_create_director_and_assign_role(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesia = $this->createIglesia();

        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Norte Org',
            'codigo' => 'CLB-N',
            'estado' => true,
        ]);

        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Norte',
            'distrito' => 'Norte',
            'ciudad' => 'Medellín',
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => [
                'director' => [
                    'mode' => 'create',
                    'user' => [
                        'name' => 'Dir Conquistadores',
                        'email' => 'dir.conq@test.local',
                        'password' => 'Password1!',
                    ],
                    'persona' => [
                        'tipo_identificacion' => 'CC',
                        'identificacion' => '900100200',
                        'nombre1' => 'Dir',
                        'apellido1' => 'Conquistadores',
                    ],
                ],
            ],
        ])->assertOk();

        $director = User::query()->where('email', 'dir.conq@test.local')->first();
        $this->assertNotNull($director);
        $this->assertNotNull($director->persona_id);
        $this->assertTrue($director->hasRole('director'));
        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $director->persona_id,
            'organizacion_id' => $clubOrg->id,
            'estado' => true,
        ]);
        $directorRoleId = Role::query()->where('name', 'director')->value('id');
        $poId = PersonaOrganizacion::query()
            ->where('persona_id', $director->persona_id)
            ->where('organizacion_id', $clubOrg->id)
            ->value('id');
        $this->assertDatabaseHas('persona_organizacion_rol', [
            'persona_organizacion_id' => $poId,
            'rol_id' => $directorRoleId,
        ]);
    }

    public function test_select_director_assigns_role(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Sur Org',
            'codigo' => 'CLB-S',
            'estado' => true,
        ]);
        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Sur',
            'is_active' => true,
            'tipos' => ['aventureros'],
        ]);

        $plain = User::factory()->create(['email' => 'plain@test.local']);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => [
                'director' => [
                    'mode' => 'select',
                    'user_id' => $plain->id,
                ],
            ],
        ])->assertOk();

        $plain->refresh();
        $this->assertNotNull($plain->persona_id);
        $this->assertTrue($plain->hasRole('director'));
        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $plain->persona_id,
            'organizacion_id' => $clubOrg->id,
            'estado' => true,
        ]);
    }

    public function test_create_director_rejects_existing_email(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Este Org',
            'codigo' => 'CLB-E',
            'estado' => true,
        ]);
        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Este',
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        $existing = User::factory()->create([
            'name' => 'Usuario Original',
            'email' => 'ya.existe@test.local',
        ]);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => [
                'director' => [
                    'mode' => 'create',
                    'user' => [
                        'name' => 'Otro Nombre',
                        'email' => 'ya.existe@test.local',
                        'password' => 'Password1!',
                    ],
                    'persona' => [
                        'tipo_identificacion' => 'CC',
                        'identificacion' => '800700600',
                        'nombre1' => 'Otro',
                        'apellido1' => 'Nombre',
                    ],
                ],
            ],
        ])->assertStatus(422);

        $existing->refresh();
        $this->assertSame('Usuario Original', $existing->name);
        $this->assertFalse($existing->hasRole('director'));
    }

    public function test_club_can_belong_to_only_one_account(): void
    {
        Sanctum::actingAs($this->admin());
        $clubRoleId = Role::query()->where('name', 'pastor')->value('id');

        $club = Club::query()->create([
            'nombre' => 'Club Único',
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        $owner = User::factory()->create(['email' => 'owner-club@test.local']);
        $owner->clubs()->sync([$club->id]);

        $other = User::factory()->create(['email' => 'other-club@test.local']);

        $this->patchJson("/api/v1/users/{$other->id}", [
            'name' => $other->name,
            'email' => $other->email,
            'role_ids' => [$clubRoleId],
            'club_ids' => [$club->id],
            'persona' => [
                'tipo_identificacion' => 'CC',
                'identificacion' => '555444333',
                'nombre1' => 'Other',
                'apellido1' => 'User',
            ],
        ])->assertStatus(422);

        $available = $this->getJson('/api/v1/clubs/available-for-account?user_id='.$other->id)
            ->assertOk()
            ->json('data');

        $this->assertFalse(collect($available)->contains('id', $club->id));

        $availableOwner = $this->getJson('/api/v1/clubs/available-for-account?user_id='.$owner->id)
            ->assertOk()
            ->json('data');

        $this->assertTrue(collect($availableOwner)->contains('id', $club->id));
    }

    public function test_can_filter_clubs_by_organizacion_and_tipo(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesiaA = $this->createIglesia();
        $iglesiaB = $this->createIglesia();

        $this->postJson('/api/v1/clubs', [
            'organizacion_id' => $iglesiaA->id,
            'nombre' => 'Club Aventureros A',
            'tipos' => ['aventureros'],
        ])->assertCreated();

        $this->postJson('/api/v1/clubs', [
            'organizacion_id' => $iglesiaB->id,
            'nombre' => 'Club Conquistadores B',
            'tipos' => ['conquistadores'],
        ])->assertCreated();

        $byIglesia = collect($this->getJson('/api/v1/clubs?organizacion_id='.$iglesiaA->id)
            ->assertOk()
            ->json('data'))->pluck('nombre');
        $this->assertTrue($byIglesia->contains('Club Aventureros A'));
        $this->assertFalse($byIglesia->contains('Club Conquistadores B'));

        $byTipo = collect($this->getJson('/api/v1/clubs?tipo_club=conquistadores')
            ->assertOk()
            ->json('data'))->pluck('nombre');
        $this->assertTrue($byTipo->contains('Club Conquistadores B'));
        $this->assertFalse($byTipo->contains('Club Aventureros A'));
    }

    public function test_club_context_can_update_own_club_with_parent_iglesia(): void
    {
        $admin = $this->admin();
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Barzilai Org',
            'codigo' => 'CLB-BZ',
            'estado' => true,
        ]);
        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Barzilai',
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        $admin->forceFill(['active_organizacion_id' => $clubOrg->id])->save();
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/clubs/{$club->id}", [
            'organizacion_id' => $iglesia->id,
            'nombre' => 'Club Barzilai Junior',
            'tipos' => ['conquistadores'],
        ])
            ->assertOk()
            ->assertJsonPath('data.nombre', 'Club Barzilai Junior');
    }

    public function test_current_creates_club_row_for_club_organization(): void
    {
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club de Guías Mayores R.I.C',
            'codigo' => 'R.I.C',
            'estado' => true,
        ]);

        $admin = $this->admin();
        $admin->forceFill(['active_organizacion_id' => $clubOrg->id])->save();
        Sanctum::actingAs($admin);

        $this->assertDatabaseMissing('clubes', ['organizacion_id' => $clubOrg->id]);

        $this->getJson('/api/v1/clubs/current')
            ->assertOk()
            ->assertJsonPath('data.organizacion_id', $clubOrg->id)
            ->assertJsonPath('data.nombre', 'Club de Guías Mayores R.I.C')
            ->assertJsonPath('data.tipos.0', 'guias_mayores');

        $this->assertDatabaseHas('clubes', [
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club de Guías Mayores R.I.C',
        ]);
    }

    public function test_only_super_admin_can_remove_the_director_from_the_club(): void
    {
        Sanctum::actingAs($this->admin());
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Directiva Org',
            'codigo' => 'CLB-DIR',
            'estado' => true,
        ]);
        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Directiva',
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => [
                'director' => [
                    'mode' => 'create',
                    'user' => [
                        'name' => 'Director Club',
                        'email' => 'director.club@test.local',
                        'password' => 'Password1!',
                    ],
                    'persona' => [
                        'tipo_identificacion' => 'CC',
                        'identificacion' => '900100201',
                        'nombre1' => 'Director',
                        'apellido1' => 'Club',
                    ],
                ],
            ],
        ])->assertOk();

        $director = User::query()->where('email', 'director.club@test.local')->firstOrFail();
        $member = Persona::query()->create([
            'tipo_identificacion' => 'TI',
            'identificacion' => '1099001',
            'nombre1' => 'Ana',
            'apellido1' => 'Integrante',
        ]);
        PersonaOrganizacion::query()->create([
            'persona_id' => $member->id,
            'organizacion_id' => $clubOrg->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);

        $this->putJson("/api/v1/clubs/{$club->id}", [
            'persona_ids' => [$member->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['persona_ids']);

        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $director->persona_id,
            'organizacion_id' => $clubOrg->id,
            'estado' => true,
        ]);

        Sanctum::actingAs($director);
        $this->putJson("/api/v1/clubs/{$club->id}", [
            'persona_ids' => [$director->persona_id],
        ])->assertStatus(422)->assertJsonValidationErrors(['persona_ids']);

        $permission = Permission::query()->where('name', 'mi_club.remove_members')->firstOrFail();
        Role::query()->where('name', 'director')->firstOrFail()
            ->permissions()
            ->syncWithoutDetaching([$permission->id]);
        $director->clearPermissionCache();

        $this->putJson("/api/v1/clubs/{$club->id}", [
            'persona_ids' => [$member->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['persona_ids']);

        $this->putJson("/api/v1/clubs/{$club->id}", [
            'persona_ids' => [$director->persona_id],
        ])->assertOk();

        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $member->id,
            'organizacion_id' => $clubOrg->id,
            'estado' => false,
        ]);
        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $director->persona_id,
            'organizacion_id' => $clubOrg->id,
            'estado' => true,
        ]);

        $super = User::factory()->create(['email' => 'super-club@test.local']);
        $super->forceFill(['is_super' => true])->save();
        Sanctum::actingAs($super);

        $this->putJson("/api/v1/clubs/{$club->id}", [
            'persona_ids' => [],
        ])->assertOk();

        $this->assertDatabaseHas('persona_organizacion', [
            'persona_id' => $director->persona_id,
            'organizacion_id' => $clubOrg->id,
            'estado' => false,
        ]);
    }

    public function test_changing_director_removes_the_role_from_the_previous_person(): void
    {
        $super = $this->superAdmin();
        Sanctum::actingAs($super);
        [$club, $clubOrg] = $this->makeClub('Club Uno', 'CLB-1');
        [, $otherOrg] = $this->makeClub('Club Dos', 'CLB-2');

        $holder = User::factory()->create(['email' => 'holder.director@test.local']);
        $replacement = User::factory()->create(['email' => 'nuevo.director@test.local']);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['mode' => 'select', 'user_id' => $holder->id]],
        ])->assertOk();

        $holder->refresh();
        $this->attachDirectorRole($holder, (int) $otherOrg->id);
        $this->assertTrue($this->hasDirectorRole($holder, (int) $clubOrg->id));
        $this->assertTrue($this->hasDirectorRole($holder, (int) $otherOrg->id));

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['mode' => 'select', 'user_id' => $replacement->id]],
        ])->assertOk();

        $holder->refresh();
        $replacement->refresh();
        $this->assertFalse($this->hasDirectorRole($holder, (int) $clubOrg->id));
        $this->assertTrue($this->hasDirectorRole($holder, (int) $otherOrg->id));
        $this->assertTrue($this->hasDirectorRole($replacement, (int) $clubOrg->id));
    }

    public function test_only_super_admin_can_change_or_clear_an_assigned_director(): void
    {
        Sanctum::actingAs($this->admin());
        [$club, $clubOrg] = $this->makeClub('Club Protegido', 'CLB-P');
        $holder = User::factory()->create(['email' => 'director.protegido@test.local']);
        $other = User::factory()->create(['email' => 'otro.director@test.local']);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['mode' => 'select', 'user_id' => $holder->id]],
        ])->assertOk();
        $holder->refresh();

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['clear' => true]],
        ])->assertStatus(422)->assertJsonValidationErrors(['directors.director']);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['mode' => 'select', 'user_id' => $other->id]],
        ])->assertStatus(422)->assertJsonValidationErrors(['directors.director']);

        $this->assertTrue($this->hasDirectorRole($holder, (int) $clubOrg->id));
        $this->assertFalse($other->fresh()->hasRole('director'));

        Sanctum::actingAs($this->superAdmin());
        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['clear' => true]],
        ])->assertOk();

        $this->assertFalse($this->hasDirectorRole($holder->fresh(), (int) $clubOrg->id));
    }

    public function test_director_cannot_remove_their_own_post(): void
    {
        $super = $this->superAdmin();
        Sanctum::actingAs($super);
        [$club, $clubOrg] = $this->makeClub('Club Propio', 'CLB-OWN');

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => [
                'director' => [
                    'mode' => 'create',
                    'user' => [
                        'name' => 'Director Super',
                        'email' => 'director.super@test.local',
                        'password' => 'Password1!',
                    ],
                    'persona' => [
                        'tipo_identificacion' => 'CC',
                        'identificacion' => '900100299',
                        'nombre1' => 'Director',
                        'apellido1' => 'Super',
                    ],
                ],
            ],
        ])->assertOk();

        $director = User::query()->where('email', 'director.super@test.local')->firstOrFail();
        $director->forceFill(['is_super' => true])->save();
        Sanctum::actingAs($director);

        $this->putJson("/api/v1/clubs/{$club->id}/directors", [
            'directors' => ['director' => ['clear' => true]],
        ])->assertStatus(422)->assertJsonValidationErrors(['directors.director']);

        $this->assertTrue($this->hasDirectorRole($director->fresh(), (int) $clubOrg->id));
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['email' => 'super-'.uniqid().'@test.local']);
        $user->forceFill(['is_super' => true])->save();

        return $user;
    }

    /**
     * @return array{0: Club, 1: Organizacion}
     */
    private function makeClub(string $name, string $code): array
    {
        $iglesia = $this->createIglesia();
        $clubOrg = Organizacion::query()->create([
            'organizacion_padre_id' => $iglesia->id,
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => $name.' Org',
            'codigo' => $code,
            'estado' => true,
        ]);
        $club = Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => $name,
            'is_active' => true,
            'tipos' => ['conquistadores'],
        ]);

        return [$club, $clubOrg];
    }

    private function attachDirectorRole(User $user, int $organizacionId): void
    {
        $personaOrg = PersonaOrganizacion::query()->firstOrCreate(
            [
                'persona_id' => $user->persona_id,
                'organizacion_id' => $organizacionId,
            ],
            [
                'fecha_inicio' => now()->toDateString(),
                'estado' => true,
            ],
        );
        PersonaOrganizacionRol::query()->firstOrCreate([
            'persona_organizacion_id' => $personaOrg->id,
            'rol_id' => Role::query()->where('name', 'director')->value('id'),
        ]);
    }

    private function hasDirectorRole(User $user, int $organizacionId): bool
    {
        if (! $user->persona_id) {
            return false;
        }

        return PersonaOrganizacionRol::query()
            ->join('persona_organizacion', 'persona_organizacion.id', '=', 'persona_organizacion_rol.persona_organizacion_id')
            ->join('roles', 'roles.id', '=', 'persona_organizacion_rol.rol_id')
            ->where('persona_organizacion.persona_id', $user->persona_id)
            ->where('persona_organizacion.organizacion_id', $organizacionId)
            ->where('roles.name', 'director')
            ->exists();
    }
}
