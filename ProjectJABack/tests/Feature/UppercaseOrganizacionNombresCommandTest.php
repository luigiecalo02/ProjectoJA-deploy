<?php

namespace Tests\Feature;

use App\Modules\Clubs\Models\Club;
use App\Modules\Organizations\Models\Organizacion;
use Database\Seeders\OrganizacionCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UppercaseOrganizacionNombresCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(OrganizacionCatalogSeeder::class);
    }

    public function test_saving_organization_and_club_stores_uppercase_names(): void
    {
        $org = $this->createOrg('Unión Colombiana del Norte');
        $club = Club::query()->create([
            'organizacion_id' => $org->id,
            'nombre' => 'Club Orión',
            'nombre_corto' => 'Orión',
            'is_active' => true,
        ]);

        $this->assertSame('UNIÓN COLOMBIANA DEL NORTE', $org->fresh()->nombre);
        $this->assertSame('CLUB ORIÓN', $club->fresh()->nombre);
        $this->assertSame('ORIÓN', $club->fresh()->nombre_corto);
    }

    public function test_dry_run_does_not_persist_uppercase_names(): void
    {
        $org = $this->createOrg('Unión Colombiana del Norte');
        DB::table('organizacion')->where('id', $org->id)->update(['nombre' => 'Unión Colombiana del Norte']);

        $this->artisan('organizaciones:nombres-mayusculas', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame('Unión Colombiana del Norte', $org->fresh()->nombre);
    }

    public function test_command_uppercases_organization_and_club_names(): void
    {
        $org = $this->createOrg('Club Orión', Organizacion::TIPO_CLUB);
        $club = Club::query()->create([
            'organizacion_id' => $org->id,
            'nombre' => 'Club Orión',
            'nombre_corto' => 'Orión',
            'is_active' => true,
        ]);
        DB::table('organizacion')->where('id', $org->id)->update(['nombre' => 'Club Orión']);
        DB::table('clubes')->where('id', $club->id)->update([
            'nombre' => 'Club Orión',
            'nombre_corto' => 'Orión',
        ]);

        $this->artisan('organizaciones:nombres-mayusculas')
            ->assertSuccessful();

        $this->assertSame('CLUB ORIÓN', $org->fresh()->nombre);
        $this->assertSame('CLUB ORIÓN', $club->fresh()->nombre);
        $this->assertSame('ORIÓN', $club->fresh()->nombre_corto);
    }

    public function test_migration_uppercases_existing_names_on_deploy(): void
    {
        $org = $this->createOrg('Zona de Montería');
        DB::table('organizacion')->where('id', $org->id)->update(['nombre' => 'Zona de Montería']);

        $migration = require database_path('migrations/2026_12_25_005800_uppercase_organizacion_y_club_nombres.php');
        $migration->up();

        $this->assertSame('ZONA DE MONTERÍA', $org->fresh()->nombre);
    }

    private function createOrg(string $nombre, int $tipoId = Organizacion::TIPO_UNION): Organizacion
    {
        return Organizacion::query()->create([
            'tipo_organizacion_id' => $tipoId,
            'nombre' => $nombre,
            'codigo' => strtoupper(substr(md5($nombre.microtime()), 0, 8)),
            'estado' => true,
        ]);
    }
}
