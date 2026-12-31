<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoEvidencia;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionMovimiento;
use App\Modules\Events\Models\EventoValorComprobante;
use App\Modules\Events\Models\TipoEvento;
use App\Modules\Settings\Models\CuentaBancaria;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Organizations\Models\TipoOrganizacion;
use App\Modules\Users\Models\Permission;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TipoEventoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
    }

    public function test_list_filters_active_campamento_and_camporee(): void
    {
        Sanctum::actingAs($this->admin());
        $this->seed(TipoEventoSeeder::class);
        $union = $this->createOrg('Unión Campamentos');

        $ids = TipoEvento::query()->whereIn('slug', ['camporee', 'campamento', 'congreso'])->pluck('id', 'slug');

        $this->postJson('/api/v1/events', [
            'name' => 'Camporee activo',
            'starts_at' => '2026-12-01 08:00:00',
            'ends_at' => '2026-12-05 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_evento_id' => (int) $ids['camporee'],
        ])->assertCreated();
        $this->postJson('/api/v1/events', [
            'name' => 'Campamento en curso',
            'starts_at' => '2026-11-01 08:00:00',
            'ends_at' => '2026-11-03 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_evento_id' => (int) $ids['campamento'],
        ])->assertCreated();
        $this->postJson('/api/v1/events', [
            'name' => 'Camporee borrador',
            'starts_at' => '2026-12-10 08:00:00',
            'ends_at' => '2026-12-12 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_evento_id' => (int) $ids['camporee'],
        ])->assertCreated();
        $this->postJson('/api/v1/events', [
            'name' => 'Congreso publicado',
            'starts_at' => '2026-12-20 08:00:00',
            'ends_at' => '2026-12-21 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_evento_id' => (int) $ids['congreso'],
        ])->assertCreated();

        Event::query()->where('name', 'Camporee activo')->update(['estado' => Event::ESTADO_PUBLICADO]);
        Event::query()->where('name', 'Campamento en curso')->update(['estado' => Event::ESTADO_EN_PROCESO]);
        Event::query()->where('name', 'Congreso publicado')->update(['estado' => Event::ESTADO_PUBLICADO]);

        $names = collect($this->getJson('/api/v1/events?tipo_slugs=campamento,camporee&estados=publicado,en_proceso&solo_raiz=1')
            ->assertOk()
            ->json('data'))->pluck('name')->all();

        $this->assertEqualsCanonicalizing(['Camporee activo', 'Campamento en curso'], $names);

        $upcoming = collect($this->getJson('/api/v1/events?tipo_slugs=campamento,camporee&estados=publicado,en_proceso&solo_raiz=1&fecha=proximos')
            ->assertOk()
            ->json('data'))->pluck('name')->all();
        $this->assertSame([], $upcoming);

        $past = collect($this->getJson('/api/v1/events?tipo_slugs=campamento,camporee&estados=publicado,en_proceso&solo_raiz=1&fecha=pasados')
            ->assertOk()
            ->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Camporee activo', 'Campamento en curso'], $past);
    }

    public function test_campamentos_list_follows_active_club_ministry(): void
    {
        $this->seed(TipoEventoSeeder::class);
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $clubOrg = $this->createOrg('Club Aventureros del Valle', null, Organizacion::TIPO_CLUB);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Aventureros del Valle',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);
        $tipoIds = TipoEvento::query()->whereIn('slug', ['camporee', 'campamento'])->pluck('id', 'slug');
        $aventureros = TipoOrganizacion::query()->where('nombre', 'like', '%Aventurer%')->firstOrFail();
        $conquistadores = TipoOrganizacion::query()->where('nombre', 'like', '%Conquistador%')->firstOrFail();

        foreach ([
            'Camporee aventureros' => [(int) $tipoIds['camporee'], (int) $aventureros->id],
            'Camporee conquistadores' => [(int) $tipoIds['camporee'], (int) $conquistadores->id],
            'Camporee libre' => [(int) $tipoIds['camporee'], null],
            'Campamento aventureros' => [(int) $tipoIds['campamento'], (int) $aventureros->id],
        ] as $name => [$tipoId, $audienceId]) {
            $this->postJson('/api/v1/events', [
                'name' => $name,
                'starts_at' => '2026-08-01 08:00:00',
                'ends_at' => '2026-08-03 18:00:00',
                'organizacion_id' => $clubOrg->id,
                'tipo_evento_id' => $tipoId,
            ])->assertCreated();
            $event = Event::query()->where('name', $name)->firstOrFail();
            $event->update(['estado' => Event::ESTADO_PUBLICADO]);
            if ($audienceId) {
                $event->tiposOrganizacion()->sync([$audienceId]);
            }
        }

        $admin->forceFill(['active_organizacion_id' => $clubOrg->id])->save();
        Sanctum::actingAs($admin->fresh());
        $forClub = collect($this->getJson('/api/v1/events?campamentos=1&solo_raiz=1')->assertOk()->json('data'))
            ->pluck('name')
            ->all();
        $this->assertEqualsCanonicalizing(['Camporee aventureros'], $forClub);

        $admin->forceFill(['active_organizacion_id' => null])->save();
        Sanctum::actingAs($admin->fresh());
        $forPlatform = collect($this->getJson('/api/v1/events?campamentos=1&solo_raiz=1')->assertOk()->json('data'))
            ->pluck('name')
            ->all();
        $this->assertEqualsCanonicalizing(
            ['Camporee aventureros', 'Camporee conquistadores', 'Camporee libre'],
            $forPlatform,
        );
    }

    public function test_campamentos_list_only_shows_camporees_for_active_organization(): void
    {
        $this->seed(TipoEventoSeeder::class);
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $camporeeTipo = (int) TipoEvento::query()->where('slug', 'camporee')->value('id');

        $unionA = $this->createOrg('Unión Norte Campamentos');
        $iglesiaA = $this->createOrg('Iglesia Norte Campamentos', $unionA->id, Organizacion::TIPO_IGLESIA);
        $unionB = $this->createOrg('Unión Sur Campamentos');
        $iglesiaB = $this->createOrg('Iglesia Sur Campamentos', $unionB->id, Organizacion::TIPO_IGLESIA);

        foreach ([
            'Camporee Norte' => $unionA->id,
            'Camporee Sur' => $unionB->id,
            'Camporee Iglesia Norte' => $iglesiaA->id,
        ] as $name => $orgId) {
            $this->postJson('/api/v1/events', [
                'name' => $name,
                'starts_at' => now()->addDays(8)->toDateTimeString(),
                'ends_at' => now()->addDays(10)->toDateTimeString(),
                'organizacion_id' => $orgId,
                'organizacion_ids' => [$orgId],
                'tipo_evento_id' => $camporeeTipo,
                'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            ])->assertCreated();
            Event::query()->where('name', $name)->update(['estado' => Event::ESTADO_PUBLICADO]);
        }

        $user = $this->clubDirector($iglesiaA, 'iglesia-campamentos@test.local');
        Sanctum::actingAs($user);

        $names = collect($this->getJson('/api/v1/events?campamentos=1&solo_raiz=1')->assertOk()->json('data'))
            ->pluck('name')
            ->all();

        $this->assertEqualsCanonicalizing(['Camporee Norte', 'Camporee Iglesia Norte'], $names);
        $this->assertNotContains('Camporee Sur', $names);
    }

    public function test_campamentos_list_is_allowed_without_events_permission(): void
    {
        $this->seed(TipoEventoSeeder::class);
        $union = $this->createOrg('Unión Sin Eventos');
        $iglesia = $this->createOrg('Iglesia Sin Eventos', $union->id, Organizacion::TIPO_IGLESIA);
        $role = Role::query()->create([
            'name' => 'sin_eventos',
            'display_name' => 'Sin eventos',
            'is_system' => false,
            'estado' => true,
        ]);
        $role->permissions()->sync(
            Permission::query()->where('name', 'dashboard.view')->pluck('id')
        );
        $user = $this->clubDirector($iglesia, 'sin-eventos@test.local');
        $user->forceFill(['active_rol_id' => $role->id])->save();
        $user->clearPermissionCache();

        Sanctum::actingAs($user->fresh());
        $this->assertFalse($user->fresh()->hasPermission('events.view'));
        $this->assertFalse($user->fresh()->hasPermission('campamentos.view'));

        $this->getJson('/api/v1/events?campamentos=1&solo_raiz=1')
            ->assertOk()
            ->assertJsonPath('data', []);
        $this->getJson('/api/v1/events')->assertForbidden();
    }

    public function test_director_without_events_view_can_open_live_camporee(): void
    {
        $this->seed(TipoEventoSeeder::class);
        Sanctum::actingAs($this->admin());
        $clubOrg = $this->createOrg('Club Aventureros Acceso', null, Organizacion::TIPO_CLUB);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Aventureros Acceso',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);
        $aventureros = TipoOrganizacion::query()->where('nombre', 'like', '%Aventurer%')->firstOrFail();
        $camporeeTipo = (int) TipoEvento::query()->where('slug', 'camporee')->value('id');
        $campamentoTipo = (int) TipoEvento::query()->where('slug', 'campamento')->value('id');

        $this->postJson('/api/v1/events', [
            'name' => 'Camporee director',
            'starts_at' => now()->addDays(10)->toDateTimeString(),
            'ends_at' => now()->addDays(12)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tipo_evento_id' => $camporeeTipo,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
        ])->assertCreated();
        $camporee = Event::query()->where('name', 'Camporee director')->firstOrFail();
        $camporee->update([
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ]);
        $camporee->tiposOrganizacion()->sync([$aventureros->id]);

        $this->postJson('/api/v1/events', [
            'name' => 'Campamento no camporee',
            'starts_at' => now()->addDays(10)->toDateTimeString(),
            'ends_at' => now()->addDays(12)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tipo_evento_id' => $campamentoTipo,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
        ])->assertCreated();
        $other = Event::query()->where('name', 'Campamento no camporee')->firstOrFail();
        $other->update(['estado' => Event::ESTADO_PUBLICADO]);
        $other->tiposOrganizacion()->sync([$aventureros->id]);

        $director = $this->clubDirector($clubOrg, 'dir-campamentos@test.local');
        $eventsViewId = (int) Permission::query()->where('name', 'events.view')->value('id');
        Role::query()->findOrFail($director->active_rol_id)->permissions()->detach($eventsViewId);
        $director->clearPermissionCache();

        Sanctum::actingAs($director->fresh());
        $this->assertFalse($director->fresh()->hasPermission('events.view'));
        $this->assertTrue($director->fresh()->hasPermission('campamentos.view'));
        $this->getJson('/api/v1/events/'.$camporee->id)->assertOk();
        $this->getJson('/api/v1/events/'.$camporee->id.'/participation')->assertOk();
        $this->getJson('/api/v1/events/'.$other->id)->assertForbidden();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'events-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    private function associationAdmin(Organizacion $org, string $email): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Admin',
            'apellido1' => 'Asociacion',
            'correo' => $email,
        ]);
        $membership = PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);
        $roleId = (int) Role::query()->where('name', 'admin')->value('id');
        PersonaOrganizacionRol::query()->create([
            'persona_organizacion_id' => $membership->id,
            'rol_id' => $roleId,
        ]);

        $user = User::factory()->create([
            'email' => $email,
            'persona_id' => $persona->id,
        ]);
        $user->forceFill([
            'is_admin' => false,
            'is_super' => false,
            'active_organizacion_id' => $org->id,
            'active_rol_id' => $roleId,
        ])->save();
        $user->clearPermissionCache();

        return $user->fresh();
    }

    private function clubDirector(Organizacion $org, string $email): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Director',
            'apellido1' => 'Campamentos',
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

    private function createOrg(string $nombre, ?int $padreId = null, int $tipoId = Organizacion::TIPO_UNION): Organizacion
    {
        return Organizacion::query()->create([
            'organizacion_padre_id' => $padreId,
            'tipo_organizacion_id' => $tipoId,
            'nombre' => $nombre,
            'codigo' => strtoupper(substr(md5($nombre.microtime()), 0, 8)),
            'estado' => true,
        ]);
    }

    public function test_admin_can_create_event_with_organizations(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Test');

        $response = $this->postJson('/api/v1/events', [
            'name' => 'Camporee 2026',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'estado' => 'publicado',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Camporee 2026')
            ->assertJsonPath('data.organizacion_id', $union->id)
            ->assertJsonPath('data.organizacion_ids.0', $union->id);

        $this->assertDatabaseHas('evento_organizacion', [
            'evento_id' => $response->json('data.id'),
            'organizacion_id' => $union->id,
        ]);
    }

    public function test_director_creates_event_only_in_own_organization(): void
    {
        $mine = $this->createOrg('Club Director', null, Organizacion::TIPO_CLUB);
        $other = $this->createOrg('Club Ajeno', null, Organizacion::TIPO_CLUB);
        $director = $this->directorUser($mine, 'dir-create-org@test.local');

        Sanctum::actingAs($director);
        $this->postJson('/api/v1/events', [
            'name' => 'Reunión de club',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'organizacion_id' => $other->id,
            'organizacion_ids' => [$other->id],
        ])->assertCreated()
            ->assertJsonPath('data.visibilidad', Event::VISIBILIDAD_ORGANIZACION)
            ->assertJsonPath('data.organizacion_id', $mine->id)
            ->assertJsonPath('data.organizacion_ids.0', $mine->id);
    }

    public function test_org_event_is_visible_only_to_related_users(): void
    {
        $mine = $this->createOrg('Club Visible', null, Organizacion::TIPO_CLUB);
        $other = $this->createOrg('Club Oculto', null, Organizacion::TIPO_CLUB);
        $director = $this->directorUser($mine, 'dir-org-vis@test.local');
        $member = $this->directorUser($mine, 'miembro-org-vis@test.local');
        $stranger = $this->directorUser($other, 'dir-org-hid@test.local');

        Sanctum::actingAs($director);
        $eventId = $this->postJson('/api/v1/events', [
            'name' => 'Actividad de club',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'visibilidad' => Event::VISIBILIDAD_ORGANIZACION,
            'estado' => Event::ESTADO_PUBLICADO,
        ])->assertCreated()
            ->assertJsonPath('data.visibilidad', Event::VISIBILIDAD_ORGANIZACION)
            ->assertJsonPath('data.organizacion_id', $mine->id)
            ->json('data.id');

        $parent = $this->createOrg('Asociación Padre', null, Organizacion::TIPO_ASOCIACION);
        $mine->forceFill(['organizacion_padre_id' => $parent->id])->save();
        $parentUser = $this->directorUser($parent, 'dir-asoc-padre@test.local');

        $event = Event::query()->findOrFail($eventId);
        $this->assertTrue($event->isVisibleTo($member));
        $this->assertFalse($event->isVisibleTo($stranger));
        $this->assertFalse($event->isVisibleTo($parentUser));
        $this->assertTrue($event->isVisibleTo($this->admin()));

        Sanctum::actingAs($member);
        $mineIds = collect($this->getJson('/api/v1/events?solo_raiz=1')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($eventId, $mineIds->all());

        Sanctum::actingAs($stranger);
        $otherIds = collect($this->getJson('/api/v1/events?solo_raiz=1')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($eventId, $otherIds->all());

        Sanctum::actingAs($parentUser);
        $parentIds = collect($this->getJson('/api/v1/events?solo_raiz=1')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($eventId, $parentIds->all());
    }

    public function test_club_user_sees_public_libre_and_parent_organization_events(): void
    {
        $asociacion = $this->createOrg('Asociación Alcance', null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia Alcance', $asociacion->id, Organizacion::TIPO_IGLESIA);
        $club = $this->createOrg('Club Alcance', $iglesia->id, Organizacion::TIPO_CLUB);
        $otroClub = $this->createOrg('Club Hermano', $iglesia->id, Organizacion::TIPO_CLUB);
        $director = $this->directorUser($club, 'dir-alcance@test.local');

        Sanctum::actingAs($this->admin());
        $libreId = $this->postJson('/api/v1/events', [
            'name' => 'Camporee libre',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'audiencia_keys' => ['libre'],
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => Event::ESTADO_PUBLICADO,
        ])->assertCreated()->json('data.id');

        $alcanceId = $this->postJson('/api/v1/events', [
            'name' => 'Reunión de asociación',
            'starts_at' => now()->addDays(3)->toDateTimeString(),
            'ends_at' => now()->addDays(4)->toDateTimeString(),
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'audiencia_keys' => ['libre'],
            'visibilidad' => Event::VISIBILIDAD_ORGANIZACION,
            'estado' => Event::ESTADO_PUBLICADO,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->directorUser($otroClub, 'dir-hermano@test.local'));
        $hermanoId = $this->postJson('/api/v1/events', [
            'name' => 'Actividad del otro club',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(6)->toDateTimeString(),
            'visibilidad' => Event::VISIBILIDAD_ORGANIZACION,
            'estado' => Event::ESTADO_PUBLICADO,
        ])->assertCreated()->json('data.id');

        $libre = Event::query()->findOrFail($libreId);
        $alcance = Event::query()->findOrFail($alcanceId);
        $hermano = Event::query()->findOrFail($hermanoId);

        $this->assertTrue($libre->isVisibleTo($director));
        $this->assertTrue($alcance->isVisibleTo($director));
        $this->assertFalse($hermano->isVisibleTo($director));

        Sanctum::actingAs($director);
        $ids = collect($this->getJson('/api/v1/events?solo_raiz=1&proximos=1&per_page=30')->assertOk()->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($libreId, $ids);
        $this->assertContains($alcanceId, $ids);
        $this->assertNotContains($hermanoId, $ids);
    }

    public function test_user_without_create_permission_cannot_create_event(): void
    {
        Sanctum::actingAs(User::factory()->create(['email' => 'sin-create@test.local']));

        $this->postJson('/api/v1/events', [
            'name' => 'No permitido',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
        ])->assertForbidden();
    }

    public function test_admin_can_upload_event_image(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $event = Event::query()->create([
            'name' => 'Con imagen',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_BORRADOR,
        ]);

        $file = UploadedFile::fake()->image('evento.jpg', 640, 480);

        $this->post("/api/v1/events/{$event->id}/image", [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ])->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($event->fresh()->image_url);
    }

    public function test_admin_can_upload_event_banner(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $event = Event::query()->create([
            'name' => 'Con banner',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_BORRADOR,
        ]);

        $file = UploadedFile::fake()->image('banner.jpg', 1920, 600);

        $this->post("/api/v1/events/{$event->id}/banner", [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ])->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($event->fresh()->banner_url);
    }

    public function test_association_admin_sees_private_subevents_when_managing_event(): void
    {
        $asociacion = $this->createOrg('Asociación Árbol', null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia Árbol', $asociacion->id, Organizacion::TIPO_IGLESIA);
        $clubOrg = $this->createOrg('Club Árbol', $iglesia->id, Organizacion::TIPO_CLUB);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Árbol',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee árbol',
            'starts_at' => '2026-07-20 08:00:00',
            'ends_at' => '2026-07-24 18:00:00',
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'tiene_subeventos' => true,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $group = $this->postJson('/api/v1/events', [
            'name' => 'Bloque árbol',
            'starts_at' => '2026-07-20 08:00:00',
            'ends_at' => '2026-07-24 18:00:00',
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $asociacion->id,
            'tiene_subeventos' => true,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $public = $this->postJson('/api/v1/events', [
            'name' => 'Actividad pública',
            'starts_at' => '2026-07-21 08:00:00',
            'ends_at' => '2026-07-21 12:00:00',
            'evento_padre_id' => $group['id'],
            'organizacion_id' => $asociacion->id,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $private = $this->postJson('/api/v1/events', [
            'name' => 'Actividad privada',
            'starts_at' => '2026-07-21 08:00:00',
            'ends_at' => '2026-07-21 12:00:00',
            'evento_padre_id' => $group['id'],
            'organizacion_id' => $asociacion->id,
            'visibilidad' => Event::VISIBILIDAD_PRIVADO,
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $assocAdmin = $this->associationAdmin($asociacion, 'admin-arbol@test.local');
        \Illuminate\Support\Facades\DB::table('evento_juez')->insert([
            'evento_id' => $public['id'],
            'user_id' => $assocAdmin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs($assocAdmin);

        $names = collect($this->getJson('/api/v1/events?evento_padre_id='.$group['id'].'&per_page=100')
            ->assertOk()
            ->json('data'))->pluck('name');
        $this->assertTrue($names->contains('Actividad pública'));
        $this->assertTrue($names->contains('Actividad privada'));

        $showNames = collect($this->getJson('/api/v1/events/'.$group['id'])
            ->assertOk()
            ->json('data.hijos'))->pluck('name');
        $this->assertTrue($showNames->contains('Actividad privada'));

        $this->getJson('/api/v1/events/'.$private['id'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Actividad privada');
        $this->putJson('/api/v1/events/'.$private['id'], [
            'name' => 'Actividad privada editada',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Actividad privada editada');

        Sanctum::actingAs($this->clubDirector($clubOrg, 'dir-arbol@test.local'));
        $directorNames = collect($this->getJson('/api/v1/events?evento_padre_id='.$group['id'].'&per_page=100')
            ->assertOk()
            ->json('data'))->pluck('name');
        $this->assertTrue($directorNames->contains('Actividad pública'));
        $this->assertFalse($directorNames->contains('Actividad privada'));
        $this->getJson('/api/v1/events/'.$private['id'])->assertForbidden();
    }

    public function test_subevent_director_visibility_inherits_and_hides_fields(): void
    {
        $asociacion = $this->createOrg('Asociación Visibilidad', null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia Visibilidad', $asociacion->id, Organizacion::TIPO_IGLESIA);
        $clubOrg = $this->createOrg('Club Visibilidad', $iglesia->id, Organizacion::TIPO_CLUB);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Visibilidad',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee visibilidad',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id, $clubOrg->id],
            'tiene_subeventos' => true,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $hidden = [
            'puntaje' => false,
            'tipo_evento' => false,
            'categoria' => false,
            'fecha_fin' => false,
            'jueces' => false,
            'supervisores' => false,
        ];

        $parent = $this->postJson('/api/v1/events', [
            'name' => 'Bloque visibilidad',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $asociacion->id,
            'tiene_subeventos' => true,
            'puntaje_maximo' => 100,
            'es_calificable' => true,
            'maneja_fecha_fin' => true,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
            'visibilidad_director' => $hidden,
        ])->assertCreated()
            ->assertJsonPath('data.visibilidad_director.puntaje', false)
            ->assertJsonPath('data.visibilidad_director.jueces', false)
            ->json('data');

        $child = $this->postJson('/api/v1/events', [
            'name' => 'Hijo visibilidad',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-02 18:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $asociacion->id,
            'puntaje_maximo' => 40,
            'es_calificable' => true,
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
        ])->assertCreated()
            ->assertJsonPath('data.visibilidad_director.puntaje', false)
            ->assertJsonPath('data.visibilidad_director.categoria', false)
            ->json('data');

        $this->putJson('/api/v1/events/'.$child['id'], [
            'name' => 'Hijo visibilidad',
            'visibilidad_director' => [
                'puntaje' => true,
                'tipo_evento' => false,
                'categoria' => true,
                'fecha_fin' => false,
                'jueces' => false,
                'supervisores' => true,
            ],
        ])->assertOk()
            ->assertJsonPath('data.visibilidad_director.puntaje', true)
            ->assertJsonPath('data.visibilidad_director.categoria', true)
            ->assertJsonPath('data.puntaje_maximo', 40);

        Sanctum::actingAs($this->clubDirector($clubOrg, 'dir-visibilidad@test.local'));
        $this->getJson('/api/v1/events/'.$parent['id'])
            ->assertOk()
            ->assertJsonPath('data.visibilidad_director.puntaje', false)
            ->assertJsonPath('data.puntaje_maximo', null)
            ->assertJsonPath('data.jueces', [])
            ->assertJsonPath('data.categoria_subevento', null);

        $this->getJson('/api/v1/events/'.$child['id'])
            ->assertOk()
            ->assertJsonPath('data.visibilidad_director.puntaje', true)
            ->assertJsonPath('data.puntaje_maximo', 40)
            ->assertJsonPath('data.tipo_evento', null);
    }

    public function test_child_event_must_be_within_parent_when_es_en_sitio(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Padre');

        $parent = $this->postJson('/api/v1/events', [
            'name' => 'Camporee',
            'starts_at' => '2026-07-20 08:00:00',
            'ends_at' => '2026-07-24 18:00:00',
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'es_en_sitio' => true,
            'tiene_subeventos' => true,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/events', [
            'name' => 'Concurso fuera de rango',
            'starts_at' => '2026-07-10 08:00:00',
            'ends_at' => '2026-07-10 12:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $union->id,
            'es_en_sitio' => true,
            'maneja_fecha_fin' => true,
        ])->assertStatus(422);

        $this->postJson('/api/v1/events', [
            'name' => 'Sin fecha propia',
            'starts_at' => '2026-07-10 08:00:00',
            'ends_at' => '2026-07-10 12:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $union->id,
            'es_en_sitio' => true,
            'maneja_fecha_fin' => false,
        ])->assertCreated();

        $this->postJson('/api/v1/events', [
            'name' => 'Concurso OK',
            'starts_at' => '2026-07-21 08:00:00',
            'ends_at' => '2026-07-21 12:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $union->id,
            'es_en_sitio' => true,
        ])->assertCreated()
            ->assertJsonPath('data.evento_padre_id', $parent['id']);
    }

    public function test_child_can_be_outside_parent_when_child_not_es_en_sitio(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Virtual');

        $parent = $this->postJson('/api/v1/events', [
            'name' => 'Camporee',
            'starts_at' => '2026-07-20 08:00:00',
            'ends_at' => '2026-07-24 18:00:00',
            'organizacion_id' => $union->id,
            'es_en_sitio' => true,
            'tiene_subeventos' => true,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/events', [
            'name' => 'Inscripción virtual',
            'starts_at' => '2026-07-10 08:00:00',
            'ends_at' => '2026-07-10 12:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $union->id,
            'es_en_sitio' => false,
        ])->assertCreated();
    }

    public function test_on_site_child_must_fit_even_if_parent_is_off_site(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Híbrida');

        $parent = $this->postJson('/api/v1/events', [
            'name' => 'Camporee virtual',
            'starts_at' => '2026-07-20 08:00:00',
            'ends_at' => '2026-07-24 18:00:00',
            'organizacion_id' => $union->id,
            'es_en_sitio' => false,
            'tiene_subeventos' => true,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/events', [
            'name' => 'Concurso fuera',
            'starts_at' => '2026-07-10 08:00:00',
            'ends_at' => '2026-07-10 12:00:00',
            'evento_padre_id' => $parent['id'],
            'organizacion_id' => $union->id,
            'es_en_sitio' => true,
            'maneja_fecha_fin' => true,
        ])->assertStatus(422);
    }

    public function test_event_accepts_tipo_organizacion_ids(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Tipos');
        $tipoClub = TipoOrganizacion::query()->where('id', Organizacion::TIPO_CLUB)->value('id')
            ?? TipoOrganizacion::query()->value('id');

        $this->postJson('/api/v1/events', [
            'name' => 'Solo clubes',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-02 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_organizacion_ids' => [$tipoClub],
        ])->assertCreated()
            ->assertJsonPath('data.tipo_organizacion_ids.0', $tipoClub);
    }

    public function test_event_accepts_tipo_evento_and_cupo_minimo(): void
    {
        Sanctum::actingAs($this->admin());
        $this->seed(TipoEventoSeeder::class);
        $union = $this->createOrg('Unión Tipos Evento');
        $tipoEventoId = TipoEvento::query()
            ->where('slug', 'camporee')
            ->value('id');
        $this->assertNotNull($tipoEventoId);

        $this->postJson('/api/v1/events', [
            'name' => 'Concurso Bíblico',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-02 18:00:00',
            'organizacion_id' => $union->id,
            'tipo_evento_id' => (int) $tipoEventoId,
            'cupo_ilimitado' => false,
            'cupo_minimo' => 10,
            'cupo_maximo' => 100,
        ])->assertCreated()
            ->assertJsonPath('data.tipo_evento_id', (int) $tipoEventoId)
            ->assertJsonPath('data.cupo_minimo', 10)
            ->assertJsonPath('data.cupo_maximo', 100);

        $this->getJson('/api/v1/events/tipos')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'camporee'])
            ->assertJsonMissing(['slug' => 'eventos-biblicos'])
            ->assertJsonMissing(['slug' => 'eventos-deportivos'])
            ->assertJsonMissing(['slug' => 'eventos-precamporee'])
            ->assertJsonFragment(['slug' => 'congreso'])
            ->assertJsonFragment(['slug' => 'actividad'])
            ->assertJsonFragment(['slug' => 'clase'])
            ->assertJsonFragment(['slug' => 'investidura'])
            ->assertJsonFragment(['slug' => 'campamento']);
    }

    public function test_cupo_minimo_cannot_exceed_maximo(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Cupos');

        $this->postJson('/api/v1/events', [
            'name' => 'Cupos inválidos',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-02 18:00:00',
            'organizacion_id' => $union->id,
            'cupo_ilimitado' => false,
            'cupo_minimo' => 50,
            'cupo_maximo' => 10,
        ])->assertStatus(422);
    }

    public function test_club_audience_hides_other_ministry_clubs(): void
    {
        $asociacion = $this->createOrg('Asociación Norte', null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia Central', $asociacion->id, Organizacion::TIPO_IGLESIA);
        $clubAventOrg = $this->createOrg('Club Aventureros', $iglesia->id, Organizacion::TIPO_CLUB);
        $clubConqOrg = $this->createOrg('Club Conquistadores', $iglesia->id, Organizacion::TIPO_CLUB);

        Club::query()->create([
            'organizacion_id' => $clubAventOrg->id,
            'nombre' => 'Aventureros Central',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubConqOrg->id,
            'nombre' => 'Conquistadores Central',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $tipoAventureros = TipoOrganizacion::query()
            ->where('nombre', 'like', '%Aventurer%')
            ->value('id');
        $this->assertNotNull($tipoAventureros);

        $eventId = $this->postJson('/api/v1/events', [
            'name' => 'Solo Aventureros',
            'starts_at' => '2026-09-01 08:00:00',
            'ends_at' => '2026-09-02 18:00:00',
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'tipo_organizacion_ids' => [(int) $tipoAventureros],
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $event = Event::query()->with('tiposOrganizacion')->findOrFail($eventId);

        $aventUser = $this->userInOrg($clubAventOrg->id);
        $conqUser = $this->userInOrg($clubConqOrg->id);

        $this->assertTrue($event->isVisibleTo($aventUser));
        $this->assertFalse($event->isVisibleTo($conqUser));
    }

    public function test_changing_audience_hides_event_but_keeps_inscriptions(): void
    {
        $asociacion = $this->createOrg('Asociación Audiencia', null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia Audiencia', $asociacion->id, Organizacion::TIPO_IGLESIA);
        $clubAventOrg = $this->createOrg('Club Aventureros Audiencia', $iglesia->id, Organizacion::TIPO_CLUB);
        $clubConqOrg = $this->createOrg('Club Conquistadores Audiencia', $iglesia->id, Organizacion::TIPO_CLUB);

        Club::query()->create([
            'organizacion_id' => $clubAventOrg->id,
            'nombre' => 'Aventureros Audiencia',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubConqOrg->id,
            'nombre' => 'Conquistadores Audiencia',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);

        $tipoAventureros = TipoOrganizacion::query()
            ->where('nombre', 'like', '%Aventurer%')
            ->value('id');
        $tipoConquistadores = TipoOrganizacion::query()
            ->where('nombre', 'like', '%Conquistador%')
            ->value('id');
        $this->assertNotNull($tipoAventureros);
        $this->assertNotNull($tipoConquistadores);

        Sanctum::actingAs($this->admin());
        $eventId = $this->postJson('/api/v1/events', [
            'name' => 'Cambio de audiencia',
            'starts_at' => '2026-09-01 08:00:00',
            'ends_at' => '2026-09-02 18:00:00',
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'tipo_organizacion_ids' => [(int) $tipoConquistadores],
            'visibilidad' => Event::VISIBILIDAD_PUBLICO,
            'estado' => 'publicado',
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $inscripcion = EventoInscripcion::query()->create([
            'evento_id' => $eventId,
            'tipo' => 'club',
            'organizacion_id' => $clubConqOrg->id,
            'estado' => EventoInscripcion::ESTADO_APROBADA,
        ]);

        $this->putJson('/api/v1/events/'.$eventId, [
            'tipo_organizacion_ids' => [(int) $tipoAventureros],
        ])->assertOk()
            ->assertJsonPath('data.tipo_organizacion_ids.0', (int) $tipoAventureros);

        $this->assertDatabaseHas('evento_inscripcion', [
            'id' => $inscripcion->id,
            'evento_id' => $eventId,
            'organizacion_id' => $clubConqOrg->id,
            'estado' => EventoInscripcion::ESTADO_APROBADA,
        ]);

        $event = Event::query()->with('tiposOrganizacion')->findOrFail($eventId);
        $aventUser = $this->userInOrg($clubAventOrg->id);
        $conqUser = $this->userInOrg($clubConqOrg->id);

        $this->assertTrue($event->isVisibleTo($aventUser));
        $this->assertFalse($event->isVisibleTo($conqUser));
    }

    public function test_event_keeps_audience_from_audiencia_keys(): void
    {
        $asociacion = $this->createOrg('Asociación Keys', null, Organizacion::TIPO_ASOCIACION);

        Sanctum::actingAs($this->admin());
        $eventId = $this->postJson('/api/v1/events', [
            'name' => 'Audiencia por claves',
            'starts_at' => '2026-09-01 08:00:00',
            'ends_at' => '2026-09-02 18:00:00',
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'tipo_organizacion_ids' => [999991],
            'audiencia_keys' => ['aventureros', 'conquistadores'],
            'estado' => 'borrador',
        ])->assertCreated()->json('data.id');

        $nombres = Event::query()
            ->with('tiposOrganizacion')
            ->findOrFail($eventId)
            ->tiposOrganizacion
            ->pluck('nombre')
            ->map(fn ($nombre) => mb_strtolower((string) $nombre))
            ->all();

        $this->assertTrue(collect($nombres)->contains(fn ($n) => str_contains($n, 'aventurer')));
        $this->assertTrue(collect($nombres)->contains(fn ($n) => str_contains($n, 'conquistador')));

        $this->putJson('/api/v1/events/'.$eventId, [
            'audiencia_keys' => ['libre'],
            'tipo_organizacion_ids' => [],
        ])->assertOk()
            ->assertJsonPath('data.tipo_organizacion_ids', []);
    }

    public function test_judge_offline_pack_includes_only_on_site_calificable_children(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $root = Event::query()->create([
            'name' => 'Camporee campo',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => true,
        ]);

        $activity = Event::query()->create([
            'name' => 'Nudo de salvamento',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => true,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
        ]);

        $remoteChild = Event::query()->create([
            'name' => 'Especialidad remota',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => false,
            'es_calificable' => true,
            'puntaje_maximo' => 40,
        ]);

        $block = Event::query()->create([
            'name' => 'Bloque especialidades',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => false,
            'es_calificable' => true,
            'puntaje_desde_hijos' => true,
        ]);

        $grandchild = Event::query()->create([
            'name' => 'Especialidad nieto',
            'evento_padre_id' => $block->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => false,
            'es_calificable' => true,
            'puntaje_maximo' => 25,
        ]);

        $foreignRoot = Event::query()->create([
            'name' => 'Evento remoto ajeno',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => false,
            'es_calificable' => true,
            'puntaje_maximo' => 50,
        ]);

        $response = $this->getJson('/api/v1/events/judge/offline-pack');

        $response->assertOk()
            ->assertJsonPath('success', true);

        $events = $response->json('data.events');
        $this->assertIsArray($events);
        $pack = collect($events)->firstWhere('event.id', $root->id);
        $this->assertNotNull($pack);
        $activityIds = array_column($pack['activities'], 'actividad_id');
        $this->assertContains($activity->id, $activityIds);
        $this->assertNotContains($remoteChild->id, $activityIds);
        $this->assertNotContains($grandchild->id, $activityIds);
        $this->assertNotContains($block->id, $activityIds);
        $this->assertNotContains($foreignRoot->id, $activityIds);
        $childIds = array_column($pack['event']['hijos'] ?? [], 'id');
        $this->assertContains($activity->id, $childIds);
        $this->assertNotContains($remoteChild->id, $childIds);
        $this->assertNotContains($block->id, $childIds);
        $this->assertNotEmpty($pack['board']['arbol'] ?? []);
    }

    public function test_judge_offline_pack_can_filter_a_single_event(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $first = Event::query()->create([
            'name' => 'Camporee A',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => true,
            'es_calificable' => true,
            'puntaje_maximo' => 80,
        ]);

        $second = Event::query()->create([
            'name' => 'Camporee B',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_en_sitio' => true,
            'es_calificable' => true,
            'puntaje_maximo' => 90,
        ]);

        $response = $this->getJson('/api/v1/events/judge/offline-pack?event_id='.$first->id);

        $response->assertOk();
        $events = $response->json('data.events');
        $this->assertCount(1, $events);
        $this->assertSame($first->id, $events[0]['event']['id']);
        $this->assertNotSame($second->id, $events[0]['event']['id']);
    }

    public function test_user_without_evaluate_cannot_download_offline_pack(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/events/judge/offline-pack')->assertForbidden();
    }

    private function userInOrg(int $organizacionId): User
    {
        $user = User::factory()->create();
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Test',
            'apellido1' => 'User',
            'correo' => $user->email,
        ]);
        $user->forceFill(['persona_id' => $persona->id])->save();

        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $organizacionId,
            'estado' => true,
        ]);

        return $user->fresh();
    }

    public function test_event_accepts_youtube_material_and_rejects_invalid_link(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Materiales');

        $event = $this->postJson('/api/v1/events', [
            'name' => 'Con materiales',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
        ])->assertCreated()->json('data');

        $this->postJson("/api/v1/events/{$event['id']}/archivos", [
            'tipo' => 'youtube',
            'url' => 'https://youtu.be/dQw4w9WgXcQ',
            'titulo' => 'Video oficial',
        ])->assertCreated()
            ->assertJsonPath('data.tipo', 'youtube')
            ->assertJsonPath('data.titulo', 'Video oficial');

        $this->postJson("/api/v1/events/{$event['id']}/archivos", [
            'tipo' => 'youtube',
            'url' => 'https://example.com/not-youtube',
        ])->assertStatus(422);

        $list = $this->getJson("/api/v1/events/{$event['id']}/archivos")->assertOk()->json('data');
        $this->assertCount(1, $list);

        $this->deleteJson("/api/v1/events/{$event['id']}/archivos/{$list[0]['id']}")->assertOk();
        $this->getJson("/api/v1/events/{$event['id']}/archivos")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_event_list_includes_inscritos_count(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Cupo');

        $created = $this->postJson('/api/v1/events', [
            'name' => 'Sin límite',
            'starts_at' => '2026-08-01 08:00:00',
            'ends_at' => '2026-08-03 18:00:00',
            'organizacion_id' => $union->id,
            'cupo_ilimitado' => true,
        ])->assertCreated()->json('data');

        $this->assertSame(0, $created['inscritos_count']);
    }

    public function test_director_can_save_enroll_draft_without_creating_movement(): void
    {
        [$admin, $event, $persona] = $this->clubEnrollmentContext('Borrador');
        Sanctum::actingAs($admin);

        $response = $this->putJson("/api/v1/events/{$event->id}/enroll-draft", [
            'participantes' => [[
                'ref' => 'miembro:'.$persona->id,
                'persona_id' => $persona->id,
                'tipo' => 'miembro',
            ]],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.estado', EventoInscripcion::ESTADO_BORRADOR)
            ->assertJsonPath('data.borrador.participantes.0.persona_id', $persona->id);

        $this->assertDatabaseHas('evento_inscripcion', [
            'id' => $response->json('data.id'),
            'estado' => EventoInscripcion::ESTADO_BORRADOR,
        ]);
        $this->assertDatabaseMissing('evento_inscripcion_movimiento', [
            'inscripcion_id' => $response->json('data.id'),
        ]);
        $this->assertDatabaseMissing('evento_inscripcion_persona', [
            'inscripcion_id' => $response->json('data.id'),
        ]);

        $this->getJson("/api/v1/events/{$event->id}/inscripciones-revision")
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.evento.id', $event->id)
            ->assertJsonPath('meta.evento.name', $event->name);
    }

    public function test_official_enrollment_change_requires_receipt(): void
    {
        Storage::fake('public');
        [$admin, $event, $persona] = $this->clubEnrollmentContext('Cambio');
        $otro = $this->personaInClub((int) $admin->active_organizacion_id);
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [[
                'ref' => 'miembro:'.$persona->id,
                'persona_id' => $persona->id,
                'tipo' => 'miembro',
            ]],
        ])->assertCreated()->assertJsonPath('data.estado', EventoInscripcion::ESTADO_PENDIENTE_REVISION);

        $this->postJson("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [
                [
                    'ref' => 'miembro:'.$persona->id,
                    'persona_id' => $persona->id,
                    'tipo' => 'miembro',
                ],
                [
                    'ref' => 'miembro:'.$otro->id,
                    'persona_id' => $otro->id,
                    'tipo' => 'miembro',
                ],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['comprobante']);

        $this->post("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [
                [
                    'ref' => 'miembro:'.$persona->id,
                    'persona_id' => $persona->id,
                    'tipo' => 'miembro',
                ],
                [
                    'ref' => 'miembro:'.$otro->id,
                    'persona_id' => $otro->id,
                    'tipo' => 'miembro',
                ],
            ],
            'comprobante' => UploadedFile::fake()->image('recibo.jpg'),
            'comprobante_valor' => 0,
        ])->assertCreated()
            ->assertJsonPath('data.estado', EventoInscripcion::ESTADO_PENDIENTE_REVISION)
            ->assertJsonPath('data.movimientos.1.cambios.resumen.filas.0.cambio', 'nuevo');

        $this->assertGreaterThanOrEqual(2, EventoInscripcionMovimiento::query()->count());
    }

    public function test_approved_enrollment_keeps_paid_participants_and_allows_additions(): void
    {
        Storage::fake('public');
        [$admin, $event, $persona] = $this->clubEnrollmentContext('Aprobado');
        $otro = $this->personaInClub((int) $admin->active_organizacion_id);
        Sanctum::actingAs($admin);

        $created = $this->postJson("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [[
                'ref' => 'miembro:'.$persona->id,
                'persona_id' => $persona->id,
                'tipo' => 'miembro',
            ]],
        ])->assertCreated();

        EventoInscripcion::query()->whereKey($created->json('data.id'))->update([
            'estado' => EventoInscripcion::ESTADO_APROBADA,
        ]);

        $this->postJson("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [[
                'ref' => 'miembro:'.$otro->id,
                'persona_id' => $otro->id,
                'tipo' => 'miembro',
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors(['participantes']);

        $this->post("/api/v1/events/{$event->id}/enroll", [
            'participantes' => [
                [
                    'ref' => 'miembro:'.$persona->id,
                    'persona_id' => $persona->id,
                    'tipo' => 'miembro',
                ],
                [
                    'ref' => 'miembro:'.$otro->id,
                    'persona_id' => $otro->id,
                    'tipo' => 'miembro',
                ],
            ],
            'comprobante' => UploadedFile::fake()->image('recibo.jpg'),
            'comprobante_valor' => 0,
        ])->assertCreated()->assertJsonPath('data.estado', EventoInscripcion::ESTADO_PENDIENTE_REVISION);
    }

    public function test_subevent_persists_edit_after_end_flag(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión plazo');

        $created = $this->postJson('/api/v1/events', [
            'name' => 'Actividad con plazo',
            'starts_at' => '2026-08-01 00:00:00',
            'ends_at' => '2026-08-03 00:00:00',
            'organizacion_id' => $union->id,
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => false,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'estado' => 'publicado',
        ])->assertCreated()->json('data');

        $this->assertFalse($created['permite_editar_despues_fin']);

        $updated = $this->putJson('/api/v1/events/'.$created['id'], [
            'permite_editar_despues_fin' => true,
        ])->assertOk()->json('data');

        $this->assertTrue($updated['permite_editar_despues_fin']);
    }

    public function test_evidence_is_blocked_after_deadline_unless_edit_allowed(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('Plazo');
        Sanctum::actingAs($admin);

        $activity = Event::query()->create([
            'name' => 'Evidencia vencida',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay()->startOfDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => false,
        ]);

        $this->assertTrue($activity->fresh()->locksDirectorAfterDeadline());

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/evidencia',
        ])->assertStatus(422)->assertJsonValidationErrors(['evento']);

        $activity->update(['permite_editar_despues_fin' => true]);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/evidencia',
        ])->assertCreated();
    }

    public function test_participation_score_awards_base_points_and_applies_late_penalty(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('ParticiparPenaliza');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $onTime = Event::query()->create([
            'name' => 'Participar a tiempo',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
            'puntaje_por_participar' => true,
            'criterios_compartidos' => false,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => true,
            'maneja_penalizaciones' => true,
            'puntos_penalizacion' => 15,
        ]);

        $late = Event::query()->create([
            'name' => 'Participar tarde',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
            'puntaje_por_participar' => true,
            'criterios_compartidos' => false,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => true,
            'maneja_penalizaciones' => true,
            'puntos_penalizacion' => 15,
        ]);

        $this->postJson("/api/v1/events/{$onTime->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/a-tiempo',
        ])->assertCreated();
        $this->postJson("/api/v1/events/{$late->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/tarde',
        ])->assertCreated();

        $this->actAsPlatformJudge($admin);

        $this->postJson("/api/v1/events/{$onTime->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'notificar' => false,
        ])->assertCreated()
            ->assertJsonPath('data.puntaje_obtenido', 100)
            ->assertJsonPath('data.puntos_participacion', 100)
            ->assertJsonPath('data.puntos_penalizacion_aplicada', 0)
            ->assertJsonPath('data.entrega_tardia', false);

        $this->postJson("/api/v1/events/{$late->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'notificar' => false,
        ])->assertCreated()
            ->assertJsonPath('data.puntaje_obtenido', 85)
            ->assertJsonPath('data.puntos_participacion', 100)
            ->assertJsonPath('data.puntos_penalizacion_aplicada', 15)
            ->assertJsonPath('data.entrega_tardia', true);
    }

    public function test_judge_board_pending_count_only_live_scoreable_activities(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('PendientesActivas');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $parent = Event::query()->create([
            'name' => 'Padre no calificable',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => false,
            'puntaje_desde_hijos' => true,
            'puntaje_maximo' => 3000,
        ]);

        $live = $this->makeScoreableChild($root, $admin, 'Activa asignable', Event::ESTADO_PUBLICADO, $parent->id);
        $draft = $this->makeScoreableChild($root, $admin, 'Borrador', Event::ESTADO_BORRADOR, $parent->id);
        $closed = $this->makeScoreableChild($root, $admin, 'Cerrada', Event::ESTADO_CERRADO, $parent->id);

        $this->attachSentEvidence($parent->id, $orgId, $admin->id);
        $this->attachSentEvidence($live->id, $orgId, $admin->id);
        $this->attachSentEvidence($draft->id, $orgId, $admin->id);
        $this->attachSentEvidence($closed->id, $orgId, $admin->id);

        $this->actAsPlatformJudge($admin);

        $payload = $this->getJson('/api/v1/events/'.$root->id.'/judge')
            ->assertOk()
            ->json('data');

        $resumen = collect($payload['clubes_resumen'])->firstWhere('organizacion_id', $orgId);
        $this->assertNotNull($resumen);
        $this->assertSame(1, (int) $resumen['eventos_pendientes']);
        $this->assertSame(
            [(int) $live->id],
            array_map('intval', array_keys($payload['pendientes'][(string) $orgId] ?? [])),
        );
    }

    public function test_judge_board_pending_count_only_assigned_activities(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('PendientesAsignadas');
        $orgId = (int) $admin->active_organizacion_id;
        $asociacionId = (int) $root->organizacion_id;
        Sanctum::actingAs($admin);

        $assigned = $this->makeScoreableChild($root, $admin, 'Asignada al juez', Event::ESTADO_PUBLICADO);
        $other = $this->makeScoreableChild($root, $admin, 'Otra actividad', Event::ESTADO_PUBLICADO);

        $this->attachSentEvidence($assigned->id, $orgId, $admin->id);
        $this->attachSentEvidence($other->id, $orgId, $admin->id);

        $judge = $this->associationAdmin(
            Organizacion::query()->findOrFail($asociacionId),
            'juez-pendientes@test.local',
        );
        \Illuminate\Support\Facades\DB::table('evento_juez')->insert([
            'evento_id' => $assigned->id,
            'user_id' => $judge->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs($judge);

        $payload = $this->getJson('/api/v1/events/'.$root->id.'/judge')
            ->assertOk()
            ->json('data');

        $resumen = collect($payload['clubes_resumen'])->firstWhere('organizacion_id', $orgId);
        $this->assertNotNull($resumen);
        $this->assertSame(1, (int) $resumen['eventos_pendientes']);
        $this->assertSame(
            [(int) $assigned->id],
            array_map('intval', array_keys($payload['pendientes'][(string) $orgId] ?? [])),
        );
    }

    public function test_judge_tree_keeps_assigned_children_under_disabled_parent(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('PadreDeshabilitadoJuez');
        $asociacionId = (int) $root->organizacion_id;
        Sanctum::actingAs($admin);

        $parent = Event::query()->create([
            'name' => 'Carpeta deshabilitada',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_DESHABILITADO,
            'es_calificable' => true,
            'puntaje_desde_hijos' => true,
            'puntaje_maximo' => 1000,
        ]);
        $assigned = $this->makeScoreableChild($root, $admin, 'Actividad asignada', Event::ESTADO_PUBLICADO, $parent->id);

        $judge = $this->associationAdmin(
            Organizacion::query()->findOrFail($asociacionId),
            'juez-padre-off@test.local',
        );
        \Illuminate\Support\Facades\DB::table('evento_juez')->insert([
            'evento_id' => $assigned->id,
            'user_id' => $judge->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs($judge);

        $arbol = $this->getJson('/api/v1/events/'.$root->id.'/judge')
            ->assertOk()
            ->json('data.arbol');

        $this->assertCount(1, $arbol);
        $this->assertSame('Carpeta deshabilitada', $arbol[0]['name'] ?? null);
        $this->assertFalse((bool) ($arbol[0]['puede_calificar'] ?? true));
        $this->assertSame('Actividad asignada', $arbol[0]['hijos'][0]['name'] ?? null);
        $this->assertTrue((bool) ($arbol[0]['hijos'][0]['puede_calificar'] ?? false));
    }

    public function test_judge_tree_follows_configured_subevent_orden(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('OrdenArbolJuez');
        Sanctum::actingAs($admin);

        $secondByOrder = $this->makeScoreableChild($root, $admin, 'Debe ir segundo', Event::ESTADO_PUBLICADO);
        $firstByOrder = $this->makeScoreableChild($root, $admin, 'Debe ir primero', Event::ESTADO_PUBLICADO);
        $secondByOrder->update(['orden' => 20]);
        $firstByOrder->update(['orden' => 10]);

        $this->actAsPlatformJudge($admin);

        $arbol = $this->getJson('/api/v1/events/'.$root->id.'/judge')
            ->assertOk()
            ->json('data.arbol');

        $this->assertSame(
            ['Debe ir primero', 'Debe ir segundo'],
            array_column($arbol, 'name'),
        );
        $this->assertSame([10, 20], array_column($arbol, 'orden'));
    }

    public function test_judge_subevento_includes_director_visibility(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('VisibilidadJuez');
        Sanctum::actingAs($admin);

        $activity = $this->makeScoreableChild($root, $admin, 'Con visibilidad', Event::ESTADO_PUBLICADO);
        $activity->update([
            'visibilidad_director' => [
                'puntaje' => false,
                'tipo_evento' => false,
                'categoria' => false,
                'fecha_fin' => true,
                'jueces' => true,
                'supervisores' => false,
            ],
        ]);

        $this->actAsPlatformJudge($admin);

        $payload = $this->getJson('/api/v1/events/'.$root->id.'/judge?subevento_id='.$activity->id)
            ->assertOk()
            ->json('data');

        $vis = $payload['actividad']['visibilidad_director'] ?? $payload['subevento']['visibilidad_director'] ?? [];
        $this->assertFalse($vis['puntaje']);
        $this->assertFalse($vis['categoria']);
        $this->assertFalse($vis['supervisores']);
        $this->assertTrue($vis['fecha_fin']);
        $this->assertTrue($vis['jueces']);
    }

    public function test_sent_evidence_stays_enviada_and_appears_pending_for_judge(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('EvidenciaEnviada');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $activity = $this->makeScoreableChild($root, $admin, 'Actividad evidencia', Event::ESTADO_PUBLICADO);

        $draft = $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/borrador',
            'estado' => EventoEvidencia::ESTADO_BORRADOR,
        ])->assertCreated()->json('data');
        $this->assertSame(EventoEvidencia::ESTADO_BORRADOR, $draft['estado']);

        $this->actAsPlatformJudge($admin);
        $before = $this->getJson('/api/v1/events/'.$root->id.'/judge')->assertOk()->json('data');
        $this->assertArrayNotHasKey((string) $activity->id, $before['pendientes'][(string) $orgId] ?? []);

        $this->actAsClubDirector($admin, $orgId);
        $sent = $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/enviada',
            'estado' => EventoEvidencia::ESTADO_ENVIADA,
        ])->assertCreated()->json('data');
        $this->assertSame(EventoEvidencia::ESTADO_ENVIADA, $sent['estado']);

        $participation = $this->getJson('/api/v1/events/'.$root->id.'/participation')->assertOk()->json('data');
        $node = collect($participation['evento']['hijos'])->firstWhere('id', $activity->id);
        $this->assertSame(EventoEvidencia::ESTADO_ENVIADA, $node['evidencias'][0]['estado'] ?? null);

        $this->actAsPlatformJudge($admin);
        $after = $this->getJson('/api/v1/events/'.$root->id.'/judge')->assertOk()->json('data');
        $this->assertSame(
            1,
            (int) (($after['pendientes'][(string) $orgId][(string) $activity->id]) ?? 0),
        );
        $resumen = collect($after['clubes_resumen'])->firstWhere('organizacion_id', $orgId);
        $this->assertGreaterThan(0, (int) ($resumen['eventos_pendientes'] ?? 0));
    }

    public function test_director_can_submit_evidence_while_event_is_in_process_if_deadline_open(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('EnProcesoPlazo');
        Sanctum::actingAs($admin);

        $root->update(['estado' => Event::ESTADO_EN_PROCESO]);

        $activity = Event::query()->create([
            'name' => 'Evidencia en proceso',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMinutes(5),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_EN_PROCESO,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => false,
        ]);

        $payload = $this->getJson('/api/v1/events/'.$root->id.'/participation')
            ->assertOk()
            ->json('data');

        $this->assertTrue($payload['modificacion_bloqueada']);
        $node = collect($payload['evento']['hijos'])->firstWhere('id', $activity->id);
        $this->assertTrue($node['modificacion_bloqueada']);
        $this->assertFalse($node['evidencia_bloqueada']);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/en-proceso',
        ])->assertCreated();
    }

    public function test_director_can_submit_evidence_when_root_is_closed_if_deadline_open(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('CerradoPlazo');
        Sanctum::actingAs($admin);

        $root->update(['estado' => Event::ESTADO_CERRADO]);

        $activity = Event::query()->create([
            'name' => 'Evidencia cerrada',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMinutes(5),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_EN_PROCESO,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => false,
        ]);

        $payload = $this->getJson('/api/v1/events/'.$root->id.'/participation')
            ->assertOk()
            ->json('data');
        $node = collect($payload['evento']['hijos'])->firstWhere('id', $activity->id);
        $this->assertFalse($node['evidencia_bloqueada']);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/cerrado',
        ])->assertCreated();
    }

    public function test_director_cannot_submit_evidence_when_event_is_cancelled(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('CanceladoPlazo');
        Sanctum::actingAs($admin);

        $root->update(['estado' => Event::ESTADO_CANCELADO]);

        $activity = Event::query()->create([
            'name' => 'Evidencia cancelada',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMinutes(5),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'maneja_fecha_fin' => true,
            'permite_editar_despues_fin' => false,
        ]);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/cancelado',
        ])->assertStatus(422)->assertJsonValidationErrors(['evento']);
    }

    public function test_director_cannot_change_evidence_after_judge_score_until_unlocked(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('EvidenciaCalif');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $activity = Event::query()->create([
            'name' => 'Evidencia tras nota',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 50,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
        ]);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/antes',
        ])->assertCreated();

        $this->actAsPlatformJudge($admin);
        $this->postJson("/api/v1/events/{$activity->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 40,
        ])->assertCreated()->assertJsonPath('data.permite_editar_evidencia', false);

        $this->actAsClubDirector($admin, $orgId);
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/despues',
        ])->assertStatus(422)->assertJsonValidationErrors(['evento']);

        $this->actAsPlatformJudge($admin);
        $this->postJson("/api/v1/events/{$activity->id}/calificaciones/evidencia-edicion", [
            'organizacion_id' => $orgId,
        ])->assertOk()->assertJsonPath('data.permite_editar_evidencia', true);

        $this->actAsClubDirector($admin, $orgId);
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/despues',
        ])->assertCreated();

        $this->actAsPlatformJudge($admin);
        $this->postJson("/api/v1/events/{$activity->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 42,
        ])->assertCreated()->assertJsonPath('data.permite_editar_evidencia', false);

        $this->actAsClubDirector($admin, $orgId);
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/otra',
        ])->assertStatus(422);

        $this->postJson("/api/v1/events/{$activity->id}/evidencia-edicion")
            ->assertOk()
            ->assertJsonPath('data.permite_editar_evidencia', true);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/otra',
        ])->assertCreated();
    }

    public function test_event_can_allow_multiple_evidencias_with_limit(): void
    {
        Sanctum::actingAs($this->admin());
        $union = $this->createOrg('Unión Evidencias');

        $created = $this->postJson('/api/v1/events', [
            'name' => 'Evento varias evidencias',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'estado' => 'publicado',
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'permite_varias_evidencias' => true,
            'max_evidencias' => 2,
        ])->assertCreated();

        $created->assertJsonPath('data.permite_varias_evidencias', true)
            ->assertJsonPath('data.max_evidencias', 2);

        $this->putJson('/api/v1/events/'.$created->json('data.id'), [
            'permite_varias_evidencias' => true,
            'max_evidencias' => 3,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
        ])->assertOk()
            ->assertJsonPath('data.max_evidencias', 3);
    }

    public function test_director_cannot_exceed_configured_evidence_limit(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('LimiteEvidencias');
        Sanctum::actingAs($admin);

        $activity = Event::query()->create([
            'name' => 'Varias evidencias',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'permite_varias_evidencias' => true,
            'max_evidencias' => 2,
        ]);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/uno',
        ])->assertCreated();
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/dos',
        ])->assertCreated();
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/tres',
        ])->assertStatus(422)->assertJsonValidationErrors(['evidencia']);

        $participation = $this->getJson('/api/v1/events/'.$root->id.'/participation')->assertOk()->json('data');
        $node = collect($participation['evento']['hijos'])->firstWhere('id', $activity->id);
        $this->assertTrue($node['permite_varias_evidencias']);
        $this->assertSame(2, $node['max_evidencias']);
        $this->assertCount(2, $node['evidencias']);
    }

    public function test_single_evidence_event_replaces_previous_club_evidence(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('UnaEvidencia');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $activity = $this->makeScoreableChild($root, $admin, 'Una evidencia', Event::ESTADO_PUBLICADO);

        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/primera',
        ])->assertCreated();
        $this->postJson("/api/v1/events/{$activity->id}/evidencias", [
            'tipo' => 'link',
            'url' => 'https://example.com/segunda',
        ])->assertCreated();

        $this->assertSame(
            1,
            EventoEvidencia::query()
                ->where('evento_id', $activity->id)
                ->where('organizacion_id', $orgId)
                ->count(),
        );
        $this->assertDatabaseHas('evento_evidencia', [
            'evento_id' => $activity->id,
            'organizacion_id' => $orgId,
            'url' => 'https://example.com/segunda',
        ]);
    }

    public function test_judge_cannot_save_or_notify_without_required_club_evidence(): void
    {
        [$admin, $root] = $this->clubEnrollmentContext('SinEvidencia');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $required = $this->makeScoreableChild($root, $admin, 'Requiere evidencia', Event::ESTADO_PUBLICADO);
        $optional = Event::query()->create([
            'name' => 'No requiere evidencia',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 50,
            'requiere_evidencia' => false,
        ]);

        $this->actAsPlatformJudge($admin);

        $blocked = $this->postJson("/api/v1/events/{$required->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 40,
            'notificar' => false,
        ]);
        $blocked->assertStatus(422)->assertJsonValidationErrors(['evidencia']);

        $this->postJson("/api/v1/events/{$required->id}/calificaciones/aviso-director", [
            'organizacion_id' => $orgId,
        ])->assertStatus(422)->assertJsonValidationErrors(['evidencia']);

        EventoEvidencia::query()->create([
            'evento_id' => $required->id,
            'organizacion_id' => $orgId,
            'tipo' => 'imagen',
            'titulo' => EventoEvidencia::TITULO_FOTO_JUEZ,
            'url' => 'https://example.com/foto-juez',
            'subido_por' => $admin->id,
            'estado' => EventoEvidencia::ESTADO_ENVIADA,
        ]);
        EventoEvidencia::query()->create([
            'evento_id' => $required->id,
            'organizacion_id' => $orgId,
            'tipo' => 'link',
            'titulo' => 'Borrador del club',
            'url' => 'https://example.com/borrador',
            'subido_por' => $admin->id,
            'estado' => EventoEvidencia::ESTADO_BORRADOR,
        ]);

        $this->postJson("/api/v1/events/{$required->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 40,
            'notificar' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['evidencia']);

        $this->attachSentEvidence($required->id, $orgId, $admin->id);

        $this->postJson("/api/v1/events/{$required->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 40,
            'notificar' => false,
        ])->assertCreated();

        $this->postJson("/api/v1/events/{$optional->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntaje_obtenido' => 20,
            'notificar' => false,
        ])->assertCreated();
    }

    public function test_director_sees_subevent_bank_accounts_and_can_upload_receipt(): void
    {
        Storage::fake('public');
        [$admin, $root] = $this->clubEnrollmentContext('ValorComp');
        Sanctum::actingAs($admin);

        $cuenta = CuentaBancaria::query()->create([
            'nombre' => 'Cuenta Asociación',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => CuentaBancaria::TIPO_AHORROS,
            'numero_cuenta' => '0011223344',
            'titular' => 'Asociación JA',
            'identificacion_titular' => '900123456',
            'activo' => true,
            'orden' => 0,
        ]);

        $activity = Event::query()->create([
            'name' => 'AMOR AL CAMPAMENTO',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonths(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'requiere_pago' => true,
            'precio' => 50000,
        ]);
        $activity->cuentasBancarias()->sync([$cuenta->id]);

        $node = collect(
            $this->getJson('/api/v1/events/'.$root->id.'/participation')
                ->assertOk()
                ->json('data.evento.hijos'),
        )->firstWhere('id', $activity->id);

        $this->assertTrue($node['requiere_pago']);
        $this->assertSame(50000.0, (float) $node['precio']);
        $this->assertSame([$cuenta->id], $node['cuenta_bancaria_ids']);
        $this->assertSame('0011223344', $node['cuentas_bancarias'][0]['numero_cuenta']);
        $this->assertSame([], $node['comprobantes']);

        $this->post("/api/v1/events/{$activity->id}/valor-comprobantes", [
            'valor' => 50000,
            'cuenta_bancaria_id' => $cuenta->id,
            'archivo' => UploadedFile::fake()->image('comprobante.jpg', 400, 400),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.valor', 50000)
            ->assertJsonPath('data.cuenta_bancaria_id', $cuenta->id)
            ->assertJsonPath('data.estado', 'pendiente');

        $after = collect(
            $this->getJson('/api/v1/events/'.$root->id.'/participation')
                ->assertOk()
                ->json('data.evento.hijos'),
        )->firstWhere('id', $activity->id);

        $this->assertCount(1, $after['comprobantes']);
        $this->assertSame('comprobante.jpg', $after['comprobantes'][0]['archivo_nombre']);
    }

    public function test_judge_reviews_valor_comprobante_and_can_set_participation_points(): void
    {
        Storage::fake('public');
        [$admin, $root] = $this->clubEnrollmentContext('PagoJuez');
        $orgId = (int) $admin->active_organizacion_id;
        Sanctum::actingAs($admin);

        $cuenta = CuentaBancaria::query()->create([
            'nombre' => 'Cuenta Asociación',
            'banco' => 'Bancolombia',
            'tipo_cuenta' => CuentaBancaria::TIPO_AHORROS,
            'numero_cuenta' => '0099887766',
            'titular' => 'Asociación JA',
            'identificacion_titular' => '900123456',
            'activo' => true,
            'orden' => 0,
        ]);

        $activity = Event::query()->create([
            'name' => 'Actividad de pago',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonths(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
            'puntaje_por_participar' => true,
            'criterios_compartidos' => true,
            'requiere_pago' => true,
            'precio' => 50000,
        ]);
        $activity->cuentasBancarias()->sync([$cuenta->id]);

        $this->post("/api/v1/events/{$activity->id}/valor-comprobantes", [
            'valor' => 50000,
            'cuenta_bancaria_id' => $cuenta->id,
            'archivo' => UploadedFile::fake()->image('pago.jpg', 400, 400),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actAsPlatformJudge($admin);

        $board = $this->getJson('/api/v1/events/'.$root->id.'/judge?actividad_id='.$activity->id)
            ->assertOk()
            ->json('data');

        $this->assertSame(
            1,
            (int) (($board['pendientes'][(string) $orgId][(string) $activity->id]) ?? 0),
        );
        $club = collect($board['clubes'])->firstWhere('organizacion_id', $orgId);
        $this->assertNotNull($club);
        $this->assertSame('en_revision', $club['estado']);
        $this->assertCount(1, $club['comprobantes'] ?? []);
        $this->assertSame('pendiente', $club['comprobantes'][0]['estado']);
        $receiptId = (int) $club['comprobantes'][0]['id'];

        $this->postJson("/api/v1/events/{$activity->id}/calificaciones", [
            'organizacion_id' => $orgId,
            'puntos_participacion' => 80,
            'notificar' => false,
        ])->assertCreated()
            ->assertJsonPath('data.puntaje_obtenido', 80)
            ->assertJsonPath('data.puntos_participacion_neta', 80);

        $this->assertSame(
            EventoValorComprobante::ESTADO_APROBADO,
            EventoValorComprobante::query()->findOrFail($receiptId)->estado,
        );

        $other = Event::query()->create([
            'name' => 'Actividad de pago rechazada',
            'evento_padre_id' => $root->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonths(3),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'es_calificable' => true,
            'puntaje_maximo' => 100,
            'puntaje_por_participar' => true,
            'requiere_pago' => true,
            'precio' => 20000,
        ]);
        $other->cuentasBancarias()->sync([$cuenta->id]);

        $this->actAsClubDirector($admin, $orgId);
        $rejected = $this->post("/api/v1/events/{$other->id}/valor-comprobantes", [
            'valor' => 20000,
            'cuenta_bancaria_id' => $cuenta->id,
            'archivo' => UploadedFile::fake()->image('pago-2.jpg', 400, 400),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->actAsPlatformJudge($admin);
        $this->postJson("/api/v1/events/{$other->id}/valor-comprobantes/{$rejected['id']}/rechazo", [
            'observacion' => 'El valor no coincide',
        ])->assertOk()->assertJsonPath('data.estado', 'rechazado');
    }

    public function test_coordinator_can_review_assigned_event_enrollments(): void
    {
        $admin = $this->admin();
        $union = $this->createOrg('Unión Coordinador');
        $coordinator = $this->coordinatorUser($union, 'coord-evento@test.local');
        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/v1/events', [
            'name' => 'Evento con coordinador',
            'starts_at' => now()->addMonth()->toDateTimeString(),
            'ends_at' => now()->addMonths(2)->toDateTimeString(),
            'organizacion_id' => $union->id,
            'organizacion_ids' => [$union->id],
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
            'coordinador_ids' => [$coordinator->id],
        ])->assertCreated();

        $created
            ->assertJsonPath('data.coordinador_ids.0', $coordinator->id)
            ->assertJsonPath('data.coordinadores.0.email', 'coord-evento@test.local');

        $eventId = (int) $created->json('data.id');
        $this->assertDatabaseHas('evento_coordinador', [
            'evento_id' => $eventId,
            'user_id' => $coordinator->id,
        ]);

        $this->getJson('/api/v1/events/coordinadores')
            ->assertOk()
            ->assertJsonPath('data.0.id', $coordinator->id);

        Sanctum::actingAs($coordinator);
        $this->getJson("/api/v1/events/{$eventId}/inscripciones-revision")
            ->assertOk()
            ->assertJsonPath('meta.evento.id', $eventId);

        $outsider = $this->clubDirector($union, 'dir-no-coord@test.local');
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/events/{$eventId}/inscripciones-revision")
            ->assertForbidden();
    }

    private function coordinatorUser(Organizacion $org, string $email): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Coord',
            'apellido1' => 'Evento',
            'correo' => $email,
        ]);
        $membership = PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);
        $roleId = (int) Role::query()->where('name', 'coordinador')->value('id');
        PersonaOrganizacionRol::query()->create([
            'persona_organizacion_id' => $membership->id,
            'rol_id' => $roleId,
        ]);

        $user = User::factory()->create([
            'email' => $email,
            'persona_id' => $persona->id,
            'name' => 'Coord Evento',
        ]);
        $user->forceFill([
            'active_organizacion_id' => $org->id,
            'active_rol_id' => $roleId,
        ])->save();
        $user->clearPermissionCache();

        return $user->fresh();
    }

    private function makeScoreableChild(
        Event $root,
        User $admin,
        string $name,
        string $estado,
        ?int $parentId = null,
    ): Event {
        return Event::query()->create([
            'name' => $name,
            'evento_padre_id' => $parentId ?? $root->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_by' => $admin->id,
            'is_active' => true,
            'estado' => $estado,
            'es_calificable' => true,
            'puntaje_maximo' => 1000,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
        ]);
    }

    private function attachSentEvidence(int $eventoId, int $organizacionId, int $userId): void
    {
        EventoEvidencia::query()->create([
            'evento_id' => $eventoId,
            'organizacion_id' => $organizacionId,
            'tipo' => 'link',
            'titulo' => 'Evidencia',
            'url' => 'https://example.com/evidencia-'.$eventoId,
            'subido_por' => $userId,
            'estado' => EventoEvidencia::ESTADO_ENVIADA,
        ]);
    }

    private function clubEnrollmentContext(string $suffix): array
    {
        $admin = $this->admin();
        $asociacion = $this->createOrg('Asociación '.$suffix, null, Organizacion::TIPO_ASOCIACION);
        $iglesia = $this->createOrg('Iglesia '.$suffix, $asociacion->id, Organizacion::TIPO_IGLESIA);
        $clubOrg = $this->createOrg('Club '.$suffix, $iglesia->id, Organizacion::TIPO_CLUB);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club '.$suffix,
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);
        $eventId = $this->postJson('/api/v1/events', [
            'name' => 'Evento '.$suffix,
            'starts_at' => now()->addMonth()->toDateTimeString(),
            'ends_at' => now()->addMonths(2)->toDateTimeString(),
            'organizacion_id' => $asociacion->id,
            'organizacion_ids' => [$asociacion->id],
            'estado' => 'publicado',
            'permite_inscripcion_club' => true,
            'requiere_pago' => false,
        ])->assertCreated()->json('data.id');

        $admin->forceFill(['active_organizacion_id' => $clubOrg->id])->save();
        $event = Event::query()->findOrFail($eventId);
        $persona = $this->personaInClub($clubOrg->id);

        return [$admin->fresh(), $event, $persona];
    }

    private function actAsPlatformJudge(User $admin): void
    {
        $admin->forceFill(['active_organizacion_id' => null])->save();
        $admin->clearPermissionCache();
        Sanctum::actingAs($admin->fresh());
    }

    private function actAsClubDirector(User $admin, int $organizacionId): void
    {
        $admin->forceFill(['active_organizacion_id' => $organizacionId])->save();
        $admin->clearPermissionCache();
        Sanctum::actingAs($admin->fresh());
    }

    private function directorUser(Organizacion $org, string $email): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Director',
            'apellido1' => 'Club',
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

    private function personaInClub(int $organizacionId): Persona
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => 'Integrante',
            'apellido1' => 'Club',
            'correo' => 'int'.uniqid().'@test.local',
        ]);
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $organizacionId,
            'estado' => true,
        ]);

        return $persona;
    }
}
