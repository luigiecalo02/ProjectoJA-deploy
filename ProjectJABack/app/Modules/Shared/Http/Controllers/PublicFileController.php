<?php

namespace App\Modules\Shared\Http\Controllers;

use App\Modules\Shared\Services\PublicFileService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PublicFileController
{
    public function __construct(private readonly PublicFileService $publicFiles) {}

    public function show(Request $request, string $path): StreamedResponse
    {
        $quality = $request->query('q');

        return $this->publicFiles->stream($path, is_string($quality) ? $quality : null);
    }
}
