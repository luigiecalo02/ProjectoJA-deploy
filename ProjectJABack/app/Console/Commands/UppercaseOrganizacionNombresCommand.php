<?php

namespace App\Console\Commands;

use App\Modules\Organizations\Services\OrganizacionNombreMayusculasService;
use Illuminate\Console\Command;

class UppercaseOrganizacionNombresCommand extends Command
{
    protected $signature = 'organizaciones:nombres-mayusculas
                            {--dry-run : Muestra los cambios sin guardarlos}';

    protected $description = 'Pasa a mayúsculas los nombres de organizaciones y clubes';

    public function handle(OrganizacionNombreMayusculasService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->convert($dryRun);

        if ($result['cambios'] === []) {
            $this->info('Todos los nombres ya están en mayúsculas.');

            return self::SUCCESS;
        }

        $this->table(
            ['Tipo', 'ID', 'Antes', 'Después'],
            array_map(
                fn (array $cambio) => [
                    $cambio['tipo'],
                    $cambio['id'],
                    $cambio['antes'],
                    $cambio['despues'],
                ],
                $result['cambios'],
            ),
        );

        $this->info(sprintf(
            '%s Organizaciones: %d. Clubes: %d.',
            $dryRun ? 'Simulación.' : 'Actualizado.',
            $result['organizaciones'],
            $result['clubes'],
        ));

        return self::SUCCESS;
    }
}
