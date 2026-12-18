<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Excel\ClubOfficialRosterCatalog;
use App\Modules\Clubs\Excel\ClubOfficialRosterWorkbook;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionPersona;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClubOfficialRosterApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
    }

    public function test_downloads_official_club_roster_excel(): void
    {
        [$admin, $event] = $this->clubEnrollmentContext('excel-dl');

        $response = $this->get('/api/v1/events/'.$event->id.'/listado-oficial');

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml.sheet',
            (string) $response->headers->get('content-type'),
        );
        $this->assertGreaterThan(1000, strlen($response->getContent()));
        $shared = $this->xlsxSharedStrings($response->getContent());
        $this->assertStringContainsString(ClubOfficialRosterCatalog::TITLE, $shared);
        $this->assertStringContainsString('Subdirector', $shared);
        $this->assertStringContainsString('Descuento', $shared);
        $this->assertStringContainsString('TOTAL INSCRIPCIÓN', $shared);
        $this->assertStringContainsString('SEGURO', $shared);
        $this->assertStringContainsString('TOTAL', $shared);
    }

    public function test_imports_official_club_roster_excel(): void
    {
        [$admin, $event, $clubOrg] = $this->clubEnrollmentContext('excel-imp');
        $path = $this->writeWorkbook([[
            'nombre1' => 'Ana',
            'nombre2' => 'María',
            'apellido1' => 'Pérez',
            'apellido2' => 'Gómez',
            'tipo_identificacion' => 'TI',
            'identificacion' => '1098765432',
            'fecha_nacimiento' => '2014-05-20',
            'rol' => 'Economía',
            'discapacidad' => false,
            'tipo_sangre' => 'O',
            'rh' => '+',
            'inscripcion' => true,
            'seguro' => true,
        ]], $event, $clubOrg);

        $response = $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($path, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.unchanged', 0)
            ->assertJsonPath('data.conflicts', [])
            ->assertJsonPath('data.miembros.0.identificacion', '1098765432')
            ->assertJsonPath('data.miembros.0.cargo_directiva', 'tesorero')
            ->assertJsonPath('data.miembros.0.descuento_codigo', 'economia')
            ->assertJsonPath('data.miembros.0.inscripcion', true);

        $persona = Persona::query()->where('identificacion', '1098765432')->first();
        $this->assertNotNull($persona);
        $this->assertSame('O', $persona->tipo_sangre);
        $this->assertSame('+', $persona->rh);
        $this->assertTrue(
            PersonaOrganizacion::query()
                ->where('persona_id', $persona->id)
                ->where('organizacion_id', $clubOrg->id)
                ->where('estado', true)
                ->exists()
        );
        @unlink($path);
    }

    public function test_updates_existing_club_member_and_counts_unchanged(): void
    {
        [$admin, $event, $clubOrg] = $this->clubEnrollmentContext('excel-upd');
        $persona = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '555111',
            'nombre1' => 'Luis',
            'apellido1' => 'Mora',
            'tipo_sangre' => 'A',
            'rh' => '+',
        ]);

        $updatePath = $this->writeWorkbook([[
            'persona_id' => $persona->id,
            'nombre1' => 'Luis',
            'apellido1' => 'Mora',
            'apellido2' => 'Ríos',
            'tipo_identificacion' => 'CC',
            'identificacion' => '555111',
            'fecha_nacimiento' => '2010-01-15',
            'tipo_sangre' => 'O',
            'rh' => '-',
            'inscripcion' => true,
        ]], $event, $clubOrg);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($updatePath, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.unchanged', 0);
        @unlink($updatePath);

        $persona->refresh();
        $this->assertSame('Ríos', $persona->apellido2);
        $this->assertSame('O', $persona->tipo_sangre);
        $this->assertSame('-', $persona->rh);

        $samePath = $this->writeWorkbook([[
            'persona_id' => $persona->id,
            'nombre1' => 'Luis',
            'apellido1' => 'Mora',
            'apellido2' => 'Ríos',
            'tipo_identificacion' => 'CC',
            'identificacion' => '555111',
            'fecha_nacimiento' => '2010-01-15',
            'tipo_sangre' => 'O',
            'rh' => '-',
        ]], $event, $clubOrg);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($samePath, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.unchanged', 1);
        @unlink($samePath);
    }

    public function test_notifies_when_document_belongs_to_another_organization(): void
    {
        [$admin, $event, $clubOrg] = $this->clubEnrollmentContext('excel-oth');
        $iglesia = Organizacion::query()->find($clubOrg->organizacion_padre_id);
        $otherClub = $this->createOrg('Club ajeno excel-oth', $iglesia?->id, Organizacion::TIPO_CLUB);
        $foreign = $this->createPersonaInOrg($otherClub, [
            'identificacion' => '888777',
            'nombre1' => 'Carla',
            'apellido1' => 'Nieto',
        ]);

        $path = $this->writeWorkbook([[
            'nombre1' => 'Carla',
            'apellido1' => 'Cambiada',
            'tipo_identificacion' => 'CC',
            'identificacion' => '888777',
            'inscripcion' => true,
        ]], $event, $clubOrg);

        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($path, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.unchanged', 0)
            ->assertJsonPath('data.miembros', [])
            ->assertJsonPath('data.conflicts.0.identificacion', '888777');

        $foreign->refresh();
        $this->assertSame('Nieto', $foreign->apellido1);
        $this->assertFalse(
            PersonaOrganizacion::query()
                ->where('persona_id', $foreign->id)
                ->where('organizacion_id', $clubOrg->id)
                ->exists()
        );
        @unlink($path);
    }

    public function test_export_omits_people_in_pending_or_approved_movement(): void
    {
        [$admin, $event, $clubOrg] = $this->clubEnrollmentContext('excel-omit');
        $pendiente = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '1001',
            'nombre1' => 'Nora',
            'apellido1' => 'Pendiente',
        ]);
        $aprobada = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '1002',
            'nombre1' => 'Vera',
            'apellido1' => 'Aprobada',
        ]);
        $rechazada = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '1003',
            'nombre1' => 'Lina',
            'apellido1' => 'Rechazada',
        ]);
        $libre = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '1004',
            'nombre1' => 'Sara',
            'apellido1' => 'Libre',
        ]);
        $cancelada = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '1005',
            'nombre1' => 'Iris',
            'apellido1' => 'Cancelada',
        ]);

        $this->attachToInscription($event, $clubOrg, $admin, $pendiente, EventoInscripcion::ESTADO_PENDIENTE_REVISION);
        $this->attachToInscription($event, $clubOrg, $admin, $aprobada, EventoInscripcion::ESTADO_APROBADA);
        $this->attachToInscription($event, $clubOrg, $admin, $rechazada, EventoInscripcion::ESTADO_NO_APROBADA);
        $this->attachToInscription($event, $clubOrg, $admin, $cancelada, EventoInscripcion::ESTADO_APROBADA, EventoInscripcionPersona::ESTADO_CANCELADA);

        $response = $this->get('/api/v1/events/'.$event->id.'/listado-oficial');
        $response->assertOk();
        $shared = $this->xlsxSharedStrings($response->getContent());

        $this->assertStringNotContainsString('Pendiente', $shared);
        $this->assertStringNotContainsString('Aprobada', $shared);
        $this->assertStringContainsString('Rechazada', $shared);
        $this->assertStringContainsString('Libre', $shared);
        $this->assertStringContainsString('Cancelada', $shared);
    }

    public function test_new_document_on_existing_row_creates_another_member(): void
    {
        [$admin, $event, $clubOrg] = $this->clubEnrollmentContext('excel-id');
        $persona = $this->createPersonaInOrg($clubOrg, [
            'identificacion' => '111222',
            'nombre1' => 'Sofía',
            'apellido1' => 'Leal',
        ]);

        $path = $this->writeWorkbook([[
            'persona_id' => $persona->id,
            'nombre1' => 'Laura',
            'apellido1' => 'Nueva',
            'tipo_identificacion' => 'TI',
            'identificacion' => '333444',
            'fecha_nacimiento' => '2010-01-15',
            'tipo_sangre' => 'O',
            'rh' => '+',
        ]], $event, $clubOrg);

        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($path, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.miembros.0.identificacion', '333444');

        $persona->refresh();
        $this->assertSame('111222', $persona->identificacion);
        $this->assertSame('Sofía', $persona->nombre1);
        $created = Persona::query()->where('identificacion', '333444')->first();
        $this->assertNotNull($created);
        $this->assertNotSame($persona->id, $created->id);
        $this->assertTrue(
            PersonaOrganizacion::query()
                ->where('persona_id', $created->id)
                ->where('organizacion_id', $clubOrg->id)
                ->where('estado', true)
                ->exists()
        );
        @unlink($path);
    }

    public function test_rejects_template_from_another_event_or_club(): void
    {
        [, $event, $clubOrg] = $this->clubEnrollmentContext('excel-tpl');
        $row = [
            'nombre1' => 'Nora',
            'apellido1' => 'Gil',
            'tipo_identificacion' => 'CC',
            'identificacion' => '444555',
        ];

        $wrongEvent = $this->writeWorkbook([$row], $event, $clubOrg, [
            'evento_id' => (int) $event->id + 900,
            'evento' => 'Campamento ajeno',
        ]);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($wrongEvent, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.archivo.0', 'Esta plantilla es de Campamento ajeno. Descarga y sube la plantilla de este evento.');
        @unlink($wrongEvent);

        $wrongClub = $this->writeWorkbook([$row], $event, $clubOrg, [
            'organizacion_id' => (int) $clubOrg->id + 900,
            'club' => 'Club ajeno',
        ]);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($wrongClub, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.archivo.0', 'Esta plantilla es del club Club ajeno. Descarga y sube la plantilla de tu organización.');
        @unlink($wrongClub);

        $missing = $this->writeWorkbook([$row], $event, $clubOrg, [
            'evento_id' => 0,
            'organizacion_id' => 0,
        ]);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($missing, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.archivo.0', 'El archivo no es la plantilla oficial de este evento. Descárgala aquí y vuelve a subirla.');
        @unlink($missing);
    }

    public function test_matches_existing_member_by_identificacion_regardless_of_document_type(): void
    {
        [, $event, $clubOrg] = $this->clubEnrollmentContext('excel-tipo');
        $persona = $this->createPersonaInOrg($clubOrg, [
            'tipo_identificacion' => 'CC',
            'identificacion' => '3123124',
            'nombre1' => 'Pedro',
            'apellido1' => 'Soto',
        ]);

        $path = $this->writeWorkbook([[
            'nombre1' => 'Pedro',
            'apellido1' => 'Soto',
            'apellido2' => 'Díaz',
            'tipo_identificacion' => 'TI',
            'identificacion' => '3123124',
            'fecha_nacimiento' => '2010-01-15',
            'tipo_sangre' => 'O',
            'rh' => '+',
        ]], $event, $clubOrg);

        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($path, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.errors', []);

        $persona->refresh();
        $this->assertSame('TI', $persona->tipo_identificacion);
        $this->assertSame('Díaz', $persona->apellido2);
        $this->assertSame(1, Persona::query()->where('identificacion', '3123124')->count());
        @unlink($path);
    }

    public function test_duplicate_identificacion_in_other_org_or_file_is_explained(): void
    {
        [, $event, $clubOrg] = $this->clubEnrollmentContext('excel-dup');
        $iglesia = Organizacion::query()->find($clubOrg->organizacion_padre_id);
        $otherClub = $this->createOrg('Club otro excel-dup', $iglesia?->id, Organizacion::TIPO_CLUB);
        $this->createPersonaInOrg($otherClub, [
            'tipo_identificacion' => 'CC',
            'identificacion' => '3123124',
            'nombre1' => 'Marta',
            'apellido1' => 'Ruiz',
        ]);

        $foreignPath = $this->writeWorkbook([[
            'nombre1' => 'Marta',
            'apellido1' => 'Nueva',
            'tipo_identificacion' => 'TI',
            'identificacion' => '3123124',
        ]], $event, $clubOrg);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($foreignPath, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.conflicts.0.identificacion', '3123124');
        @unlink($foreignPath);

        $repeated = $this->writeWorkbook([
            [
                'nombre1' => 'Uno',
                'apellido1' => 'A',
                'tipo_identificacion' => 'CC',
                'identificacion' => '777888',
            ],
            [
                'nombre1' => 'Dos',
                'apellido1' => 'B',
                'tipo_identificacion' => 'TI',
                'identificacion' => '777888',
            ],
        ], $event, $clubOrg);
        $this->post('/api/v1/events/'.$event->id.'/listado-oficial', [
            'archivo' => new UploadedFile($repeated, 'listado.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.errors.0.message', 'El documento 777888 está repetido en la plantilla (fila 9).');
        @unlink($repeated);
    }

    /**
     * @return array{0: User, 1: Event, 2: Organizacion}
     */
    private function clubEnrollmentContext(string $suffix): array
    {
        $admin = User::factory()->create(['email' => 'roster-'.$suffix.'@test.local']);
        $admin->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $admin->clearPermissionCache();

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
        $admin->clearPermissionCache();
        Sanctum::actingAs($admin->fresh());

        return [$admin->fresh(), Event::query()->findOrFail($eventId), $clubOrg];
    }

    private function attachToInscription(
        Event $event,
        Organizacion $org,
        User $actor,
        Persona $persona,
        string $estadoInscripcion,
        string $estadoPersona = EventoInscripcionPersona::ESTADO_PENDIENTE,
    ): void {
        $inscripcion = EventoInscripcion::query()->create([
            'evento_id' => $event->id,
            'tipo' => EventoInscripcion::TIPO_CLUB,
            'organizacion_id' => $org->id,
            'estado' => $estadoInscripcion,
            'total_declarado' => 0,
            'inscrito_por' => $actor->id,
        ]);
        EventoInscripcionPersona::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'persona_id' => $persona->id,
            'tipo' => EventoInscripcionPersona::TIPO_MIEMBRO,
            'referencia_cliente' => 'persona:'.$persona->id,
            'nombre_snapshot' => $persona->nombre1.' '.$persona->apellido1,
            'identificacion_snapshot' => $persona->identificacion,
            'estado' => $estadoPersona,
        ]);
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

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function createPersonaInOrg(Organizacion $org, array $attrs): Persona
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => $attrs['tipo_identificacion'] ?? 'CC',
            'identificacion' => $attrs['identificacion'],
            'nombre1' => $attrs['nombre1'],
            'nombre2' => $attrs['nombre2'] ?? null,
            'apellido1' => $attrs['apellido1'],
            'apellido2' => $attrs['apellido2'] ?? null,
            'fecha_nacimiento' => $attrs['fecha_nacimiento'] ?? '2010-01-15',
            'discapacidad' => (bool) ($attrs['discapacidad'] ?? false),
            'tipo_sangre' => $attrs['tipo_sangre'] ?? 'O',
            'rh' => $attrs['rh'] ?? '+',
        ]);
        PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'estado' => true,
            'fecha_inicio' => now()->toDateString(),
        ]);

        return $persona;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $origin
     */
    private function writeWorkbook(array $rows, Event $event, Organizacion $org, array $origin = []): string
    {
        $contents = app(ClubOfficialRosterWorkbook::class)->build([
            'club' => $origin['club'] ?? $org->nombre,
            'distrito' => 'Distrito',
            'iglesia' => 'Iglesia',
            'anio' => '2026',
            'tipo_club' => 'Conquistadores (CQ)',
            'evento' => $origin['evento'] ?? $event->name,
            'evento_id' => array_key_exists('evento_id', $origin) ? $origin['evento_id'] : $event->id,
            'organizacion_id' => array_key_exists('organizacion_id', $origin) ? $origin['organizacion_id'] : $org->id,
            'precio_inscripcion' => 100000,
            'precio_directiva' => 80000,
            'seguro_valor' => 25000,
            'descuentos' => Event::defaultDescuentosDirectiva(),
        ], $rows);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'listado-oficial-'.uniqid().'.xlsx';
        file_put_contents($path, $contents);

        return $path;
    }

    private function xlsxSharedStrings(string $binary): string
    {
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'listado-read-'.uniqid().'.xlsx';
        file_put_contents($tmp, $binary);
        $zip = new \ZipArchive;
        $zip->open($tmp);
        $xml = (string) $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        @unlink($tmp);

        return html_entity_decode(strip_tags($xml));
    }
}
