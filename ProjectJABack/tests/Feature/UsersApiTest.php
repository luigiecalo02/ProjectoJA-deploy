<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsersApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'admin@test.local']);
        $user->forceFill(['is_admin' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    public function test_admin_can_list_users(): void
    {
        Sanctum::actingAs($this->admin());
        User::factory()->count(2)->create();

        $this->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['pagination']);
    }

    public function test_user_without_permission_cannot_list(): void
    {
        $user = User::factory()->create();
        // pastor via role_ids / POR; no role_user
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para esta acción');
    }

    public function test_admin_can_create_user(): void
    {
        Sanctum::actingAs($this->admin());
        $roleId = Role::query()->where('name', 'pastor')->value('id');

        $this->postJson('/api/v1/users', [
            'name' => 'Nuevo',
            'email' => 'nuevo@projectja.local',
            'password' => 'Password1!',
            'password_confirmation' => 'Password1!',
            'role_ids' => [$roleId],
        ])->assertCreated()->assertJsonPath('data.email', 'nuevo@projectja.local');
    }

    public function test_cannot_create_user_with_duplicate_email(): void
    {
        Sanctum::actingAs($this->admin());
        User::factory()->create(['email' => 'duplicado@projectja.local']);
        $roleId = Role::query()->where('name', 'pastor')->value('id');

        $this->postJson('/api/v1/users', [
            'name' => 'Otro',
            'email' => 'Duplicado@projectja.local',
            'password' => 'Password1!',
            'password_confirmation' => 'Password1!',
            'role_ids' => [$roleId],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_scoped_admin_only_lists_users_from_own_organization_downward(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);

        $distrito = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_DISTRITO,
            'nombre' => 'Distrito Norte',
            'codigo' => 'DIS-N-'.uniqid(),
            'estado' => true,
        ]);
        $iglesiaLocal = Organizacion::query()->create([
            'organizacion_padre_id' => $distrito->id,
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Norte',
            'codigo' => 'IGL-N-'.uniqid(),
            'estado' => true,
        ]);
        $iglesiaAjena = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Sur',
            'codigo' => 'IGL-S-'.uniqid(),
            'estado' => true,
        ]);

        $localUser = $this->userInOrganization($iglesiaLocal->id, 'local@test.local');
        $foreignUser = $this->userInOrganization($iglesiaAjena->id, 'ajeno@test.local');
        $admin = $this->scopedAdmin($distrito->id);

        Sanctum::actingAs($admin);

        $ids = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($localUser->id));
        $this->assertFalse($ids->contains($foreignUser->id));

        $filtered = collect($this->getJson('/api/v1/users?organizacion_id='.$iglesiaLocal->id)
            ->assertOk()
            ->json('data'))->pluck('id');
        $this->assertTrue($filtered->contains($localUser->id));
        $this->assertFalse($filtered->contains($foreignUser->id));

        $ignored = collect($this->getJson('/api/v1/users?organizacion_id='.$iglesiaAjena->id)
            ->assertOk()
            ->json('data'))->pluck('id');
        $this->assertTrue($ignored->contains($localUser->id));
        $this->assertFalse($ignored->contains($foreignUser->id));
    }

    public function test_admin_can_filter_users_by_club_ministry(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);

        $clubAve = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Aventureros Norte',
            'codigo' => 'AVE-N-'.uniqid(),
            'estado' => true,
        ]);
        $clubConq = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Conquistadores Norte',
            'codigo' => 'CON-N-'.uniqid(),
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubAve->id,
            'nombre' => 'Club Aventureros Norte',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubConq->id,
            'nombre' => 'Club Conquistadores Norte',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        $aveUser = $this->userInOrganization($clubAve->id, 'ave@test.local');
        $conqUser = $this->userInOrganization($clubConq->id, 'conq@test.local');

        Sanctum::actingAs($this->admin());

        $aventureros = collect($this->getJson('/api/v1/users?tipo_club=aventureros')
            ->assertOk()
            ->json('data'))->pluck('id');
        $this->assertTrue($aventureros->contains($aveUser->id));
        $this->assertFalse($aventureros->contains($conqUser->id));

        $conquistadores = collect($this->getJson('/api/v1/users?tipo_club=conquistadores')
            ->assertOk()
            ->json('data'))->pluck('id');
        $this->assertTrue($conquistadores->contains($conqUser->id));
        $this->assertFalse($conquistadores->contains($aveUser->id));
    }

    public function test_user_can_update_own_profile_and_password(): void
    {
        $user = User::factory()->create([
            'email' => 'lizzy@test.local',
            'password' => 'Password1!',
        ]);
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID-LIZZY',
            'nombre1' => 'Lizzy',
            'apellido1' => 'Club',
            'correo' => $user->email,
            'telefono' => '3000000000',
        ]);
        $user->forceFill(['persona_id' => $persona->id])->save();

        Sanctum::actingAs($user);

        $this->putJson("/api/v1/users/{$user->id}", [
            'name' => 'Lizzy Nueva',
            'email' => 'lizzy@test.local',
            'password' => 'NuevaClave1!',
            'password_confirmation' => 'NuevaClave1!',
            'persona' => [
                'tipo_identificacion' => 'CC',
                'identificacion' => 'ID-LIZZY',
                'nombre1' => 'Lizzy',
                'apellido1' => 'Nueva',
                'telefono' => '3001112233',
            ],
        ])->assertOk()
            ->assertJsonPath('data.persona.telefono', '3001112233')
            ->assertJsonPath('data.persona.apellido1', 'Nueva');

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NuevaClave1!', $user->fresh()->password));
    }

    public function test_updating_user_email_also_updates_linked_persona_correo(): void
    {
        Sanctum::actingAs($this->admin());

        $user = User::factory()->create([
            'name' => 'Luis Castro',
            'email' => 'luigiecalo@gmail.com',
        ]);
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID-LUIS-'.uniqid(),
            'nombre1' => 'Luis',
            'apellido1' => 'Castro',
            'correo' => 'luigiecalo@gmail.com2',
        ]);
        $user->forceFill(['persona_id' => $persona->id])->save();

        $this->putJson("/api/v1/users/{$user->id}", [
            'name' => 'Luis Castro',
            'email' => 'luigiecalo@gmail.com',
        ])->assertOk()
            ->assertJsonPath('data.email', 'luigiecalo@gmail.com')
            ->assertJsonPath('data.persona.correo', 'luigiecalo@gmail.com');

        $this->assertSame('luigiecalo@gmail.com', $persona->fresh()->correo);

        $this->putJson("/api/v1/users/{$user->id}", [
            'email' => 'luis.nuevo@test.local',
        ])->assertOk()
            ->assertJsonPath('data.email', 'luis.nuevo@test.local')
            ->assertJsonPath('data.persona.correo', 'luis.nuevo@test.local');

        $this->assertSame('luis.nuevo@test.local', $persona->fresh()->correo);
    }

    public function test_updating_user_email_syncs_persona_even_if_another_persona_has_that_correo(): void
    {
        Sanctum::actingAs($this->admin());

        $user = User::factory()->create(['email' => 'mio@test.local']);
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID-MIO-'.uniqid(),
            'nombre1' => 'Mio',
            'apellido1' => 'User',
            'correo' => 'desfasado@test.local',
        ]);
        $user->forceFill(['persona_id' => $persona->id])->save();

        Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID-OTRA-'.uniqid(),
            'nombre1' => 'Otra',
            'apellido1' => 'Persona',
            'correo' => 'mio@test.local',
        ]);

        $this->putJson("/api/v1/users/{$user->id}", [
            'email' => 'mio@test.local',
        ])->assertOk()
            ->assertJsonPath('data.persona.correo', 'mio@test.local');

        $this->assertSame('mio@test.local', $persona->fresh()->correo);
    }

    private function scopedAdmin(int $organizacionId): User
    {
        $user = User::factory()->create(['email' => 'district-admin@test.local']);
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ADM-'.uniqid(),
            'nombre1' => 'Admin',
            'apellido1' => 'Distrital',
            'correo' => $user->email,
        ]);
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $organizacionId,
            'estado' => true,
        ]);
        $user->forceFill([
            'is_admin' => true,
            'persona_id' => $persona->id,
            'active_organizacion_id' => $organizacionId,
        ])->save();
        $user->clearPermissionCache();

        return $user->fresh();
    }

    private function userInOrganization(int $organizacionId, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'USR-'.uniqid(),
            'nombre1' => 'Usuario',
            'apellido1' => 'Org',
            'correo' => $email,
        ]);
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $organizacionId,
            'estado' => true,
        ]);
        $user->forceFill(['persona_id' => $persona->id])->save();

        return $user->fresh();
    }

    public function test_updating_user_notifies_when_a_club_board_role_is_taken(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);
        Sanctum::actingAs($this->admin());

        $club = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Norte',
            'codigo' => 'CLB-NORTE-'.uniqid(),
            'estado' => true,
        ]);
        $iglesia = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Norte',
            'codigo' => 'IGL-NORTE-'.uniqid(),
            'estado' => true,
        ]);

        $directorRoleId = (int) Role::query()->where('name', 'director')->value('id');
        $memberRoleId = (int) Role::query()->where('name', 'miembro')->value('id');

        $holder = User::factory()->create([
            'name' => 'Ana Directora',
            'email' => 'ana.dir@test.local',
        ]);
        $holderPersona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'DIR-'.uniqid(),
            'nombre1' => 'Ana',
            'apellido1' => 'Directora',
            'correo' => $holder->email,
        ]);
        $holder->forceFill(['persona_id' => $holderPersona->id])->save();
        $holderMembership = PersonaOrganizacion::query()->create([
            'persona_id' => $holderPersona->id,
            'organizacion_id' => $club->id,
            'estado' => true,
        ]);
        PersonaOrganizacionRol::query()->create([
            'persona_organizacion_id' => $holderMembership->id,
            'rol_id' => $directorRoleId,
            'created_at' => now(),
        ]);

        $candidate = User::factory()->create(['email' => 'luis.nuevo@test.local']);
        $candidatePersona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'NEW-'.uniqid(),
            'nombre1' => 'Luis',
            'apellido1' => 'Nuevo',
            'correo' => $candidate->email,
        ]);
        $candidate->forceFill(['persona_id' => $candidatePersona->id])->save();

        $conflict = $this->putJson("/api/v1/users/{$candidate->id}", [
            'organizaciones' => [
                ['organizacion_id' => $club->id, 'rol_ids' => [$directorRoleId]],
            ],
        ]);

        $conflict->assertStatus(422);
        $this->assertSame(
            'Ana Directora ya es Director en el club Club Norte.',
            $conflict->json('errors')['organizaciones.0.rol_ids'][0] ?? null,
        );
        $this->assertNull(
            PersonaOrganizacion::query()
                ->where('persona_id', $candidatePersona->id)
                ->where('organizacion_id', $club->id)
                ->value('id'),
        );

        $this->putJson("/api/v1/users/{$candidate->id}", [
            'organizaciones' => [
                ['organizacion_id' => $club->id, 'rol_ids' => [$memberRoleId]],
            ],
        ])->assertOk();

        $this->putJson("/api/v1/users/{$candidate->id}", [
            'organizaciones' => [
                ['organizacion_id' => $iglesia->id, 'rol_ids' => [$directorRoleId]],
            ],
        ])->assertOk();
    }

    public function test_admin_can_export_filtered_users_to_excel(): void
    {
        Sanctum::actingAs($this->admin());
        User::factory()->create(['name' => 'Ana Exportable', 'email' => 'ana.export@test.local']);
        User::factory()->create(['name' => 'Bruno Fuera', 'email' => 'bruno.fuera@test.local']);

        $response = $this->get('/api/v1/users/export?q=Ana');

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml.sheet',
            (string) $response->headers->get('content-type'),
        );
        $shared = $this->xlsxSharedStrings($response->getContent());
        $this->assertStringContainsString('Ana Exportable', $shared);
        $this->assertStringContainsString('ana.export@test.local', $shared);
        $this->assertStringNotContainsString('Bruno Fuera', $shared);
        $this->assertStringNotContainsString('bruno.fuera@test.local', $shared);
    }

    public function test_user_without_permission_cannot_export_users(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/users/export')->assertForbidden();
    }

    public function test_scoped_admin_export_excludes_users_outside_organization(): void
    {
        $this->seed(OrganizacionCatalogSeeder::class);

        $distrito = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_DISTRITO,
            'nombre' => 'Distrito Export',
            'codigo' => 'DIS-EXP-'.uniqid(),
            'estado' => true,
        ]);
        $iglesiaLocal = Organizacion::query()->create([
            'organizacion_padre_id' => $distrito->id,
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Export Local',
            'codigo' => 'IGL-EXP-L-'.uniqid(),
            'estado' => true,
        ]);
        $iglesiaAjena = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_IGLESIA,
            'nombre' => 'Iglesia Export Ajena',
            'codigo' => 'IGL-EXP-A-'.uniqid(),
            'estado' => true,
        ]);

        $this->userInOrganization($iglesiaLocal->id, 'local.export@test.local');
        $this->userInOrganization($iglesiaAjena->id, 'ajeno.export@test.local');
        Sanctum::actingAs($this->scopedAdmin($distrito->id));

        $shared = $this->xlsxSharedStrings(
            $this->get('/api/v1/users/export')->assertOk()->getContent(),
        );
        $this->assertStringContainsString('local.export@test.local', $shared);
        $this->assertStringNotContainsString('ajeno.export@test.local', $shared);
    }

    private function xlsxSharedStrings(string $binary): string
    {
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'usuarios-read-'.uniqid().'.xlsx';
        file_put_contents($tmp, $binary);
        $zip = new \ZipArchive;
        $zip->open($tmp);
        $xml = (string) $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        @unlink($tmp);

        return html_entity_decode(strip_tags($xml));
    }
}
