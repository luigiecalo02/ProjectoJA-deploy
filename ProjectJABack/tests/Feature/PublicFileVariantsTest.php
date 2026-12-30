<?php

namespace Tests\Feature;

use App\Modules\Shared\Services\ImageVariantService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicFileVariantsTest extends TestCase
{
    public function test_sirve_copia_rapida_y_luego_la_mejor(): void
    {
        Storage::fake('public');

        $relative = 'events/demo/banner.png';
        $absolute = Storage::disk('public')->path($relative);
        Storage::disk('public')->makeDirectory('events/demo');
        $canvas = imagecreatetruecolor(1280, 720);
        $blue = imagecolorallocate($canvas, 11, 47, 107);
        imagefilledrectangle($canvas, 0, 0, 1279, 719, $blue);
        imagepng($canvas, $absolute);
        imagedestroy($canvas);

        app(ImageVariantService::class)->ensure($relative);

        $fast = $this->get('/api/v1/files/'.$relative.'?q=fast');
        $better = $this->get('/api/v1/files/'.$relative);

        $fast->assertOk();
        $better->assertOk();
        $this->assertSame('image/webp', $fast->headers->get('content-type'));
        $this->assertSame('image/webp', $better->headers->get('content-type'));
        $this->assertLessThan(
            Storage::disk('public')->size($relative),
            Storage::disk('public')->size($relative.'.fast.webp'),
        );
        $this->assertLessThanOrEqual(
            Storage::disk('public')->size($relative.'.better.webp'),
            Storage::disk('public')->size($relative.'.fast.webp'),
        );
    }
}
