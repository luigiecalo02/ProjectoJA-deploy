<?php

namespace App\Console\Commands;

use App\Modules\Shared\Services\ImageVariantService;
use Illuminate\Console\Command;

class GenerateImageVariantsCommand extends Command
{
    protected $signature = 'images:generate-variants';

    protected $description = 'Crea copias rápidas y de mejor calidad para las imágenes ya guardadas';

    public function handle(ImageVariantService $variants): int
    {
        $result = $variants->generateExisting();
        $this->info(sprintf(
            'Imágenes actualizadas: %d. Omitidas: %d.',
            $result['created'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
