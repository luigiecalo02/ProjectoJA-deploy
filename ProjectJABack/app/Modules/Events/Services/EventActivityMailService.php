<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Auth\Services\BrandedMailView;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoEvidencia;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Settings\Services\MailSettingsService;
use App\Modules\Users\Models\Role;
use Illuminate\Support\Facades\Mail;

final class EventActivityMailService
{
    public function __construct(
        private readonly MailSettingsService $mailSettings,
        private readonly BrandedMailView $brandedMail,
        private readonly EventParticipationService $participation,
    ) {}

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyEvidenceSaved(User $director, Event $actividad, EventoEvidencia $evidencia): array
    {
        $orgId = (int) ($evidencia->organizacion_id ?: $director->active_organizacion_id);
        $club = Organizacion::query()->find($orgId);
        $link = $this->evidenceLink($evidencia);
        $clubName = $club?->nombre ?: 'el club';
        $detail = $this->evidenceDetail($evidencia, $link);

        $recipients = [];
        $this->pushRecipient($recipients, 'director', $director->email, $director->name);
        foreach ($this->judgeRecipients($actividad) as $judge) {
            $this->pushRecipient($recipients, 'juez', $judge['email'], $judge['name']);
        }
        $backup = $this->backupAddress($actividad);
        if ($backup) {
            $this->pushRecipient($recipients, 'respaldo', $backup, 'Respaldo');
        }

        return $this->sendAll(
            $actividad,
            $recipients,
            'Evidencia registrada',
            function (array $recipient) use ($clubName, $actividad, $detail, $link) {
                if ($recipient['rol'] === 'director') {
                    return [
                        'intro' => 'Registraste la evidencia de <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                        'button' => 'Abrir evidencia',
                        'url' => $link,
                        'after' => 'Conserva este correo como constancia del enlace o archivo que quedó registrado.',
                    ];
                }

                if ($recipient['rol'] === 'juez') {
                    return [
                        'intro' => 'El club <strong>'.e($clubName).'</strong> subió una evidencia en <strong>'.e($actividad->name).'</strong>. '.$detail,
                        'button' => 'Revisar evidencia',
                        'url' => $link,
                        'after' => 'Entra al panel de juez para revisar y calificar esta actividad.',
                    ];
                }

                return [
                    'intro' => 'Respaldo de evidencia: el club <strong>'.e($clubName).'</strong> registró material en <strong>'.e($actividad->name).'</strong>. '.$detail,
                    'button' => 'Abrir evidencia',
                    'url' => $link,
                    'after' => 'Este mensaje queda como copia de respaldo de la evidencia montada.',
                ];
            },
        );
    }

    /**
     * @param  array<string, mixed>  $calificacion
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyScoreSaved(User $judge, Event $actividad, int $organizacionId, array $calificacion): array
    {
        $club = Organizacion::query()->find($organizacionId);
        $clubName = $club?->nombre ?: 'el club';
        $score = $calificacion['puntaje_obtenido'] ?? null;
        $obs = trim((string) ($calificacion['observaciones'] ?? ''));
        $detail = 'Puntaje: <strong>'.e((string) $score).'</strong>.';
        if ($obs !== '') {
            $detail .= ' Observación: '.e($obs);
        }

        $recipients = [];
        foreach ($this->directorRecipients($organizacionId) as $director) {
            $this->pushRecipient($recipients, 'director', $director['email'], $director['name']);
        }

        return $this->sendAll(
            $actividad,
            $recipients,
            'Calificación registrada',
            fn () => [
                'intro' => 'Ya calificaron <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                'button' => 'Ver participación',
                'url' => $this->participationUrl($actividad),
                'after' => 'Revisa el puntaje y la observación del juez en la ficha de participación.',
            ],
        );
    }

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyDirectorWithoutScore(
        User $judge,
        Event $actividad,
        int $organizacionId,
        ?string $observaciones,
    ): array {
        $club = Organizacion::query()->find($organizacionId);
        $clubName = $club?->nombre ?: 'el club';
        $obs = trim((string) $observaciones);
        $detail = $obs !== ''
            ? 'Mensaje del juez: '.e($obs)
            : 'El juez te envió un aviso sobre esta actividad.';

        $recipients = [];
        foreach ($this->directorRecipients($organizacionId) as $director) {
            $this->pushRecipient($recipients, 'director', $director['email'], $director['name']);
        }

        return $this->sendAll(
            $actividad,
            $recipients,
            'Aviso del juez',
            fn () => [
                'intro' => 'El juez envió un aviso sobre <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                'button' => 'Ver participación',
                'url' => $this->participationUrl($actividad),
                'after' => 'Este aviso no incluye calificación. Revisa la actividad en la ficha de participación.',
            ],
        );
    }

    /**
     * @param  list<array{rol: string, email: string, name: string}>  $recipients
     * @param  callable(array{rol: string, email: string, name: string}): array{intro: string, button: string, url: string, after: string}  $content
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    private function sendAll(Event $actividad, array $recipients, string $subject, callable $content): array
    {
        $orgId = $actividad->organizacion_id ? (int) $actividad->organizacion_id : null;
        $configured = $this->mailSettings->isConfiguredFor($orgId);
        if ($configured) {
            $this->mailSettings->applyForOrganization($orgId);
        }

        $layout = $this->brandedMail->layout($orgId);
        $brand = $layout['brandName'] ?? 'ProjectJA';
        $out = [];

        foreach ($recipients as $recipient) {
            if (! $configured) {
                $out[] = [
                    'rol' => $recipient['rol'],
                    'email' => $recipient['email'],
                    'enviado' => false,
                    'motivo' => 'El correo SMTP aún no está configurado.',
                ];
                continue;
            }

            $mail = $content($recipient);
            try {
                Mail::send('emails.branded-panel', [
                    ...$layout,
                    'title' => $subject,
                    'userName' => $recipient['name'] ?: '',
                    'intro' => $mail['intro'],
                    'buttonLabel' => $mail['button'],
                    'url' => $mail['url'] ?: $this->participationUrl($actividad),
                    'after' => $mail['after'],
                ], function ($message) use ($recipient, $brand, $subject) {
                    $message->to($recipient['email'])->subject($brand.' · '.$subject);
                });
                $out[] = [
                    'rol' => $recipient['rol'],
                    'email' => $recipient['email'],
                    'enviado' => true,
                    'motivo' => null,
                ];
            } catch (\Throwable) {
                $out[] = [
                    'rol' => $recipient['rol'],
                    'email' => $recipient['email'],
                    'enviado' => false,
                    'motivo' => 'No se pudo enviar el correo.',
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{rol: string, email: string, name: string}>  $recipients
     */
    private function pushRecipient(array &$recipients, string $rol, ?string $email, ?string $name): void
    {
        $email = strtolower(trim((string) $email));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        foreach ($recipients as $existing) {
            if ($existing['email'] === $email) {
                return;
            }
        }

        $recipients[] = [
            'rol' => $rol,
            'email' => $email,
            'name' => trim((string) $name),
        ];
    }

