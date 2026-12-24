<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoValorComprobante;
use App\Modules\Events\Services\EventActivityMailService;
use App\Modules\Events\Services\EventJudgeService;
use App\Modules\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EventJudgeController
{
    public function __construct(
        private readonly EventJudgeService $service,
        private readonly EventActivityMailService $activityMail,
    ) {}

    public function offlinePack(Request $request): JsonResponse
    {
        $eventId = $request->query('event_id');
        $event = null;
        if ($eventId !== null && $eventId !== '') {
            $event = Event::query()->findOrFail((int) $eventId);
        }

        return ApiResponse::success($this->service->offlinePack($request->user(), $event));
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $subeventoId = $request->query('subevento_id');
        $actividadId = $request->query('actividad_id');
        $payload = $this->service->board(
            $request->user(),
            $event,
            $subeventoId !== null && $subeventoId !== '' ? (int) $subeventoId : null,
            $actividadId !== null && $actividadId !== '' ? (int) $actividadId : null,
        );

        return ApiResponse::success($payload);
    }

    public function evaluaciones(Request $request, Event $event): JsonResponse
    {
        $subeventoId = $request->query('subevento_id');
        $organizacionId = $request->query('organizacion_id');
        $estado = $request->query('estado');
        $distrito = $request->query('distrito');
        $q = $request->query('q');

        $payload = $this->service->evaluaciones(
            $request->user(),
            $event,
            is_string($q) ? $q : null,
            is_string($estado) ? $estado : null,
            is_string($distrito) ? $distrito : null,
            $subeventoId !== null && $subeventoId !== '' ? (int) $subeventoId : null,
            $organizacionId !== null && $organizacionId !== '' ? (int) $organizacionId : null,
        );

        return ApiResponse::success($payload);
    }

    public function storeScore(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['required', 'integer', 'exists:organizacion,id'],
            'puntaje_obtenido' => ['nullable', 'numeric', 'min:0'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'criterios' => ['nullable', 'array'],
            'criterios.*.criterio_evaluacion_id' => ['required_with:criterios', 'integer', 'exists:criterio_evaluacion,id'],
            'criterios.*.puntos' => ['required_with:criterios', 'numeric', 'min:0'],
            'puesto_entrega' => ['nullable', 'string', 'max:80'],
            'tiempo_entrega' => ['nullable', 'string', 'regex:/^\d{1,3}:[0-5]\d\.\d{2}$/'],
            'resultado_obtenido' => ['nullable', 'integer', 'min:0'],
            'puntos_participacion' => ['nullable', 'numeric', 'min:0'],
            'notificar' => ['sometimes', 'boolean'],
        ]);

        $calificacion = $this->service->saveScore($request->user(), $event, $data);
        $notificar = $request->boolean('notificar', true);
        $calificacion['notificaciones'] = $notificar
            ? $this->activityMail->notifyScoreSaved(
                $request->user(),
                $event,
                (int) $data['organizacion_id'],
                $calificacion,
            )
            : [];

        return ApiResponse::success($calificacion, 'Calificación guardada', Response::HTTP_CREATED);
    }

    public function rejectValorComprobante(
        Request $request,
        Event $event,
        EventoValorComprobante $eventoValorComprobante,
    ): JsonResponse {
        $data = $request->validate([
            'observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        $payload = $this->service->rejectValorComprobante(
            $request->user(),
            $event,
            $eventoValorComprobante,
            $data['observacion'] ?? null,
        );

        return ApiResponse::success($payload, 'Comprobante rechazado');
    }

    public function previewDirectorNotice(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['required', 'integer', 'exists:organizacion,id'],
        ]);

        $this->service->assertCanNotifyDirector($request->user(), $event, (int) $data['organizacion_id']);

        return ApiResponse::success([
            'destinos' => $this->activityMail->directorNoticeRecipients((int) $data['organizacion_id']),
        ]);
    }

    public function notifyDirector(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['required', 'integer', 'exists:organizacion,id'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->service->assertCanNotifyDirector($request->user(), $event, (int) $data['organizacion_id']);

        return ApiResponse::success([
            'notificaciones' => $this->activityMail->notifyDirectorWithoutScore(
                $request->user(),
                $event,
                (int) $data['organizacion_id'],
                $data['observaciones'] ?? null,
            ),
        ], 'Aviso enviado al director');
    }

    public function unlockEvidence(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['required', 'integer', 'exists:organizacion,id'],
        ]);

        $this->service->unlockDirectorEvidence(
            $request->user(),
            $event,
            (int) $data['organizacion_id'],
        );

        return ApiResponse::success(
            ['permite_editar_evidencia' => true],
            'El director puede editar la evidencia',
        );
    }

    public function storePhoto(Request $request, Event $event): JsonResponse
    {
        $archivo = $request->file('archivo');
        $data = $request->validate([
            'organizacion_id' => ['required', 'integer', 'exists:organizacion,id'],
            'titulo' => ['nullable', 'string', 'max:255'],
            'archivo' => ['required', 'file', 'max:10240'],
        ]);

        if (! $archivo || ! $archivo->isValid()) {
            return ApiResponse::error('Debes adjuntar una foto válida.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $evidencia = $this->service->storePhoto($request->user(), $event, $data, $archivo);

        return ApiResponse::success($evidencia, 'Foto guardada', Response::HTTP_CREATED);
    }
}
