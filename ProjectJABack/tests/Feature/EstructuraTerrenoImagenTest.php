<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Terrains\Models\EstructuraTerreno;
use App\Modules\Terrains\Models\EventoEstructura;
use App\Modules\Terrains\Models\EventoTerreno;
use App\Modules\Terrains\Models\Terreno;
use Database\Seeders\OrganizacionCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EstructuraTerrenoImagenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(OrganizacionCatalogSeeder::class);
        Storage::fake('public');
    }

    public function test_admin_can_upload_fit_and_remove_structure_image(): void
    {
        Sanctum::actingAs($this->admin());

        $terreno = Terreno::query()->create([
            'nombre' => 'Campamento norte',
            'geometria' => [
                'type' => 'Polygon',
                'coordinates' => [[[-74.07, 4.71], [-74.06, 4.71], [-74.06, 4.70], [-74.07, 4.70], [-74.07, 4.71]]],
            ],
        ]);
        $estructura = EstructuraTerreno::query()->create([
            'terreno_id' => $terreno->id,
            'nombre' => 'Cancha de Futbol',
            'tipo' => 'escenario',
            'geometria' => [
                'type' => 'Polygon',
                'coordinates' => [[[-74.069, 4.709], [-74.068, 4.709], [-74.068, 4.708], [-74.069, 4.708], [-74.069, 4.709]]],
            ],
            'color' => '#6d4c41',
        ]);

        $upload = $this->post("/api/v1/estructuras-terreno/{$estructura->id}/imagen", [
            'imagen' => UploadedFile::fake()->image('cancha.jpg', 640, 360),
        ]);
        $upload->assertOk()
            ->assertJsonPath('data.imagen_fit.x', 50)
            ->assertJsonPath('data.imagen_fit.zoom', 1);
        $this->assertNotEmpty($upload->json('data.imagen'));
        $this->assertStringContainsString('/api/v1/files/', (string) $upload->json('data.imagen'));

        $this->putJson("/api/v1/estructuras-terreno/{$estructura->id}", [
            'imagen_fit' => ['x' => 32.5, 'y' => 61, 'zoom' => 1.4, 'rotation' => 18],
        ])
            ->assertOk()
            ->assertJsonPath('data.imagen_fit.x', 32.5)
            ->assertJsonPath('data.imagen_fit.y', 61)
            ->assertJsonPath('data.imagen_fit.zoom', 1.4)
            ->assertJsonPath('data.imagen_fit.rotation', 18);

        $this->getJson("/api/v1/terrenos/{$terreno->id}")
            ->assertOk()
            ->assertJsonPath('data.estructuras.0.imagen_fit.rotation', 18);

        $this->deleteJson("/api/v1/estructuras-terreno/{$estructura->id}/imagen")
            ->assertOk()
            ->assertJsonPath('data.imagen', null)
            ->assertJsonPath('data.imagen_fit', null);
    }

    public function test_admin_can_remove_terreno_reference_image(): void
    {
        Sanctum::actingAs($this->admin());

        $terreno = Terreno::query()->create([
            'nombre' => 'Campamento norte',
            'imagen_referencia' => 'https://example.test/storage/terrenos/1/ref.png',
        ]);

        $this->deleteJson("/api/v1/terrenos/{$terreno->id}/imagen")
            ->assertOk()
            ->assertJsonPath('data.imagen_referencia', null);
    }

    public function test_distribucion_payload_uses_live_structure_image(): void
    {
        Sanctum::actingAs($this->admin());

        $terreno = Terreno::query()->create(['nombre' => 'Campamento norte']);
        $estructura = EstructuraTerreno::query()->create([
            'terreno_id' => $terreno->id,
            'nombre' => 'Cancha de Futbol',
            'tipo' => 'escenario',
            'imagen' => 'https://example.test/storage/terrenos/1/estructuras/1/cancha.png',
            'imagen_fit' => ['x' => 40, 'y' => 55, 'zoom' => 1.2, 'rotation' => 8],
        ]);
        $event = Event::query()->create([
            'name' => 'Camporee lotes',
            'usar_lotes' => true,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        $eventoTerreno = EventoTerreno::query()->create([
            'evento_id' => $event->id,
            'terreno_id' => $terreno->id,
            'estado' => 'activo',
        ]);
        EventoEstructura::query()->create([
            'evento_terreno_id' => $eventoTerreno->id,
            'estructura_terreno_id' => $estructura->id,
            'nombre' => 'Cancha de Futbol',
            'tipo' => 'escenario',
        ]);

        $this->getJson("/api/v1/events/{$event->id}/distribucion")
            ->assertOk()
            ->assertJsonPath('data.estructuras.0.imagen_fit.zoom', 1.2)
            ->assertJsonPath('data.estructuras.0.imagen_fit.rotation', 8);
        $this->assertStringContainsString(
            '/api/v1/files/',
            (string) $this->getJson("/api/v1/events/{$event->id}/distribucion")->json('data.estructuras.0.imagen'),
        );
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'estructura-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }
}
