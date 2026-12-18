<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionMovimiento;
use Illuminate\Support\Collection;

final class EventInscripcionHistorialService
{
    /** @return array<string, mixed> */
    public function snapshot(EventoInscripcion $inscripcion): array
    {
        $inscripcion->loadMissing([
            'personas.persona',
            'personas.reservas.oferta.producto',
        ]);

        $participantes = $inscripcion->personas
            ->map(function ($linea): array {
                $referencia = $linea->referencia_cliente
                    ?: ($linea->persona_id ? "persona:{$linea->persona_id}" : "linea:{$linea->id}");
                $servicios = $linea->reservas
                    ->map(fn ($reserva) => [
                        'clave' => implode(':', array_filter([
                            $reserva->evento_producto_servicio_id,
                            $reserva->fecha?->toDateString(),
                            $reserva->fecha_inicio?->toDateString(),
                            $reserva->fecha_fin?->toDateString(),
                        ], fn ($value) => $value !== null && $value !== '')),
                        'evento_producto_servicio_id' => (int) $reserva->evento_producto_servicio_id,
                        'producto' => $reserva->oferta?->producto?->nombre,
                        'tipo' => $reserva->oferta?->producto?->tipo,
                        'cantidad' => (int) $reserva->cantidad,
                        'precio_unitario' => (float) $reserva->precio_unitario,
                        'valor_total' => (float) $reserva->valor_total,
                        'fecha' => $reserva->fecha?->toDateString(),
                        'fecha_inicio' => $reserva->fecha_inicio?->toDateString(),
                        'fecha_fin' => $reserva->fecha_fin?->toDateString(),
                    ])
                    ->sortBy('clave')
                    ->values()
                    ->all();

                return [
                    'ref' => $referencia,
                    'persona_id' => $linea->persona_id ? (int) $linea->persona_id : null,
                    'nombre' => $linea->nombre_snapshot ?: $linea->persona?->full_name,
                    'identificacion' => $linea->identificacion_snapshot,
                    'tipo' => $linea->tipo,
                    'cargo_directiva' => $linea->cargo_directiva,
                    'parentesco' => $linea->parentesco,
                    'descuento_nombre' => $linea->descuento_nombre,
                    'descuento_porcentaje' => (float) $linea->descuento_porcentaje,
                    'valor_base' => (float) $linea->valor_base,
                    'valor_descuento' => (float) $linea->valor_descuento,
                    'valor_inscripcion' => (float) $linea->valor_inscripcion,
                    'valor_seguro' => (float) $linea->valor_seguro,
                    'servicios' => $servicios,
                ];
            })
            ->sortBy('ref')
            ->values()
            ->all();

        return [
            'total' => (float) ($inscripcion->total_declarado ?? 0),
            'participantes' => $participantes,
        ];
    }

