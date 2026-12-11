<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Services\ClubesTenantAccess;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Settings\Services\MailSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccountMailService
{
    public function __construct(
        private readonly MailSettingsService $mailSettings,
        private readonly BrandedMailView $brandedMail,
    ) {}

    public function sendPasswordReset(string $email): void
    {
        $this->requestPasswordReset($email, null);
    }

    /**
     * @return array{email: string, email_masked: string, sent: bool}
     */
    public function requestPasswordReset(?string $email, ?string $identificacion, ?int $organizacionId = null): array
    {
        $user = $this->findUserForRecovery($email, $identificacion);
        if (! $user) {
            throw ValidationException::withMessages([
                'lookup' => [$this->missingAccountMessage($email, $identificacion)],
            ]);
        }

        $tenant = app(ClubesTenantAccess::class);
        $fromUser = $tenant->organizationIdForUser($user);
        if ($fromUser) {
            $organizacionId = $fromUser;
        } elseif ($organizacionId) {
            $tenant->assertInTenant($organizacionId);
        } else {
            $organizacionId = $tenant->rootId();
        }

        $this->ensureConfigured($organizacionId);
        $this->mailSettings->applyForOrganization($organizacionId);

        $broker = Password::broker();
        if ($broker->getRepository()->recentlyCreatedToken($user)) {
            throw ValidationException::withMessages([
                'email' => ['Espera un momento antes de pedir otro enlace.'],
            ]);
        }

        $user->sendPasswordResetNotification($broker->createToken($user));

        return [
            'email' => $user->email,
            'email_masked' => $this->maskEmail($user->email),
            'sent' => true,
        ];
    }

    /**
     * @return array{token: string, user: User}|null
     */
    public function resetPassword(array $data): ?array
    {
        $this->mailSettings->apply();
        $issued = null;

        $status = Password::reset(
            [
                'email' => $data['email'],
                'token' => $data['token'],
                'password' => $data['password'],
                'password_confirmation' => $data['password_confirmation'] ?? $data['password'],
            ],
            function (User $user, string $password) use (&$issued): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
                $fresh = $user->fresh() ?? $user;
                $orgId = app(ClubesTenantAccess::class)->organizationIdForUser($fresh);
                if ($orgId) {
                    $fresh = app(SessionContextService::class)->pinOrganization($fresh, $orgId);
                }
                if (request()?->header('X-Clubes-Client') === 'clubes') {
                    $issued = [
                        'token' => $fresh->createToken('api')->plainTextToken,
                        'user' => $fresh,
                    ];
                }
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => ['El enlace no es válido o ya expiró.'],
            ]);
        }

        return $issued;
    }

    public function sendVerification(User $user, ?int $organizacionId = null): bool
    {
        if ($user->email_verified_at) {
            return false;
        }

        $organizacionId = $this->resolveMailOrganizationId($user, $organizacionId);
        if ($organizacionId) {
            if (! $this->mailSettings->isConfiguredFor($organizacionId)) {
                return false;
            }
            $this->mailSettings->applyForOrganization($organizacionId);
        } else {
            if (! $this->mailSettings->isConfigured()) {
                return false;
            }
            $this->mailSettings->apply();
        }

        $layout = $this->brandedMail->layout($organizacionId);
        $brand = $layout['brandName'] ?? 'ProjectJA';
        $url = $this->verificationUrl($user);
        Mail::send('emails.branded-panel', [
            ...$layout,
            'title' => 'Confirma tu cuenta',
            'userName' => $user->name ?: 'amigo',
            'intro' => $this->isClubesClient()
                ? 'Confirma tu correo para activar tu cuenta. Mientras no lo hagas, permanecerá inactiva.'
                : 'Recibes este correo para confirmar tu cuenta de ProjectJA. Pulsa el botón para activarla. Si no lo haces, la cuenta permanecerá inactiva.',
            'buttonLabel' => 'Confirmar cuenta',
            'url' => $url,
            'after' => 'Si no creaste esta cuenta, no es necesario realizar ninguna otra acción. Si no encuentras este correo, revisa la bandeja de spam.',
        ], function ($message) use ($user, $brand) {
            $message->to($user->email)->subject($brand.' · Confirma tu cuenta');
        });

        return true;
    }

    public function trySendVerification(User $user): void
    {
        try {
            $this->sendVerification($user);
        } catch (\Throwable) {
            // El registro no debe fallar si SMTP no responde.
        }
    }

    public function trySendApprovedNotice(User $user): void
    {
        try {
            $this->sendApprovedNotice($user);
        } catch (\Throwable) {
        }
    }

    public function trySendInscripcionPublica(
        string $email,
        string $name,
        Event $event,
        EventoInscripcion $inscripcion,
        bool $createdUser,
    ): void {
        try {
            $this->sendInscripcionPublica($email, $name, $event, $inscripcion, $createdUser);
        } catch (\Throwable) {
            // El registro no debe fallar si SMTP no responde.
        }
    }

    public function sendInscripcionPublica(
        string $email,
        string $name,
        Event $event,
        EventoInscripcion $inscripcion,
        bool $createdUser,
    ): void {
        if (! $this->mailSettings->isConfigured()) {
            return;
        }

        $this->mailSettings->apply();
        $total = number_format((float) ($inscripcion->total_declarado ?? 0), 0, ',', '.');
        $intro = $createdUser
            ? "Recibimos tu inscripción a {$event->name}. El total declarado es \$ {$total}. Confirma tu cuenta con el enlace de verificación y te avisaremos por este correo cuando se revise."
            : "Recibimos tu inscripción a {$event->name}. El total declarado es \$ {$total}. Te enviaremos el seguimiento de la revisión a este correo.";
        $url = $createdUser
            ? rtrim((string) config('app.frontend_url'), '/').'/login'
            : rtrim((string) config('app.frontend_url'), '/').'/eventos-publicos';

        Mail::send('emails.branded-panel', [
            ...$this->brandedMail->layout(),
            'title' => 'Inscripción recibida',
            'userName' => $name ?: 'amigo',
            'intro' => $intro,
            'buttonLabel' => $createdUser ? 'Ir a iniciar sesión' : 'Ver eventos',
            'url' => $url,
            'after' => 'Si no te inscribiste, puedes ignorar este mensaje. Si no encuentras este correo, revisa la bandeja de spam.',
        ], function ($message) use ($email, $event) {
            $message->to($email)->subject('ProjectJA · Inscripción a '.$event->name);
        });
    }

    public function sendApprovedNotice(User $user): void
    {
        if (! $this->mailSettings->isConfigured()) {
            return;
        }

        $this->mailSettings->apply();
        $login = rtrim((string) config('app.frontend_url'), '/').'/login';
        $verified = (bool) $user->email_verified_at;
        Mail::send('emails.branded-panel', [
            ...$this->brandedMail->layout(),
            'title' => 'Solicitud aprobada',
            'userName' => $user->name ?: 'amigo',
            'intro' => $verified
                ? 'Tu solicitud fue aprobada. Ya puedes iniciar sesión en ProjectJA.'
                : 'Tu solicitud fue aprobada. Confirma tu correo para activar la cuenta.',
            'buttonLabel' => $verified ? 'Iniciar sesión' : 'Confirmar cuenta',
            'url' => $verified ? $login : $this->verificationUrl($user),
            'after' => $verified
                ? 'Si no solicitaste esta cuenta, no es necesario realizar ninguna otra acción.'
                : 'Si no encuentras este correo, revisa la bandeja de spam.',
        ], function ($message) use ($user) {
            $message->to($user->email)->subject('ProjectJA · Solicitud aprobada');
        });
    }

    public function verify(int $userId, string $hash): User
    {
        $user = User::query()->findOrFail($userId);
        if (! hash_equals(sha1($user->email), $hash)) {
            throw ValidationException::withMessages([
                'hash' => ['El enlace de confirmación no es válido.'],
            ]);
        }

        if (! $user->email_verified_at) {
            $this->markVerified($user);
        }

        return $user;
    }

    public function confirmPending(string $email, string $identificacion): User
    {
        $user = $this->findUserByEmail($email);
        $persona = $user?->persona;
        $given = $this->normalizeIdentificacion($identificacion);
        $stored = $persona ? $this->normalizeIdentificacion((string) $persona->identificacion) : '';
        if (! $user || ! $persona || $given === '' || ! hash_equals($stored, $given)) {
            throw ValidationException::withMessages([
                'email' => ['No pudimos confirmar la cuenta. Revisa el correo y la identificación.'],
            ]);
        }

        if (! $user->email_verified_at) {
            $this->markVerified($user);
        }

        return $user->fresh() ?? $user;
    }

    public function verifyCode(string $email, string $code): User
    {
        $user = User::query()->where('email', $email)->first();
        $valid = $user
            && ! $user->email_verified_at
            && filled($user->email_verification_code_hash)
            && $user->email_verification_expires_at?->isFuture()
            && Hash::check($code, $user->email_verification_code_hash);

        if (! $valid) {
            throw ValidationException::withMessages([
                'code' => ['El código no es válido o ya expiró.'],
            ]);
        }

        $this->markVerified($user);

        return $user;
    }

    /**
     * @return array{email: string, email_masked: string, sent: bool}
     */
    public function updatePendingEmail(string $currentEmail, string $identificacion, string $newEmail): array
    {
        $user = User::query()
            ->where('email', trim($currentEmail))
            ->whereNull('email_verified_at')
            ->first();
        $persona = $user?->persona;
        if (! $user || ! $persona || trim((string) $persona->identificacion) !== trim($identificacion)) {
            throw ValidationException::withMessages([
                'email' => ['No pudimos actualizar el correo. Revisa el correo actual y la identificación.'],
            ]);
        }

        $newEmail = strtolower(trim($newEmail));
        if (User::query()->where('email', $newEmail)->where('id', '!=', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'new_email' => ['Ya existe una cuenta con este correo.'],
            ]);
        }

        $user->forceFill(['email' => $newEmail])->save();
        $persona->forceFill(['correo' => $newEmail])->save();

        $this->ensureConfigured();
        $this->sendVerification($user->fresh() ?? $user);

        return [
            'email' => $newEmail,
            'email_masked' => $this->maskEmail($newEmail),
            'sent' => true,
        ];
    }

    public function resend(string $email): void
    {
        $user = User::query()->where('email', $email)->first();
        if (! $user || $user->email_verified_at) {
            return;
        }

        $this->trySendVerification($user);
    }

    /**
     * @return array{email: string, email_masked: string, already_verified: bool, sent: bool}
     */
    public function recover(?string $email, ?string $identificacion): array
    {
        $user = $this->findUserForRecovery($email, $identificacion);
        if (! $user) {
            throw ValidationException::withMessages([
                'lookup' => [$this->missingAccountMessage($email, $identificacion)],
            ]);
        }

        $payload = [
            'email' => $user->email,
            'email_masked' => $this->maskEmail($user->email),
            'already_verified' => (bool) $user->email_verified_at,
            'sent' => false,
        ];

        if ($user->email_verified_at) {
            return $payload;
        }

        $this->ensureConfigured();

        try {
            $this->sendVerification($user);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'email' => ['No se pudo enviar el correo de verificación.'],
            ]);
        }

        $payload['sent'] = true;

        return $payload;
    }

    private function findUserForRecovery(?string $email, ?string $identificacion): ?User
    {
        if (filled($email)) {
            return $this->findUserByEmail($email);
        }

        if (! filled($identificacion)) {
            return null;
        }

        return $this->userForPersona($this->findPersonaByIdentificacion($identificacion));
    }

    private function findUserByEmail(string $email): ?User
    {
        $needle = Str::lower(trim($email));

        return User::query()->whereRaw('LOWER(email) = ?', [$needle])->first();
    }

    private function findPersonaByIdentificacion(string $identificacion): ?Persona
    {
        $raw = trim($identificacion);
        $normalized = $this->normalizeIdentificacion($raw);
        if ($raw === '' || $normalized === '') {
            return null;
        }

        return Persona::query()
            ->where(function ($query) use ($raw, $normalized) {
                $query->where('identificacion', $raw)
                    ->orWhereRaw(
                        'LOWER(REPLACE(REPLACE(REPLACE(identificacion, ".", ""), "-", ""), " ", "")) = ?',
                        [$normalized],
                    );
            })
            ->first();
    }

    private function userForPersona(?Persona $persona): ?User
    {
        return $persona?->user;
    }

    private function missingAccountMessage(?string $email, ?string $identificacion): string
    {
        if (filled($identificacion)) {
            $persona = $this->findPersonaByIdentificacion($identificacion);
            if ($persona && ! $persona->user) {
                return 'Encontramos tu ficha, pero aún no tiene cuenta de acceso. Pide al director que te asigne usuario o contraseña.';
            }
        }

        return 'No encontramos una cuenta con esos datos.';
    }

    private function normalizeIdentificacion(string $value): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    public function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        $local = $parts[0] ?? '';
        $domain = $parts[1] ?? '';
        $keep = min(2, max(1, strlen($local) - 1));
        $localMasked = substr($local, 0, $keep).str_repeat('*', max(1, strlen($local) - $keep));
        $dot = strrpos($domain, '.');
        if ($dot === false) {
            return $localMasked.'@'.str_repeat('*', max(1, strlen($domain)));
        }

        $name = substr($domain, 0, $dot);
        $tld = substr($domain, $dot);
        $nameKeep = min(1, strlen($name));

        return $localMasked.'@'.substr($name, 0, $nameKeep).str_repeat('*', max(1, strlen($name) - $nameKeep)).$tld;
    }

    private function markVerified(User $user): void
    {
        $user->forceFill([
            'email_verified_at' => now(),
            'email_verification_code_hash' => null,
            'email_verification_expires_at' => null,
        ]);
        if ($this->shouldActivateOnVerify($user)) {
            $user->is_active = true;
        }
        $user->save();
    }

    private function shouldActivateOnVerify(User $user): bool
    {
        if ($user->clubs()->where('clubes.is_active', true)->exists()) {
            return true;
        }

        return $this->isClubesClient() && filled($user->active_organizacion_id);
    }

    private function verificationUrl(User $user): string
    {
        return $this->frontUrl().'/confirmar-cuenta?id='.$user->id.'&hash='.sha1($user->email);
    }

    private function frontUrl(): string
    {
        $request = request();
        if ($request instanceof Request && $this->isClubesClient()) {
            $origin = $request->headers->get('Origin');
            if (is_string($origin) && $origin !== '') {
                return rtrim($origin, '/');
            }
        }

        return rtrim((string) config('app.frontend_url'), '/');
    }

    private function resolveMailOrganizationId(User $user, ?int $organizacionId): ?int
    {
        if (! $this->isClubesClient()) {
            return $organizacionId;
        }

        return $organizacionId
            ?: app(ClubesTenantAccess::class)->organizationIdForUser($user);
    }

    private function isClubesClient(): bool
    {
        $request = request();

        return $request instanceof Request
            && $request->header('X-Clubes-Client') === 'clubes';
    }

    private function ensureConfigured(?int $organizacionId = null): void
    {
        $ready = $organizacionId
            ? $this->mailSettings->isConfiguredFor($organizacionId)
            : $this->mailSettings->isConfigured();
        if (! $ready) {
            throw ValidationException::withMessages([
                'email' => ['El envío de correo no está configurado. Avísale al administrador.'],
            ]);
        }
    }
}
