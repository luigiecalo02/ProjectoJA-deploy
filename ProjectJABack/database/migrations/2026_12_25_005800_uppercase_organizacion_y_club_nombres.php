<?php

use App\Modules\Organizations\Services\OrganizacionNombreMayusculasService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizacion')) {
            return;
        }

        app(OrganizacionNombreMayusculasService::class)->convert();
    }

    public function down(): void
    {
        // Los nombres en mayúsculas no se revierten.
    }
};