    /** @param array<string, mixed> $anterior */
    public function registrarCambio(EventoInscripcion $inscripcion, array $anterior, User $actor): void
    {
        $nuevo = $this->snapshot($inscripcion);
        $tieneHistorial = $inscripcion->movimientos()->exists();
        $anteriorTieneDetalle = ($anterior['participantes'] ?? []) !== [];

        if (! $tieneHistorial && $anteriorTieneDetalle) {
            $movimientoInicial = $this->crearMovimiento(
                $inscripcion,
                EventoInscripcionMovimiento::TIPO_INICIAL,
                ['total' => 0.0, 'participantes' => []],
                $anterior,
                $actor,
                null,
                false,
            );
            $inscripcion->comprobantes()
                ->whereNull('movimiento_id')
                ->update(['movimiento_id' => $movimientoInicial->id]);
        }

        $cambios = $this->calcularCambios($anterior, $nuevo);
        if (! $this->tieneCambios($cambios) && (float) ($anterior['total'] ?? 0) === (float) $nuevo['total']) {
            return;
        }

        $esPrimerMovimiento = ! $inscripcion->movimientos()->exists();
        $esModificacion = $tieneHistorial || $anteriorTieneDetalle;
        $cambios['resumen'] = $this->resumenDelMovimiento($anterior, $nuevo, $esModificacion);
        $movimiento = $this->crearMovimiento(
            $inscripcion,
            $esPrimerMovimiento
                ? EventoInscripcionMovimiento::TIPO_INICIAL
                : EventoInscripcionMovimiento::TIPO_MODIFICACION,
            $anterior,
            $nuevo,
            $actor,
            $cambios,
            $esModificacion,
        );
        if ($esPrimerMovimiento) {
            $inscripcion->comprobantes()
                ->whereNull('movimiento_id')
                ->update(['movimiento_id' => $movimiento->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $nuevo
     * @param  array<string, mixed>|null  $cambios
     */
    private function crearMovimiento(
        EventoInscripcion $inscripcion,
        string $tipo,
        array $anterior,
        array $nuevo,
        User $actor,
        ?array $cambios = null,
        bool $esModificacion = false,
    ): EventoInscripcionMovimiento {
        $totalAnterior = (float) ($anterior['total'] ?? 0);
        $totalNuevo = (float) ($nuevo['total'] ?? 0);
        $cambios ??= $this->calcularCambios($anterior, $nuevo);
        $cambios['resumen'] ??= $this->resumenDelMovimiento($anterior, $nuevo, $esModificacion);

        return EventoInscripcionMovimiento::query()->create([
            'inscripcion_id' => $inscripcion->id,
            'numero' => ((int) $inscripcion->movimientos()->max('numero')) + 1,
            'tipo' => $tipo,
            'total_anterior' => $totalAnterior,
            'total_nuevo' => $totalNuevo,
            'valor_diferencia' => round($totalNuevo - $totalAnterior, 2),
            'snapshot' => $nuevo,
            'cambios' => $cambios,
            'creado_por' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $nuevo
     * @return array<string, list<array<string, mixed>>>
     */
    private function calcularCambios(array $anterior, array $nuevo): array
    {
        $antes = collect($anterior['participantes'] ?? [])->keyBy('ref');
        $despues = collect($nuevo['participantes'] ?? [])->keyBy('ref');
        $participantesAgregados = $despues->only($despues->keys()->diff($antes->keys())->all())
            ->map(fn (array $item) => $this->sinServicios($item))->values()->all();
        $participantesRetirados = $antes->only($antes->keys()->diff($despues->keys())->all())
            ->map(fn (array $item) => $this->sinServicios($item))->values()->all();
        $participantesModificados = [];

        foreach ($antes->keys()->intersect($despues->keys()) as $ref) {
            $previo = $this->sinServicios($antes[$ref]);
            $actual = $this->sinServicios($despues[$ref]);
            if ($previo !== $actual) {
                $participantesModificados[] = [
                    'ref' => $ref,
                    'nombre' => $actual['nombre'] ?? $previo['nombre'] ?? null,
                    'anterior' => $previo,
                    'nuevo' => $actual,
                ];
            }
        }

        $serviciosAntes = $this->serviciosIndexados($antes);
        $serviciosDespues = $this->serviciosIndexados($despues);
        $serviciosAgregados = $serviciosDespues
            ->only($serviciosDespues->keys()->diff($serviciosAntes->keys())->all())->values()->all();
        $serviciosRetirados = $serviciosAntes
            ->only($serviciosAntes->keys()->diff($serviciosDespues->keys())->all())->values()->all();
        $serviciosModificados = [];

        foreach ($serviciosAntes->keys()->intersect($serviciosDespues->keys()) as $clave) {
            if ($serviciosAntes[$clave] !== $serviciosDespues[$clave]) {
                $serviciosModificados[] = [
                    'clave' => $clave,
                    'anterior' => $serviciosAntes[$clave],
                    'nuevo' => $serviciosDespues[$clave],
                ];
            }
        }

        return [
            'participantes_agregados' => $participantesAgregados,
            'participantes_retirados' => $participantesRetirados,
            'participantes_modificados' => $participantesModificados,
            'servicios_agregados' => $serviciosAgregados,
            'servicios_retirados' => $serviciosRetirados,
            'servicios_modificados' => $serviciosModificados,
        ];
    }

    /** @param array<string, mixed> $participante
     * @return array<string, mixed>
     */
    private function sinServicios(array $participante): array
    {
        unset($participante['servicios']);

        return $participante;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $participantes
     * @return Collection<string, array<string, mixed>>
     */
    private function serviciosIndexados(Collection $participantes): Collection
    {
        return $participantes->flatMap(function (array $participante) {
            return collect($participante['servicios'] ?? [])->mapWithKeys(function (array $servicio) use ($participante) {
                $clave = "{$participante['ref']}|{$servicio['clave']}";

                return [$clave => [
                    ...$servicio,
                    'participante_ref' => $participante['ref'],
                    'participante_nombre' => $participante['nombre'],
                ]];
            });
        });
    }

    /**
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $nuevo
     * @return array{filas: list<array<string, mixed>>, total: float}
     */
    private function resumenDelMovimiento(array $anterior, array $nuevo, bool $esModificacion): array
    {
        $antes = collect($anterior['participantes'] ?? [])->keyBy('ref');
        $despues = collect($nuevo['participantes'] ?? [])->keyBy('ref');
        $filas = [];

        foreach ($despues as $ref => $actual) {
            $previo = $antes->get($ref);
            $fila = $this->filaResumen($actual, is_array($previo) ? $previo : null, $esModificacion);
            $cambio = ! $esModificacion ? 'actual' : ($previo ? 'modificado' : 'nuevo');
            $fila['cambio'] = $cambio;
            if ($esModificacion && $previo && ! $this->filaResumenCambio($fila, $previo, $actual)) {
                continue;
            }
            $filas[] = $fila;
        }

        if ($esModificacion) {
            foreach ($antes as $ref => $previo) {
                if ($despues->has($ref) || ! is_array($previo)) {
                    continue;
                }
                $servicios = $this->totalServicios($previo);
                $inscripcion = (float) ($previo['valor_inscripcion'] ?? 0);
                $seguro = (float) ($previo['valor_seguro'] ?? 0);
                $filas[] = [
                    'ref' => (string) $ref,
                    'nombre' => (string) ($previo['nombre'] ?? $previo['identificacion'] ?? $ref),
                    'tipo' => (string) ($previo['tipo'] ?? ''),
                    'valor_inscripcion' => round(-$inscripcion, 2),
                    'valor_seguro' => round(-$seguro, 2),
                    'servicios' => round(-$servicios, 2),
                    'total' => round(-($inscripcion + $seguro + $servicios), 2),
                    'cambio' => 'retirado',
                ];
            }
        }

        $total = round((float) collect($filas)->sum('total'), 2);

        return [
            'filas' => $filas,
            'total' => max(0, $total),
        ];
    }

    /**
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>|null  $previo
     * @return array<string, mixed>
     */
    private function filaResumen(array $actual, ?array $previo, bool $esModificacion): array
    {
        $inscripcion = (float) ($actual['valor_inscripcion'] ?? 0) - (float) ($previo['valor_inscripcion'] ?? 0);
        $seguro = (float) ($actual['valor_seguro'] ?? 0) - (float) ($previo['valor_seguro'] ?? 0);
        $servicios = $this->totalServicios($actual) - $this->totalServicios($previo);

        return [
            'ref' => (string) ($actual['ref'] ?? ''),
            'nombre' => (string) ($actual['nombre'] ?? $actual['identificacion'] ?? $actual['ref'] ?? ''),
            'tipo' => (string) ($actual['tipo'] ?? ''),
            'valor_inscripcion' => round($esModificacion ? $inscripcion : (float) ($actual['valor_inscripcion'] ?? 0), 2),
            'valor_seguro' => round($esModificacion ? $seguro : (float) ($actual['valor_seguro'] ?? 0), 2),
            'servicios' => round($esModificacion ? $servicios : $this->totalServicios($actual), 2),
            'total' => round($esModificacion
                ? $inscripcion + $seguro + $servicios
                : (float) ($actual['valor_inscripcion'] ?? 0) + (float) ($actual['valor_seguro'] ?? 0) + $this->totalServicios($actual), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $fila
     * @param  array<string, mixed>  $previo
     * @param  array<string, mixed>  $actual
     */
    private function filaResumenCambio(array $fila, array $previo, array $actual): bool
    {
        if (abs((float) $fila['valor_inscripcion']) >= 0.01
            || abs((float) $fila['valor_seguro']) >= 0.01
            || abs((float) $fila['servicios']) >= 0.01) {
            return true;
        }

        return $this->sinServicios($previo) !== $this->sinServicios($actual);
    }

    /** @param array<string, mixed>|null $participante */
    private function totalServicios(?array $participante): float
    {
        return (float) collect($participante['servicios'] ?? [])->sum('valor_total');
    }

    /** @param array<string, list<array<string, mixed>>> $cambios */
    private function tieneCambios(array $cambios): bool
    {
        return collect($cambios)->contains(fn (array $items) => $items !== []);
    }
}
