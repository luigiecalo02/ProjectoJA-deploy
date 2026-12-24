<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionComprobante;
use App\Modules\Events\Models\EventoInscripcionMovimiento;
use App\Modules\Events\Models\EventoInscripcionPersona;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Auth\Services\BrandedMailView;
use App\Modules\Events\Services\EventActivityMailService;
use App\Modules\Settings\Models\AppSetting;
use App\Modules\Settings\Models\CuentaBancaria;
use App\Modules\Shared\Models\StoredFile;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventActivityMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
        Mail::fake();
        $this->configureMail();
    }

    public function test_saving_evidence_and_score_reports_notification_emails(): void
    {
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Correo',
            'codigo' => 'CLBMAIL',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Correo',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee correo',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        $actividad = $this->postJson('/api/v1/events', [
            'name' => 'Actividad correo',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'is_active' => true,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'es_calificable' => true,
            'puntaje_maximo' => 100,
        ])->assertCreated()->json('data');

        $judge = $this->judgeUser($clubOrg, 'juez-correo@test.local');
        DB::table('evento_juez')->insert([
            'evento_id' => $actividad['id'],
            'user_id' => $judge->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $director = $this->clubDirector($clubOrg, 'dir-correo@test.local');
        Persona::query()->where('id', $director->persona_id)->update([
            'correo' => 'persona-correo@test.local',
        ]);
        $this->member($clubOrg, 'subdir-correo@test.local', 'subdirector', 'Subdirector');
        Sanctum::actingAs($director);

        $evidence = $this->postJson('/api/v1/events/'.$actividad['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/evidencia-club',
            'descripcion' => 'Video del club',
        ])->assertCreated()->json('data');

        $emails = collect($evidence['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-correo@test.local', $emails);
        $this->assertContains('juez-correo@test.local', $emails);
        $this->assertContains('respaldo-evidencias@test.local', $emails);
        $this->assertTrue(collect($evidence['notificaciones'])->every(fn ($row) => $row['enviado'] === true));

        Sanctum::actingAs($judge);
        $score = $this->postJson('/api/v1/events/'.$actividad['id'].'/calificaciones', [
            'organizacion_id' => $clubOrg->id,
            'puntaje_obtenido' => 88,
            'observaciones' => 'Buen trabajo',
        ])->assertCreated()->json('data');

        $scoreEmails = collect($score['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-correo@test.local', $scoreEmails);
        $this->assertNotContains('subdir-correo@test.local', $scoreEmails);
        $this->assertNotContains('persona-correo@test.local', $scoreEmails);
        $this->assertTrue(collect($score['notificaciones'])->every(fn ($row) => $row['enviado'] === true));

        $draftScore = $this->postJson('/api/v1/events/'.$actividad['id'].'/calificaciones', [
            'organizacion_id' => $clubOrg->id,
            'puntaje_obtenido' => 70,
            'observaciones' => 'Borrador del juez',
            'notificar' => false,
        ])->assertCreated()->json('data');
        $this->assertSame([], $draftScore['notificaciones'] ?? []);

        $preview = $this->getJson(
            '/api/v1/events/'.$actividad['id'].'/calificaciones/aviso-director?organizacion_id='.$clubOrg->id
        )->assertOk()->json('data');
        $previewEmails = collect($preview['destinos'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-correo@test.local', $previewEmails);
        $this->assertNotContains('subdir-correo@test.local', $previewEmails);
        $this->assertNotContains('persona-correo@test.local', $previewEmails);

        $notice = $this->postJson('/api/v1/events/'.$actividad['id'].'/calificaciones/aviso-director', [
            'organizacion_id' => $clubOrg->id,
            'observaciones' => 'Revisa el enlace antes de la premiación',
        ])->assertOk()->json('data');

        $noticeEmails = collect($notice['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-correo@test.local', $noticeEmails);
        $this->assertNotContains('subdir-correo@test.local', $noticeEmails);
        $this->assertNotContains('persona-correo@test.local', $noticeEmails);
        $this->assertEqualsCanonicalizing($previewEmails, $noticeEmails);
    }

    public function test_uploading_valor_comprobante_notifies_director_and_judge(): void
    {
        Storage::fake('public');
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Comprobante',
            'codigo' => 'CLBCOMP',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Comprobante',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee pago',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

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

        $actividad = $this->postJson('/api/v1/events', [
            'name' => 'Actividad con valor',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'is_active' => true,
            'requiere_pago' => true,
            'precio' => 50000,
            'cuenta_bancaria_ids' => [$cuenta->id],
        ])->assertCreated()->json('data');

        $judge = $this->judgeUser($clubOrg, 'juez-comprobante@test.local');
        DB::table('evento_juez')->insert([
            'evento_id' => $actividad['id'],
            'user_id' => $judge->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $director = $this->clubDirector($clubOrg, 'dir-comprobante@test.local');
        Sanctum::actingAs($director);

        $saved = $this->post("/api/v1/events/{$actividad['id']}/valor-comprobantes", [
            'valor' => 50000,
            'cuenta_bancaria_id' => $cuenta->id,
            'archivo' => UploadedFile::fake()->image('comprobante.jpg', 400, 400),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');

        $emails = collect($saved['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-comprobante@test.local', $emails);
        $this->assertContains('juez-comprobante@test.local', $emails);
        $this->assertNotContains('respaldo-evidencias@test.local', $emails);
        $this->assertTrue(collect($saved['notificaciones'])->every(fn ($row) => $row['enviado'] === true));

        $replaced = $this->post("/api/v1/events/valor-comprobantes/{$saved['id']}/reemplazo", [
            'valor' => 50000,
            'cuenta_bancaria_id' => $cuenta->id,
            'archivo' => UploadedFile::fake()->image('comprobante-2.jpg', 400, 400),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data');

        $replaceEmails = collect($replaced['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-comprobante@test.local', $replaceEmails);
        $this->assertContains('juez-comprobante@test.local', $replaceEmails);
        $this->assertTrue(collect($replaced['notificaciones'])->every(fn ($row) => $row['enviado'] === true));
    }

    public function test_draft_evidence_does_not_send_notification_emails(): void
    {
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Borrador',
            'codigo' => 'CLBDRAFT',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Borrador',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee borrador',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        $actividad = $this->postJson('/api/v1/events', [
            'name' => 'Actividad borrador',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'is_active' => true,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'es_calificable' => true,
            'puntaje_maximo' => 100,
        ])->assertCreated()->json('data');

        $director = $this->clubDirector($clubOrg, 'dir-borrador@test.local');
        Sanctum::actingAs($director);

        $evidence = $this->postJson('/api/v1/events/'.$actividad['id'].'/evidencias', [
            'tipo' => 'link',
            'url' => 'https://example.com/borrador',
            'estado' => 'borrador',
        ])->assertCreated()->json('data');

        $this->assertSame('borrador', $evidence['estado']);
        $this->assertSame([], $evidence['notificaciones'] ?? []);
    }

    public function test_evidence_mail_uses_event_banner_logo_and_app_links(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('events/mail/banner.jpg', 'banner');
        Storage::disk('public')->put('events/mail/logo.png', 'logo');

        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Banner',
            'codigo' => 'CLBBAN',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Banner',
            'tipos' => ['aventureros'],
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'MAYORDOMOS DEL REINO',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'tiene_subeventos' => true,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        Event::query()->whereKey($root['id'])->update([
            'banner_url' => 'events/mail/banner.jpg',
            'image_url' => 'events/mail/logo.png',
        ]);

        $actividad = $this->postJson('/api/v1/events', [
            'name' => 'Marcha de color',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'evento_padre_id' => $root['id'],
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'is_active' => true,
            'requiere_evidencia' => true,
            'tipos_evidencia' => ['link'],
            'es_calificable' => true,
            'puntaje_maximo' => 100,
        ])->assertCreated()->json('data');

        $event = Event::query()->findOrFail($actividad['id']);
        $layout = app(BrandedMailView::class)->eventLayout($event);

        $this->assertSame('MAYORDOMOS DEL REINO', $layout['line2']);
        $this->assertSame('Marcha de color', $layout['subtitle']);
        $this->assertSame('', $layout['line1']);
        $this->assertSame(Storage::disk('public')->path('events/mail/banner.jpg'), $layout['heroPath']);
        $this->assertSame(Storage::disk('public')->path('events/mail/logo.png'), $layout['logoPath']);
        $this->assertNull($layout['patternPath']);

        $mail = app(EventActivityMailService::class);
        $participateMethod = new \ReflectionMethod($mail, 'participateUrl');
        $judgeMethod = new \ReflectionMethod($mail, 'judgeUrl');
        $participate = $participateMethod->invoke($mail, $event);
        $judge = $judgeMethod->invoke($mail, $event, (int) $clubOrg->id);
        $front = rtrim((string) config('app.frontend_url'), '/');

        $this->assertSame(
            $front.'/events/'.$root['id'].'/participate?subevento_id='.$actividad['id'],
            $participate,
        );
        $this->assertSame(
            $front.'/events/'.$root['id'].'/judge?subevento_id='.$actividad['id'].'&organizacion_id='.$clubOrg->id,
            $judge,
        );

        $boxMethod = new \ReflectionMethod($mail, 'extraBoxHtml');
        $evidenceBox = $boxMethod->invoke(
            $mail,
            'https://example.com/evidencia-club',
            'Video del club',
            'Enlace de la evidencia',
            'Comentario',
        );
        $this->assertStringContainsString('https://example.com/evidencia-club', $evidenceBox);
        $this->assertStringContainsString('Video del club', $evidenceBox);

        $obsBox = $boxMethod->invoke($mail, null, 'Revisa el enlace', '', 'Observación del juez');
        $this->assertStringContainsString('Revisa el enlace', $obsBox);
        $this->assertStringContainsString('Observación del juez', $obsBox);

        $receiptBox = $boxMethod->invoke(
            $mail,
            'https://example.com/comprobante.pdf',
            'Cuenta iglesia · 123456789',
            'Comprobante',
            'Cuenta consignada',
        );
        $this->assertStringContainsString('https://example.com/comprobante.pdf', $receiptBox);
        $this->assertStringContainsString('Cuenta consignada', $receiptBox);
        $this->assertStringContainsString('123456789', $receiptBox);

        $html = view('emails.branded-panel', [
            ...$layout,
            'title' => 'Evidencia registrada',
            'userName' => 'Juez Correo',
            'intro' => 'Hay una evidencia nueva.',
            'extraHtml' => $evidenceBox,
            'buttonLabel' => 'Ingresar calificación',
            'url' => $judge,
            'after' => 'Entra al panel de juez.',
            'message' => new class
            {
                public function embed(string $path): string
                {
                    return 'cid:'.basename($path);
                }
            },
        ])->render();

        $this->assertStringContainsString('MAYORDOMOS DEL REINO', $html);
        $this->assertStringContainsString('Ingresar calificación', $html);
        $this->assertStringContainsString('/judge?subevento_id='.$actividad['id'], $html);
        $this->assertStringContainsString('https://example.com/evidencia-club', $html);
        $this->assertStringContainsString('Video del club', $html);
        $this->assertStringNotContainsString('Unidos para', $html);

        $subjectMethod = new \ReflectionMethod($mail, 'clubActivitySubject');
        $this->assertSame(
            'MAYORDOMOS DEL REINO-Evidencias-Club Banner',
            $subjectMethod->invoke($mail, $event, 'Evidencias', 'Club Banner'),
        );
        $this->assertSame(
            'MAYORDOMOS DEL REINO-Inscripcion-Club Banner',
            $subjectMethod->invoke($mail, Event::query()->findOrFail($root['id']), 'Inscripcion', 'Club Banner'),
        );
    }

    public function test_inscription_notifies_assigned_coordinator(): void
    {
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Coordinador Correo',
            'codigo' => 'CLBCOORD',
            'estado' => true,
        ]);
        $coordinator = $this->member($clubOrg, 'coord-correo@test.local', 'coordinador', 'Coord');
        $director = $this->clubDirector($clubOrg, 'dir-inscripcion@test.local');

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Evento coordinador correo',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
            'coordinador_ids' => [$coordinator->id],
        ])->assertCreated()->json('data');

        $event = Event::query()->findOrFail($root['id']);
        $inscripcion = EventoInscripcion::query()->create([
            'evento_id' => $event->id,
            'tipo' => EventoInscripcion::TIPO_CLUB,
            'organizacion_id' => $clubOrg->id,
            'estado' => EventoInscripcion::ESTADO_PENDIENTE_REVISION,
            'total_declarado' => 0,
        ]);

        EventoInscripcionMovimiento::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'numero' => 1,
            'tipo' => EventoInscripcionMovimiento::TIPO_INICIAL,
            'total_anterior' => 0,
            'total_nuevo' => 170000,
            'valor_diferencia' => 170000,
            'snapshot' => ['total' => 170000, 'participantes' => []],
            'cambios' => [
                'resumen' => [
                    'filas' => [[
                        'nombre' => 'Isaac Zabaleta',
                        'tipo' => 'miembro',
                        'valor_inscripcion' => 74000,
                        'valor_seguro' => 11000,
                        'servicios' => 0,
                        'total' => 85000,
                        'cambio' => 'nuevo',
                    ]],
                    'total' => 85000,
                ],
            ],
        ]);
        $file = StoredFile::query()->create([
            'name' => 'abono-ric.jpg',
            'path' => 'comprobantes/abono-ric.jpg',
            'size' => 1200,
            'mime_type' => 'image/jpeg',
        ]);
        $comprobante = EventoInscripcionComprobante::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'file_id' => $file->id,
            'valor' => 170000,
            'estado' => EventoInscripcionComprobante::ESTADO_PENDIENTE,
        ]);

        $mail = app(EventActivityMailService::class);
        $result = $mail->notifyInscripcionSaved(null, $event, $inscripcion, $comprobante);

        $roles = collect($result)->pluck('rol')->sort()->values()->all();
        $this->assertSame(['director', 'encargado'], $roles);
        $this->assertTrue(collect($result)->contains(
            fn (array $row) => $row['rol'] === 'encargado'
                && $row['email'] === 'coord-correo@test.local'
                && $row['enviado'] === true
        ));
        $this->assertTrue(collect($result)->contains(
            fn (array $row) => $row['rol'] === 'director'
                && $row['email'] === 'dir-inscripcion@test.local'
                && $row['enviado'] === true
        ));
        $this->assertFalse(collect($result)->contains(fn (array $row) => in_array($row['rol'], ['respaldo', 'supervisor', 'coordinador', 'inscrito'], true)));

        $subjectMethod = new \ReflectionMethod($mail, 'clubActivitySubject');
        $this->assertSame(
            'Evento coordinador correo-Inscripcion-Club Coordinador Correo',
            $subjectMethod->invoke($mail, $event, 'Inscripcion', 'Club Coordinador Correo'),
        );

        $boxMethod = new \ReflectionMethod($mail, 'inscripcionAbonoExtraHtml');
        $abonoHtml = $boxMethod->invoke($mail, $inscripcion->fresh(), $comprobante);
        $this->assertStringContainsString('Pago', $abonoHtml);
        $this->assertStringContainsString('Abono del comprobante', $abonoHtml);
        $this->assertStringContainsString('Isaac Zabaleta', $abonoHtml);
        $this->assertStringContainsString('Participante', $abonoHtml);
        $this->assertStringContainsString('Valor inscripción', $abonoHtml);
        $this->assertStringContainsString('Seguro', $abonoHtml);
        $this->assertStringContainsString('Servicios del evento', $abonoHtml);
        $this->assertStringContainsString('Valor nuevo a pagar', $abonoHtml);
        $this->assertStringContainsString('Miembro', $abonoHtml);
        $this->assertStringContainsString('Nuevo', $abonoHtml);
        $this->assertStringContainsString('$ 74.000', $abonoHtml);
        $this->assertStringContainsString('$ 85.000', $abonoHtml);

        Sanctum::actingAs($director);
        $previewEmails = collect(
            $this->getJson('/api/v1/events/'.$root['id'].'/enroll/aviso-destinos')
                ->assertOk()
                ->json('data.destinos'),
        )->pluck('email')->all();
        $this->assertContains('dir-inscripcion@test.local', $previewEmails);
        $this->assertContains('coord-correo@test.local', $previewEmails);
    }

    public function test_approving_inscription_notifies_encargado_and_director_with_lot_turn(): void
    {
        $clubOrg = Organizacion::query()->create([
            'tipo_organizacion_id' => Organizacion::TIPO_CLUB,
            'nombre' => 'Club Aprobación Correo',
            'codigo' => 'CLBAPROB',
            'estado' => true,
        ]);
        Club::query()->create([
            'organizacion_id' => $clubOrg->id,
            'nombre' => 'Club Aprobación Correo',
            'tipos' => ['conquistadores'],
            'is_active' => true,
        ]);
        $director = $this->clubDirector($clubOrg, 'dir-aprobacion@test.local');
        $encargado = $this->member($clubOrg, 'encargado-insc@test.local', 'subdirector', 'Encargado');

        Sanctum::actingAs($this->admin());
        $root = $this->postJson('/api/v1/events', [
            'name' => 'Camporee aprobación correo',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'ends_at' => now()->addDays(8)->toDateTimeString(),
            'organizacion_id' => $clubOrg->id,
            'estado' => Event::ESTADO_PUBLICADO,
            'permite_inscripcion_club' => true,
        ])->assertCreated()->json('data');

        $inscripcion = EventoInscripcion::query()->create([
            'evento_id' => $root['id'],
            'tipo' => EventoInscripcion::TIPO_CLUB,
            'organizacion_id' => $clubOrg->id,
            'estado' => EventoInscripcion::ESTADO_PENDIENTE_REVISION,
            'total_declarado' => 0,
            'inscrito_por' => $encargado->id,
        ]);
        EventoInscripcionPersona::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'tipo' => EventoInscripcionPersona::TIPO_DIRECTIVA,
            'cargo_directiva' => EventoInscripcionPersona::CARGO_DIRECTOR,
            'nombre_snapshot' => 'Luis Guillermo Castro Lora',
            'identificacion_snapshot' => '1143354429',
            'valor_inscripcion' => 0,
            'valor_seguro' => 0,
            'estado' => EventoInscripcionPersona::ESTADO_CONFIRMADA,
        ]);

        $shown = $this->getJson('/api/v1/evento-inscripciones/'.$inscripcion->id)->assertOk()->json('data');
        $this->assertTrue(collect($shown['directores'] ?? [])->contains(
            fn (array $row) => $row['email'] === 'dir-aprobacion@test.local',
        ));
        $previewEmails = collect($shown['aviso_destinos'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-aprobacion@test.local', $previewEmails);
        $this->assertContains('encargado-insc@test.local', $previewEmails);

        $payload = $this->patchJson('/api/v1/evento-inscripciones/'.$inscripcion->id.'/revision', [
            'estado' => EventoInscripcion::ESTADO_APROBADA,
        ])->assertOk()->json('data');

        $emails = collect($payload['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('encargado-insc@test.local', $emails);
        $this->assertContains('dir-aprobacion@test.local', $emails);
        $this->assertTrue(collect($payload['notificaciones'])->contains(
            fn (array $row) => $row['rol'] === 'encargado'
                && $row['email'] === 'encargado-insc@test.local'
                && $row['enviado'] === true
        ));
        $this->assertTrue(collect($payload['notificaciones'])->contains(
            fn (array $row) => $row['rol'] === 'director'
                && $row['email'] === 'dir-aprobacion@test.local'
                && $row['enviado'] === true
        ));
        $this->assertTrue(collect($payload['notificaciones'])->every(fn (array $row) => $row['enviado'] === true));

        $tableMethod = new \ReflectionMethod(EventActivityMailService::class, 'inscripcionPersonasTableHtml');
        $tableHtml = $tableMethod->invoke(app(EventActivityMailService::class), $inscripcion->fresh());
        $this->assertStringContainsString('Participantes inscritos', $tableHtml);
        $this->assertStringContainsString('Persona', $tableHtml);
        $this->assertStringContainsString('Valor inscripción', $tableHtml);
        $this->assertStringContainsString('Luis Guillermo Castro Lora', $tableHtml);
        $this->assertStringContainsString('1143354429', $tableHtml);
        $this->assertStringContainsString('Directiva', $tableHtml);
        $this->assertStringContainsString('Director', $tableHtml);
        $this->assertStringContainsString('Sin asignar', $tableHtml);
        $this->assertStringContainsString('Sin adicionales', $tableHtml);
        $this->assertStringContainsString('Total', $tableHtml);

        $repeat = $this->patchJson('/api/v1/evento-inscripciones/'.$inscripcion->id.'/revision', [
            'estado' => EventoInscripcion::ESTADO_APROBADA,
        ])->assertOk()->json('data');
        $this->assertSame([], $repeat['notificaciones'] ?? []);
        $this->assertSame('dir-aprobacion@test.local', $director->email);
    }

    private function configureMail(): void
    {
        $settings = AppSetting::platform();
        $settings->mail = [
            'host' => 'smtp.test.local',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailer',
            'password' => Crypt::encryptString('secret'),
            'from_address' => 'noreply@test.local',
            'from_name' => 'ProjectJA',
            'backup_address' => 'respaldo-evidencias@test.local',
        ];
        $settings->save();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'mail-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    private function clubDirector(Organizacion $org, string $email): User
    {
        return $this->member($org, $email, 'director', 'Director');
    }

    private function judgeUser(Organizacion $org, string $email): User
    {
        return $this->member($org, $email, 'juez', 'Juez');
    }

    private function member(Organizacion $org, string $email, string $roleName, string $nombre): User
    {
        $persona = Persona::query()->create([
            'tipo_identificacion' => 'CC',
            'identificacion' => 'ID'.random_int(100000, 999999).uniqid(),
            'nombre1' => $nombre,
            'apellido1' => 'Correo',
            'correo' => $email,
        ]);
        $membership = PersonaOrganizacion::query()->create([
            'persona_id' => $persona->id,
            'organizacion_id' => $org->id,
            'fecha_inicio' => now()->toDateString(),
            'estado' => true,
        ]);
        $roleId = (int) Role::query()->where('name', $roleName)->value('id');
        PersonaOrganizacionRol::query()->create([
            'persona_organizacion_id' => $membership->id,
            'rol_id' => $roleId,
        ]);

        $user = User::factory()->create([
            'email' => $email,
            'persona_id' => $persona->id,
            'name' => $nombre.' Correo',
        ]);
        $user->forceFill([
            'active_organizacion_id' => $org->id,
            'active_rol_id' => $roleId,
        ])->save();
        $user->clearPermissionCache();

        return $user->fresh();
    }
}
