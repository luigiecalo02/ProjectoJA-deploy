<?php

namespace Tests\Feature;

use App\Modules\Shared\Services\ImageVariantService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandLoaderFileVariantsTest extends TestCase
{
    public function test_el_logo_del_cargador_sirve_la_copia_rapida(): void
    {
        Storage::fake('public');

        $relative = 'brand/loaders/neutral/logo.png';
        Storage::disk('public')->makeDirectory('brand/loaders/neutral');
        $absolute = Storage::disk('public')->path($relative);
        $canvas = imagecreatetruecolor(500, 500);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, 499, 499, $transparent);
        $blue = imagecolorallocate($canvas, 11, 47, 107);
        imagefilledellipse($canvas, 250, 250, 420, 420, $blue);
        imagepng($canvas, $absolute);
        imagedestroy($canvas);

        app(ImageVariantService::class)->ensure($relative);

        $fast = $this->get('/api/v1/settings/brand/file/'.$relative.'?q=fast');
        $original = $this->get('/api/v1/settings/brand/file/'.$relative);

        $fast->assertOk();
        $original->assertOk();
        $this->assertSame('image/webp', $fast->headers->get('content-type'));
        $this->assertLessThan(
            Storage::disk('public')->size($relative),
            Storage::disk('public')->size($relative.'.fast.webp'),
        );
    }
}
