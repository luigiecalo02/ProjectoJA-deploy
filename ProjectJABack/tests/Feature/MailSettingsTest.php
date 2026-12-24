<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Settings\Models\AppSetting;
use App\Modules\Settings\Services\MailSettingsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MailSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_apply_strips_spaces_from_smtp_password_and_sets_scheme(): void
    {
        $this->storeMail(['password' => 'abcd efgh ijkl mnop']);

        app(MailSettingsService::class)->apply();

        $this->assertSame('abcdefghijklmnop', config('mail.mailers.smtp.password'));
        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
        $this->assertSame('smtp.test.local', config('mail.mailers.smtp.host'));
    }

    public function test_show_returns_password_without_spaces(): void
    {
        $this->storeMail(['password' => 'abcd efgh ijkl mnop']);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/settings/mail')
            ->assertOk()
            ->assertJsonPath('data.password', 'abcdefghijklmnop')
            ->assertJsonPath('data.password_set', true);
    }

    public function test_send_test_requires_a_destination_address(): void
    {
        $this->storeMail();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/settings/mail/test', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_send_test_rejects_when_mail_is_not_configured(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/settings/mail/test', [
            'to' => 'destinatario@test.local',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mail']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function storeMail(array $overrides = []): void
    {
        $settings = AppSetting::platform();
        $password = (string) ($overrides['password'] ?? 'secret');
        $settings->mail = [
            'host' => 'smtp.test.local',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailer@test.local',
            'password' => Crypt::encryptString($password),
            'from_address' => 'noreply@test.local',
            'from_name' => 'ProjectJA',
            'backup_address' => '',
        ];
        $settings->save();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'mail-settings-admin@test.local']);
        $user->forceFill(['is_admin' => true, 'is_super' => true])->save();
        $user->clearPermissionCache();

        return $user;
    }
}