    /**
     * @return list<array{email: string, name: string}>
     */
    private function judgeRecipients(Event $actividad): array
    {
        [$jueces] = $actividad->resolveEffectiveJueces();
        $out = [];
        foreach ($jueces as $juez) {
            $out[] = [
                'email' => (string) $juez->email,
                'name' => (string) $juez->name,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{email: string, name: string}>
     */
    private function directorRecipients(int $organizacionId): array
    {
        $roleIds = Role::query()->whereIn('name', ['director', 'subdirector'])->pluck('id');
        $personaIds = PersonaOrganizacion::query()
            ->where('organizacion_id', $organizacionId)
            ->where('estado', true)
            ->whereHas('rolesAsignados', fn ($query) => $query->whereIn('rol_id', $roleIds))
            ->pluck('persona_id');

        $out = [];
        foreach (User::query()->whereIn('persona_id', $personaIds)->get(['id', 'name', 'email', 'persona_id']) as $user) {
            $out[] = [
                'email' => (string) $user->email,
                'name' => (string) $user->name,
            ];
        }

        foreach (Persona::query()->whereIn('id', $personaIds)->get(['id', 'nombre1', 'apellido1', 'correo']) as $persona) {
            $out[] = [
                'email' => (string) $persona->correo,
                'name' => trim($persona->nombre1.' '.$persona->apellido1),
            ];
        }

        return $out;
    }

    private function backupAddress(Event $actividad): ?string
    {
        $config = $this->mailSettings->publicConfig();
        $email = strtolower(trim((string) ($config['backup_address'] ?? '')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function evidenceLink(EventoEvidencia $evidencia): string
    {
        $url = trim((string) $evidencia->url);
        if ($url !== '') {
            return $url;
        }

        return $this->participationUrl($evidencia->evento ?? Event::query()->find($evidencia->evento_id));
    }

    private function evidenceDetail(EventoEvidencia $evidencia, string $link): string
    {
        $parts = ['Tipo: <strong>'.e((string) $evidencia->tipo).'</strong>.'];
        if ($link !== '') {
            $parts[] = 'Enlace: <a href="'.e($link).'">'.e($link).'</a>.';
        }
        $descripcion = trim((string) $evidencia->descripcion);
        if ($descripcion !== '') {
            $parts[] = 'Descripción: '.e($descripcion);
        }

        return implode(' ', $parts);
    }

    private function participationUrl(?Event $actividad): string
    {
        if (! $actividad) {
            return rtrim((string) config('app.frontend_url', config('app.url')), '/');
        }

        $root = $this->participation->resolveRoot($actividad);
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        return $base.'/events/'.$root->id.'/participate';
    }
}
