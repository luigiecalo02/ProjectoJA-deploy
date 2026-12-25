<?php

namespace App\Modules\Organizations\Services;

use App\Modules\Clubs\Models\Club;
use App\Modules\Organizations\Models\Organizacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OrganizacionNombreMayusculasService
{
    /**
     * @return array{
     *     organizaciones: int,
     *     clubes: int,
     *     cambios: list<array{tipo: string, id: int, antes: string, despues: string}>
     * }
     */
    public function convert(bool $dryRun = false): array
    {
        $cambios = [];
        $organizaciones = 0;
        $clubes = 0;

        $apply = function () use ($dryRun, &$cambios, &$organizaciones, &$clubes): void {
            Organizacion::query()
                ->orderBy('id')
                ->each(function (Organizacion $org) use ($dryRun, &$cambios, &$organizaciones): void {
                    $antes = (string) $org->nombre;
                    $despues = $this->toUpper($antes);
                    if ($despues === $antes) {
                        return;
                    }

                    $cambios[] = [
                        'tipo' => 'organizacion',
                        'id' => (int) $org->id,
                        'antes' => $antes,
                        'despues' => $despues,
                    ];
                    $organizaciones++;

                    if (! $dryRun) {
                        $org->forceFill(['nombre' => $despues])->save();
                    }
                });

            if (Schema::hasTable('clubes')) {
                Club::query()
                    ->withTrashed()
                    ->orderBy('id')
                    ->each(function (Club $club) use ($dryRun, &$cambios, &$clubes): void {
                        $antes = (string) $club->nombre;
                        $despues = $this->toUpper($antes);
                        $cortoAntes = $club->nombre_corto !== null ? (string) $club->nombre_corto : null;
                        $cortoDespues = $cortoAntes !== null && trim($cortoAntes) !== ''
                            ? $this->toUpper($cortoAntes)
                            : $cortoAntes;
                        if ($despues === $antes && $cortoDespues === $cortoAntes) {
                            return;
                        }

                        $cambios[] = [
                            'tipo' => 'club',
                            'id' => (int) $club->id,
                            'antes' => $antes,
                            'despues' => $despues,
                        ];
                        $clubes++;

                        if (! $dryRun) {
                            $club->forceFill([
                                'nombre' => $despues,
                                'nombre_corto' => $cortoDespues,
                            ])->save();
                        }
                    });
            }
        };

        if ($dryRun) {
            $apply();
        } else {
            DB::transaction($apply);
        }

        return [
            'organizaciones' => $organizaciones,
            'clubes' => $clubes,
            'cambios' => $cambios,
        ];
    }

    public function toUpper(string $nombre): string
    {
        return mb_strtoupper(trim($nombre), 'UTF-8');
    }
}
