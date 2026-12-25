<?php

namespace App\Modules\Settings\Services;

use App\Models\User;
use App\Modules\Settings\Models\AppSetting;

final class PublicFormSettingsService
{
    /**
     * @return array{
     *     enabled: bool,
     *     allow_request_asociacion: bool,
     *     allow_request_distrito: bool,
     *     allow_request_iglesia: bool,
     *     allow_request_club: bool,
     *     allow_role_director: bool,
     *     allow_role_subdirector: bool,
     *     allow_role_secretario: bool,
     *     allow_role_tesorero: bool,
     *     allow_tipo_conquistadores: bool,
     *     allow_tipo_aventureros: bool,
     *     allow_tipo_guias: bool,
     *     access_code: string
     * }
     */
    public function defaults(): array
    {
        return [
            'enabled' => true,
            'allow_request_asociacion' => true,
            'allow_request_distrito' => true,
            'allow_request_iglesia' => true,
            'allow_request_club' => true,
            'allow_role_director' => true,
            'allow_role_subdirector' => true,
            'allow_role_secretario' => true,
            'allow_role_tesorero' => true,
            'allow_tipo_conquistadores' => true,
            'allow_tipo_aventureros' => true,
            'allow_tipo_guias' => true,
            'access_code' => '',
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     allow_request_asociacion: bool,
     *     allow_request_distrito: bool,
     *     allow_request_iglesia: bool,
     *     allow_request_club: bool,
     *     access_code: string
     * }
     */
    public function get(): array
    {
        $flags = $this->flags();
        if ($flags['access_code'] === '') {
            $flags['access_code'] = $this->persistAccessCode(bin2hex(random_bytes(8)));
        }

        return $flags;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     allow_request_asociacion: bool,
     *     allow_request_distrito: bool,
     *     allow_request_iglesia: bool,
     *     allow_request_club: bool
     * }
     */
    public function publicFlags(): array
    {
        $flags = $this->flags();
        unset($flags['access_code']);

        return $flags;
    }

    public function matchesAccess(?string $code): bool
    {
        $stored = $this->flags()['access_code'];
        $given = $this->normalizeAccessCode((string) $code);

        return $stored !== '' && $given !== '' && hash_equals($stored, $given);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, bool|string>
     */
    public function update(array $data, User $actor): array
    {
        $code = $this->normalizeAccessCode((string) ($data['access_code'] ?? ''));
        if ($code === '') {
            $code = $this->flags()['access_code'] ?: bin2hex(random_bytes(8));
        }

        $settings = $this->settings();
        $current = $this->flags();
        $settings->public_form = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'allow_request_asociacion' => (bool) ($data['allow_request_asociacion'] ?? false),
            'allow_request_distrito' => (bool) ($data['allow_request_distrito'] ?? false),
            'allow_request_iglesia' => (bool) ($data['allow_request_iglesia'] ?? false),
            'allow_request_club' => (bool) ($data['allow_request_club'] ?? false),
            'allow_role_director' => $this->flagValue($data, 'allow_role_director', $current['allow_role_director']),
            'allow_role_subdirector' => $this->flagValue($data, 'allow_role_subdirector', $current['allow_role_subdirector']),
            'allow_role_secretario' => $this->flagValue($data, 'allow_role_secretario', $current['allow_role_secretario']),
            'allow_role_tesorero' => $this->flagValue($data, 'allow_role_tesorero', $current['allow_role_tesorero']),
            'allow_tipo_conquistadores' => $this->flagValue($data, 'allow_tipo_conquistadores', $current['allow_tipo_conquistadores']),
            'allow_tipo_aventureros' => $this->flagValue($data, 'allow_tipo_aventureros', $current['allow_tipo_aventureros']),
            'allow_tipo_guias' => $this->flagValue($data, 'allow_tipo_guias', $current['allow_tipo_guias']),
            'access_code' => $code,
        ];
        $settings->updated_by = $actor->id;
        $settings->save();

        return $this->get();
    }

    /**
     * @return array{
     *     enabled: bool,
     *     allow_request_asociacion: bool,
     *     allow_request_distrito: bool,
     *     allow_request_iglesia: bool,
     *     allow_request_club: bool,
     *     access_code: string
     * }
     */
    private function flags(): array
    {
        $stored = $this->settings()->public_form ?? [];
        $defaults = $this->defaults();
        if (! is_array($stored)) {
            return $defaults;
        }

        return [
            'enabled' => array_key_exists('enabled', $stored)
                ? (bool) $stored['enabled']
                : $defaults['enabled'],
            'allow_request_asociacion' => array_key_exists('allow_request_asociacion', $stored)
                ? (bool) $stored['allow_request_asociacion']
                : $defaults['allow_request_asociacion'],
            'allow_request_distrito' => array_key_exists('allow_request_distrito', $stored)
                ? (bool) $stored['allow_request_distrito']
                : $defaults['allow_request_distrito'],
            'allow_request_iglesia' => array_key_exists('allow_request_iglesia', $stored)
                ? (bool) $stored['allow_request_iglesia']
                : $defaults['allow_request_iglesia'],
            'allow_request_club' => array_key_exists('allow_request_club', $stored)
                ? (bool) $stored['allow_request_club']
                : $defaults['allow_request_club'],
            'allow_role_director' => $this->storedFlag($stored, 'allow_role_director', $defaults),
            'allow_role_subdirector' => $this->storedFlag($stored, 'allow_role_subdirector', $defaults),
            'allow_role_secretario' => $this->storedFlag($stored, 'allow_role_secretario', $defaults),
            'allow_role_tesorero' => $this->storedFlag($stored, 'allow_role_tesorero', $defaults),
            'allow_tipo_conquistadores' => $this->storedFlag($stored, 'allow_tipo_conquistadores', $defaults),
            'allow_tipo_aventureros' => $this->storedFlag($stored, 'allow_tipo_aventureros', $defaults),
            'allow_tipo_guias' => $this->storedFlag($stored, 'allow_tipo_guias', $defaults),
            'access_code' => $this->normalizeAccessCode((string) ($stored['access_code'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function flagValue(array $data, string $key, bool $current): bool
    {
        return array_key_exists($key, $data) ? (bool) $data[$key] : $current;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, bool|string>  $defaults
     */
    private function storedFlag(array $stored, string $key, array $defaults): bool
    {
        return array_key_exists($key, $stored) ? (bool) $stored[$key] : (bool) $defaults[$key];
    }

    /**
     * @return list<string>
     */
    public function allowedCargos(): array
    {
        $flags = $this->flags();

        return array_values(array_filter([
            $flags['allow_role_director'] ? 'director' : null,
            $flags['allow_role_subdirector'] ? 'subdirector' : null,
            $flags['allow_role_secretario'] ? 'secretaria' : null,
            $flags['allow_role_tesorero'] ? 'tesorero' : null,
        ]));
    }

    /**
     * @return list<string>
     */
    public function allowedTipos(): array
    {
        $flags = $this->flags();

        return array_values(array_filter([
            $flags['allow_tipo_conquistadores'] ? 'conquistadores' : null,
            $flags['allow_tipo_aventureros'] ? 'aventureros' : null,
            $flags['allow_tipo_guias'] ? 'guias_mayores' : null,
        ]));
    }

    private function persistAccessCode(string $code): string
    {
        $settings = $this->settings();
        $stored = is_array($settings->public_form) ? $settings->public_form : [];
        $stored['access_code'] = $code;
        $settings->public_form = $stored;
        $settings->save();

        return $code;
    }

    /**
     * El formulario público es de la plataforma: quien abre el enlace no tiene
     * organización. Si el código quedó en un tenant (admin con club activo),
     * se recupera para que el enlace vuelva a funcionar.
     */
    private function settings(): AppSetting
    {
        $platform = AppSetting::platform();
        $form = is_array($platform->public_form) ? $platform->public_form : [];
        if ($this->normalizeAccessCode((string) ($form['access_code'] ?? '')) !== '') {
            return $platform;
        }

        $this->promoteTenantPublicForm($platform);

        return $platform;
    }

    private function promoteTenantPublicForm(AppSetting $platform): void
    {
        $tenants = AppSetting::query()
            ->whereNotNull('organizacion_id')
            ->whereNotNull('public_form')
            ->orderBy('id')
            ->get(['public_form']);

        foreach ($tenants as $row) {
            $form = is_array($row->public_form) ? $row->public_form : [];
            $code = $this->normalizeAccessCode((string) ($form['access_code'] ?? ''));
            if ($code === '') {
                continue;
            }

            $form['access_code'] = $code;
            $platform->public_form = array_merge($this->defaults(), $form);
            $platform->save();

            return;
        }
    }

    private function normalizeAccessCode(string $code): string
    {
        $code = strtolower(trim($code));
        $code = preg_replace('/[^a-z0-9-]/', '', $code) ?? '';

        return substr($code, 0, 64);
    }

    public function allows(string $key): bool
    {
        return (bool) ($this->flags()[$key] ?? false);
    }
}
