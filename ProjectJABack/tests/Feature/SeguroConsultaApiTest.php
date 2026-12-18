<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Seguro;
use App\Modules\Events\Models\TipoSeguro;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeguroConsultaApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_lists_people_with_insurance_without_search_term(): void
    {
        Sanctum::actingAs($this->admin());
        $tipoId = (int) TipoSeguro::query()->value('id');
        $insured = $this->persona('Sandra', 'Camargo', '369852');
        $this->persona('Ana', 'Sinseguro', '111111');

        Seguro::query()->create([
            'persona_id' => $insured->id,
            'tipo_seguro_id' => $tipoId,
            'valor' => 0,
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addYear()->toDateString(),
            'estado' => Seguro::ESTADO_ACTIVO,
        ]);

        $response = $this->getJson('/api/v1/events/seguros/consulta?per_page=20')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('persona_id');
        $this->assertTrue($ids->contains($insured->id));
        $this->assertFalse($ids->contains(
            Persona::query()->where('identificacion', '111111')->value('id'),
        ));
        $this->assertSame(1, $response->json('pagination.total'));
    }

    public function test_search_still_finds_people_without_insurance(): void
    {
        Sanctum::actingAs($this->admin());
        $this->persona('Ana', 'Sinseguro', '111111');

        $this->getJson('/api/v1/events/seguros/consulta?q=Sinseguro')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.identificacion', '111111')
            ->assertJsonPath('data.0.vigente', false);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'seguros-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }

    private function persona(string $nombre, string $apellido, string $identificacion): Persona
    {
        return Persona::query()->create([
            'tipo_identificacion' => 'TI',
            'identificacion' => $identificacion,
            'nombre1' => $nombre,
            'apellido1' => $apellido,
        ]);
    }
}
