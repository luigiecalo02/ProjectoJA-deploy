<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Services\SeguroConsultaService;
use App\Modules\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SeguroConsultaController
{
    public function __construct(
        private readonly SeguroConsultaService $consultaService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('seguros_consulta.view'),
            Response::HTTP_FORBIDDEN,
        );

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'min:2', 'max:120'],
            'solo_con_seguro' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));
        $soloConSeguro = $request->boolean('solo_con_seguro') || $term === '';

        return ApiResponse::fromPaginator($this->consultaService->search(
            $request->user(),
            $term,
            (int) ($validated['per_page'] ?? 9),
            $soloConSeguro,
        ));
    }
}
