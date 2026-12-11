<?php

namespace Tests\Feature;

use App\Modules\Settings\Models\AppSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicFormAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_requires_configured_link(): void
    {
        $this->getJson('/api/v1/public/club-inscripcion/opciones')->assertNotFound();

        $settings = AppSetting::current();
        $form = is_array($settings->public_form) ? $settings->public_form : [];
        $form['enabled'] = true;
        $form['access_code'] = 'registro-club';
        $settings->public_form = $form;
        $settings->save();

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=registro-club')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonMissingPath('data.access_code');

        $this->getJson('/api/v1/public/club-inscripcion/opciones?acceso=otro-codigo')
            ->assertNotFound();
    }
}
