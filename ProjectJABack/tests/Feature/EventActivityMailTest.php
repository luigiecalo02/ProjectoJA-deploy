<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Models\PersonaOrganizacionRol;
use App\Modules\Settings\Models\AppSetting;
use App\Modules\Users\Models\Role;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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
        $this->assertTrue(collect($score['notificaciones'])->every(fn ($row) => $row['enviado'] === true));

        $notice = $this->postJson('/api/v1/events/'.$actividad['id'].'/calificaciones/aviso-director', [
            'organizacion_id' => $clubOrg->id,
            'observaciones' => 'Revisa el enlace antes de la premiación',
        ])->assertOk()->json('data');

        $noticeEmails = collect($notice['notificaciones'] ?? [])->pluck('email')->all();
        $this->assertContains('dir-correo@test.local', $noticeEmails);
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
