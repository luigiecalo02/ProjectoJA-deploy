<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Auth\Services\BrandedMailView;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoEvidencia;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionComprobante;
use App\Modules\Events\Models\EventoInscripcionMovimiento;
use App\Modules\Events\Models\EventoInscripcionPersona;
use App\Modules\Events\Models\EventoValorComprobante;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Settings\Services\MailSettingsService;
use App\Modules\Shared\Services\PublicFileService;
use App\Modules\Terrains\Services\AsignacionLoteService;
use App\Modules\Users\Models\Role;
use Illuminate\Support\Facades\Mail;

final class EventActivityMailService
{
    public function __construct(
        private readonly MailSettingsService $mailSettings,
        private readonly BrandedMailView $brandedMail,
        private readonly EventParticipationService $participation,
        private readonly PublicFileService $files,
        private readonly AsignacionLoteService $asignacionesLote,
    ) {}

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyEvidenceSaved(User $director, Event $actividad, EventoEvidencia $evidencia): array
    {
        $orgId = (int) ($evidencia->organizacion_id ?: $director->active_organizacion_id);
        $club = Organizacion::query()->find($orgId);
        $clubName = $club?->nombre ?: 'el club';
        $detail = $this->evidenceDetail($evidencia);
        $extraHtml = $this->extraBoxHtml(
            $this->evidencePublicUrl($evidencia),
            $evidencia->descripcion,
            'Enlace de la evidencia',
            'Comentario',
        );
        $judgeUrl = $this->judgeUrl($actividad, $orgId);
        $participateUrl = $this->participateUrl($actividad);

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
            $this->clubActivitySubject($actividad, 'Evidencias', $clubName),
            function (array $recipient) use ($clubName, $actividad, $detail, $extraHtml, $judgeUrl, $participateUrl) {
                if ($recipient['rol'] === 'director') {
                    return [
                        'intro' => 'Registraste la evidencia de <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                        'extraHtml' => $extraHtml,
                        'button' => 'Modificar evidencia',
                        'url' => $participateUrl,
                        'after' => 'Entra a la ficha de participación para revisar o cambiar esta evidencia.',
                    ];
                }

                if ($recipient['rol'] === 'juez') {
                    return [
                        'intro' => 'El club <strong>'.e($clubName).'</strong> subió una evidencia en <strong>'.e($actividad->name).'</strong>. '.$detail,
                        'extraHtml' => $extraHtml,
                        'button' => 'Ingresar calificación',
                        'url' => $judgeUrl,
                        'after' => 'Entra al panel de juez para revisar la evidencia y calificar esta actividad.',
                    ];
                }

                return [
                    'intro' => 'Respaldo de evidencia: el club <strong>'.e($clubName).'</strong> registró material en <strong>'.e($actividad->name).'</strong>. '.$detail,
                    'extraHtml' => $extraHtml,
                    'button' => 'Ver participación',
                    'url' => $participateUrl,
                    'after' => 'Este mensaje queda como copia de respaldo de la evidencia montada.',
                ];
            },
        );
    }

    /**
     * Aviso al subir o reemplazar el comprobante de un subevento con valor.
     *
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyValorComprobanteSaved(
        User $actor,
        Event $actividad,
        EventoValorComprobante $comprobante,
    ): array {
        $orgId = (int) ($comprobante->organizacion_id ?: $actor->active_organizacion_id);
        $club = Organizacion::query()->find($orgId);
        $clubName = $club?->nombre ?: 'el club';
        $comprobante->loadMissing(['archivo', 'cuentaBancaria']);
        $valorTxt = $this->moneyHtml((float) $comprobante->valor);
        $cuenta = $comprobante->cuentaBancaria;
        $cuentaTxt = $cuenta
            ? trim(implode(' · ', array_filter([
                (string) ($cuenta->nombre ?? ''),
                (string) ($cuenta->banco ?? ''),
                (string) ($cuenta->numero_cuenta ?? ''),
            ], fn (string $value) => $value !== '')))
            : '';
        $path = trim((string) ($comprobante->archivo?->path ?? ''));
        $extraHtml = $this->extraBoxHtml(
            $path !== '' ? $this->files->url($path) : null,
            $cuentaTxt !== '' ? 'Cuenta: '.$cuentaTxt : null,
            'Comprobante de pago',
            'Cuenta consignada',
        );

        $recipients = $this->directorNoticeRecipients($orgId);
        $this->pushRecipient($recipients, 'director', $actor->email, $actor->name);
        foreach ($this->judgeRecipients($actividad) as $judge) {
            $this->pushRecipient($recipients, 'juez', $judge['email'], $judge['name']);
        }

        $participateUrl = $this->participateUrl($actividad);
        $judgeUrl = $this->judgeUrl($actividad, $orgId);

        return $this->sendAll(
            $actividad,
            $recipients,
            $this->clubActivitySubject($actividad, 'Comprobante', $clubName),
            function (array $recipient) use ($clubName, $actividad, $valorTxt, $extraHtml, $participateUrl, $judgeUrl) {
                if ($recipient['rol'] === 'juez') {
                    return [
                        'intro' => 'El club <strong>'.e($clubName).'</strong> subió un comprobante de <strong>'
                            .$valorTxt.'</strong> en <strong>'.e($actividad->name).'</strong>.',
                        'extraHtml' => $extraHtml,
                        'button' => 'Ver actividad',
                        'url' => $judgeUrl,
                        'after' => 'Revisa el comprobante de este subevento con valor.',
                    ];
                }

                return [
                    'intro' => 'Quedó registrado un comprobante de <strong>'.$valorTxt
                        .'</strong> en <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>.',
                    'extraHtml' => $extraHtml,
                    'button' => 'Ver participación',
                    'url' => $participateUrl,
                    'after' => 'Entra a la ficha de participación para revisar o reemplazar este comprobante.',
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
        $obs = trim((string) ($calificacion['observaciones'] ?? ''));
        $detail = $this->scoreDetailHtml($actividad, $calificacion);
        $extraHtml = $this->extraBoxHtml(null, $obs, '', 'Observación del juez');

        $recipients = $this->directorNoticeRecipients($organizacionId);

        return $this->sendAll(
            $actividad,
            $recipients,
            $this->clubActivitySubject($actividad, 'Evidencias', $clubName),
            fn () => [
                'intro' => 'Ya calificaron <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                'extraHtml' => $extraHtml,
                'button' => 'Ver participación',
                'url' => $this->participateUrl($actividad),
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
            ? 'El juez te envió este aviso:'
            : 'El juez te envió un aviso sobre esta actividad.';
        $extraHtml = $this->extraBoxHtml(null, $obs, '', 'Observación del juez');

        $recipients = $this->directorNoticeRecipients($organizacionId);

        return $this->sendAll(
            $actividad,
            $recipients,
            $this->clubActivitySubject($actividad, 'Evidencias', $clubName),
            fn () => [
                'intro' => 'El juez envió un aviso sobre <strong>'.e($actividad->name).'</strong> para <strong>'.e($clubName).'</strong>. '.$detail,
                'extraHtml' => $extraHtml,
                'button' => 'Ver participación',
                'url' => $this->participateUrl($actividad),
                'after' => 'Este aviso no incluye calificación. Revisa la actividad en la ficha de participación.',
            ],
        );
    }

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyInscripcionSaved(
        ?User $actor,
        Event $event,
        EventoInscripcion $inscripcion,
        ?EventoInscripcionComprobante $comprobante = null,
    ): array {
        $root = $this->participation->resolveRoot($event);
        $orgId = (int) ($inscripcion->organizacion_id ?: 0);
        $club = $orgId > 0 ? Organizacion::query()->find($orgId) : null;
        $clubName = $club?->nombre ?: 'el inscrito';
        $extraHtml = $this->inscripcionAbonoExtraHtml($inscripcion, $comprobante);
        $revisionUrl = $this->frontendBase().'/events/'.$root->id.'/inscripciones-revision';
        $enrollUrl = $this->frontendBase().'/events/'.$root->id.'/enroll'.(
            $inscripcion->id ? '?inscripcion_id='.(int) $inscripcion->id : ''
        );
        $pagoTxt = $this->inscripcionPagoResumen($inscripcion, $comprobante);
        $esMovimiento = $inscripcion->movimientos()->count() > 1;
        $recipients = $this->inscripcionNoticeRecipients($orgId, $root);

        return $this->sendAll(
            $root,
            $recipients,
            $this->clubActivitySubject($root, 'Inscripcion', $clubName),
            function (array $recipient) use ($clubName, $root, $extraHtml, $revisionUrl, $enrollUrl, $pagoTxt, $esMovimiento, $comprobante) {
                if ($recipient['rol'] === 'director') {
                    return [
                        'intro' => $this->inscripcionDirectorIntro($clubName, $root->name, $pagoTxt, $esMovimiento, $comprobante !== null),
                        'extraHtml' => $extraHtml,
                        'button' => 'Ver inscripción',
                        'url' => $enrollUrl,
                        'after' => 'Entra a la inscripción para ver el pago, el comprobante y los cambios.',
                    ];
                }

                return [
                    'intro' => $this->inscripcionEncargadoIntro($clubName, $root->name, $pagoTxt, $esMovimiento, $comprobante !== null),
                    'extraHtml' => $extraHtml,
                    'button' => 'Revisar inscripción',
                    'url' => $revisionUrl,
                    'after' => 'Revisa el pago, el comprobante y los cambios en la revisión de inscripciones.',
                ];
            },
        );
    }

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyInscripcionAprobada(EventoInscripcion $inscripcion): array
    {
        $inscripcion->loadMissing(['evento', 'inscritoPor', 'organizacion', 'persona', 'eventoLote']);
        $event = $inscripcion->evento;
        if ($event === null) {
            return [];
        }

        $root = $this->participation->resolveRoot($event);
        $orgId = (int) ($inscripcion->organizacion_id ?: 0);
        $clubName = $inscripcion->organizacion?->nombre
            ?: ($inscripcion->persona?->full_name ?: 'tu inscripción');

        $puesto = null;
        if ($orgId > 0) {
            $turno = $this->asignacionesLote->turnoSeleccionLote((int) $root->id, $orgId);
            $rawPuesto = $turno['puesto'] ?? null;
            if ($rawPuesto !== null && (int) $rawPuesto > 0) {
                $puesto = (int) $rawPuesto;
            }
        }

        $loteTxt = trim(implode(' · ', array_filter([
            (string) ($inscripcion->eventoLote?->codigo ?? ''),
            (string) ($inscripcion->eventoLote?->nombre ?? ''),
        ], fn (string $value) => $value !== '')));

        $commentLines = [];
        if ($puesto !== null) {
            $commentLines[] = 'Número de turno: '.$puesto;
        }
        if ($loteTxt !== '') {
            $commentLines[] = 'Lote asignado: '.$loteTxt;
        }

        $distribucionUrl = $this->lotDistributionUrl($root);
        $extraHtml = $this->extraBoxHtml(
            $distribucionUrl,
            $commentLines === [] ? null : implode("\n", $commentLines),
            'Asignación de lotes',
            'Tu asignación',
        );
        $extraHtml .= $this->inscripcionPersonasTableHtml($inscripcion);

        $recipients = $this->inscripcionAprobadaRecipients($inscripcion);

        $after = $puesto !== null
            ? 'Ya puedes asignar el lote de tu club desde la plataforma. Quedaste en el número de turno '.$puesto.'.'
            : 'Ya puedes asignar el lote de tu club desde la plataforma.';

        return $this->sendAll(
            $root,
            $recipients,
            $this->clubActivitySubject($root, 'Inscripcion', $clubName),
            function (array $recipient) use ($clubName, $root, $extraHtml, $distribucionUrl, $after) {
                return [
                    'intro' => 'La inscripción de <strong>'.e($clubName).'</strong> en <strong>'.e($root->name).'</strong> ha sido aprobada.',
                    'extraHtml' => $extraHtml,
                    'button' => 'Asignar lote',
                    'url' => $distribucionUrl,
                    'after' => $after,
                ];
            },
        );
    }

    /**
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    public function notifyComprobanteSaved(
        ?User $actor,
        Event $event,
        EventoInscripcion $inscripcion,
        EventoInscripcionComprobante $comprobante,
    ): array {
        return $this->notifyInscripcionSaved($actor, $event, $inscripcion, $comprobante);
    }

    /**
     * @return list<array{email: string, name: string}>
     */
    public function clubDirectorContacts(int $organizacionId): array
    {
        $out = [];
        $seen = [];
        foreach ($this->directorRecipients($organizacionId, ['director']) as $director) {
            $email = strtolower(trim($director['email']));
            if ($email === '' || isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $out[] = [
                'email' => $email,
                'name' => $director['name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{rol: string, email: string, name: string}>
     */
    public function inscripcionAprobadaRecipients(EventoInscripcion $inscripcion): array
    {
        $inscripcion->loadMissing(['inscritoPor', 'persona']);
        $recipients = [];
        $encargado = $inscripcion->inscritoPor;
        $this->pushRecipient($recipients, 'encargado', $encargado?->email, $encargado?->name);
        if ($inscripcion->persona) {
            $this->pushRecipient(
                $recipients,
                'inscrito',
                $inscripcion->persona->correo,
                $inscripcion->persona->full_name,
            );
        }
        foreach ($this->directorRecipients((int) ($inscripcion->organizacion_id ?: 0), ['director']) as $director) {
            $this->pushRecipient($recipients, 'director', $director['email'], $director['name']);
        }

        return $recipients;
    }

    /**
     * @param  list<array{rol: string, email: string, name: string}>  $recipients
     * @param  callable(array{rol: string, email: string, name: string}): array{intro: string, button: string, url: string, after: string, extraHtml?: string}  $content
     * @return list<array{rol: string, email: string, enviado: bool, motivo: ?string}>
     */
    private function sendAll(Event $actividad, array $recipients, string $subject, callable $content): array
    {
        $orgId = $actividad->organizacion_id ? (int) $actividad->organizacion_id : null;
        $configured = $this->mailSettings->isConfiguredFor($orgId);
        if ($configured) {
            $this->mailSettings->applyForOrganization($orgId);
        }

        $layout = $this->brandedMail->eventLayout($actividad);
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
                    'extraHtml' => $mail['extraHtml'] ?? '',
                    'buttonLabel' => $mail['button'],
                    'url' => $mail['url'] ?: $this->participateUrl($actividad),
                    'after' => $mail['after'],
                ], function ($message) use ($recipient, $subject) {
                    $message->to($recipient['email'])->subject($subject);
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
    private function coordinatorRecipients(Event $actividad): array
    {
        $root = $this->participation->resolveRoot($actividad);
        $out = [];
        foreach ($root->ownCoordinadores() as $coordinator) {
            $out[] = [
                'email' => (string) $coordinator->email,
                'name' => (string) $coordinator->name,
            ];
        }

        return $out;
    }

    /**
     * Destinatarios del aviso o de la calificación: solo el director del club.
     *
     * @return list<array{rol: string, email: string, name: string}>
     */
    public function directorNoticeRecipients(int $organizacionId): array
    {
        $recipients = [];
        foreach ($this->directorRecipients($organizacionId, ['director']) as $director) {
            $this->pushRecipient($recipients, 'director', $director['email'], $director['name']);
        }

        return $recipients;
    }

    /**
     * Destinatarios del aviso de inscripción: director del club y coordinadores del evento.
     *
     * @return list<array{rol: string, email: string, name: string}>
     */
    public function inscripcionNoticeRecipients(int $organizacionId, Event $event): array
    {
        $root = $this->participation->resolveRoot($event);
        $recipients = [];
        foreach ($this->directorRecipients($organizacionId, ['director']) as $director) {
            $this->pushRecipient($recipients, 'director', $director['email'], $director['name']);
        }
        foreach ($this->coordinatorRecipients($root) as $coordinator) {
            $this->pushRecipient($recipients, 'encargado', $coordinator['email'], $coordinator['name']);
        }

        return $recipients;
    }

    /**
     * @param  list<string>  $roleNames
     * @return list<array{email: string, name: string}>
     */
    private function directorRecipients(int $organizacionId, array $roleNames = ['director', 'subdirector']): array
    {
        if ($organizacionId <= 0 || $roleNames === []) {
            return [];
        }

        $roleIds = Role::query()->whereIn('name', $roleNames)->pluck('id');
        $personaIds = PersonaOrganizacion::query()
            ->where('organizacion_id', $organizacionId)
            ->where('estado', true)
            ->whereHas('rolesAsignados', fn ($query) => $query->whereIn('rol_id', $roleIds))
            ->pluck('persona_id');

        $out = [];
        $linkedPersonaIds = [];
        foreach (User::query()->whereIn('persona_id', $personaIds)->get(['id', 'name', 'email', 'persona_id']) as $user) {
            $out[] = [
                'email' => (string) $user->email,
                'name' => (string) $user->name,
            ];
            $linkedPersonaIds[(int) $user->persona_id] = true;
        }

        foreach (Persona::query()->whereIn('id', $personaIds)->get(['id', 'nombre1', 'apellido1', 'correo']) as $persona) {
            if (isset($linkedPersonaIds[(int) $persona->id])) {
                continue;
            }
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

    /**
     * @param  array<string, mixed>  $calificacion
     */
    private function scoreDetailHtml(Event $actividad, array $calificacion): string
    {
        $total = $calificacion['puntaje_obtenido'] ?? null;
        $parts = [];
        $base = (float) ($calificacion['puntos_participacion'] ?? $actividad->participationBasePoints());
        if ($actividad->puntaje_por_participar && $base > 0) {
            $parts[] = 'Puntaje por participar: <strong>'.$this->formatPoints($base).'</strong>';
            $penalty = (float) ($calificacion['puntos_penalizacion_aplicada'] ?? 0);
            if ($penalty > 0) {
                $parts[] = 'Penalización por entrega tardía: <strong>−'.$this->formatPoints($penalty).'</strong>';
            }
            $criteria = (float) ($calificacion['puntos_criterios'] ?? 0);
            if ($criteria > 0) {
                $parts[] = 'Criterios adicionales: <strong>+'.$this->formatPoints($criteria).'</strong>';
            }
            $neta = (float) ($calificacion['puntos_participacion_neta'] ?? max(0, $base - $penalty));
            $total = $neta + $criteria;
        }
        $parts[] = 'Total: <strong>'.$this->formatPoints($total).'</strong>';

        return implode('. ', $parts).'.';
    }

    private function formatPoints(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $number = round((float) $value, 2);
        if (abs($number - round($number)) < 0.001) {
            return (string) (int) round($number);
        }

        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function evidenceDetail(EventoEvidencia $evidencia): string
    {
        return 'Tipo: <strong>'.e((string) $evidencia->tipo).'</strong>.';
    }

    private function evidencePublicUrl(EventoEvidencia $evidencia): ?string
    {
        $url = trim((string) $evidencia->url);
        if ($url !== '') {
            return $url;
        }

        $evidencia->loadMissing('file');
        $path = trim((string) ($evidencia->file?->path ?? ''));

        return $path !== '' ? $this->files->url($path) : null;
    }

    private function extraBoxHtml(?string $link, ?string $comment, string $linkLabel, string $commentLabel): string
    {
        $chunks = [];
        $link = trim((string) $link);
        if ($link !== '') {
            $safe = e($link);
            $chunks[] = '<p style="margin:0 0 6px;font-size:12px;color:#4b5b76;text-transform:uppercase;letter-spacing:0.4px;font-weight:700;">'
                .e($linkLabel).'</p>'
                .'<p style="margin:0 0 12px;"><a href="'.$safe.'" style="color:#0b2f6b;word-break:break-all;font-size:14px;">'.$safe.'</a></p>';
        }

        $comment = trim((string) $comment);
        if ($comment !== '') {
            $chunks[] = '<p style="margin:0 0 6px;font-size:12px;color:#4b5b76;text-transform:uppercase;letter-spacing:0.4px;font-weight:700;">'
                .e($commentLabel).'</p>'
                .'<p style="margin:0;white-space:pre-wrap;font-size:15px;line-height:1.55;color:#1f2a3d;">'.nl2br(e($comment)).'</p>';
        }

        if ($chunks === []) {
            return '';
        }

        return '<div style="margin:0 0 18px;padding:14px 16px;background:#f7f4ec;border:1px solid #eadfc4;border-radius:12px;">'
            .implode('', $chunks)
            .'</div>';
    }

    private function clubActivitySubject(Event $actividad, string $kind, string $clubName): string
    {
        $root = $this->participation->resolveRoot($actividad);
        $eventName = trim((string) $root->name) ?: 'Evento';
        $club = trim($clubName) !== '' ? trim($clubName) : 'Club';

        return $eventName.'-'.$kind.'-'.$club;
    }

    private function inscripcionPagoResumen(
        EventoInscripcion $inscripcion,
        ?EventoInscripcionComprobante $comprobante,
    ): string {
        if ($comprobante) {
            return $this->moneyHtml((float) $comprobante->valor);
        }

        $movimiento = $inscripcion->movimientos()->orderByDesc('numero')->first();
        if ($movimiento && (float) $movimiento->valor_diferencia > 0) {
            return $this->moneyHtml((float) $movimiento->valor_diferencia);
        }

        return $this->moneyHtml((float) ($inscripcion->total_declarado ?? 0));
    }

    private function inscripcionDirectorIntro(
        string $clubName,
        string $eventName,
        string $pagoTxt,
        bool $esMovimiento,
        bool $tieneComprobante,
    ): string {
        if ($tieneComprobante) {
            return 'Se registró un abono de <strong>'.$pagoTxt.'</strong> en la inscripción de <strong>'.e($clubName).'</strong> para <strong>'.e($eventName).'</strong>.';
        }

        return $esMovimiento
            ? 'Hay un movimiento nuevo en la inscripción de <strong>'.e($clubName).'</strong> en <strong>'.e($eventName).'</strong> por <strong>'.$pagoTxt.'</strong>.'
            : 'La inscripción de <strong>'.e($clubName).'</strong> en <strong>'.e($eventName).'</strong> quedó pendiente de revisión por <strong>'.$pagoTxt.'</strong>.';
    }

    private function inscripcionEncargadoIntro(
        string $clubName,
        string $eventName,
        string $pagoTxt,
        bool $esMovimiento,
        bool $tieneComprobante,
    ): string {
        if ($tieneComprobante) {
            return '<strong>'.e($clubName).'</strong> registró un abono de <strong>'.$pagoTxt.'</strong> en <strong>'.e($eventName).'</strong>.';
        }

        return $esMovimiento
            ? '<strong>'.e($clubName).'</strong> registró un movimiento en <strong>'.e($eventName).'</strong> por <strong>'.$pagoTxt.'</strong>.'
            : '<strong>'.e($clubName).'</strong> se inscribió en <strong>'.e($eventName).'</strong> por <strong>'.$pagoTxt.'</strong>.';
    }

    private function inscripcionAbonoExtraHtml(
        EventoInscripcion $inscripcion,
        ?EventoInscripcionComprobante $comprobante,
    ): string {
        $inscripcion->loadMissing(['movimientos']);
        $movimiento = $inscripcion->movimientos->sortByDesc('numero')->first();
        $pagoLines = [
            'Total inscripción: '.$this->moneyHtml((float) ($inscripcion->total_declarado ?? 0)),
        ];
        if ($movimiento) {
            $tipo = $movimiento->tipo === 'inicial' ? 'inicial' : 'modificación';
            $pagoLines[] = 'Movimiento #'.(int) $movimiento->numero.' ('.$tipo.'): '.$this->moneyHtml((float) $movimiento->valor_diferencia);
        }
        if ($comprobante) {
            $pagoLines[] = 'Abono del comprobante: '.$this->moneyHtml((float) $comprobante->valor);
        }

        $html = $this->extraBoxHtml(null, implode("\n", $pagoLines), '', 'Pago');
        $html .= $this->inscripcionResumenTableHtml(
            $movimiento?->cambios ?? [],
            $movimiento !== null && $movimiento->tipo !== EventoInscripcionMovimiento::TIPO_INICIAL,
        );

        if ($comprobante) {
            $comprobante->loadMissing(['archivo', 'cuentaBancaria']);
            $cuenta = $comprobante->cuentaBancaria;
            $cuentaTxt = $cuenta
                ? trim(implode(' · ', array_filter([
                    (string) $cuenta->nombre,
                    (string) $cuenta->banco,
                    (string) $cuenta->numero_cuenta,
                ])))
                : '';
            $html .= $this->extraBoxHtml(
                $this->files->url($comprobante->archivo?->path),
                $cuentaTxt !== '' ? $cuentaTxt : null,
                'Comprobante',
                'Cuenta consignada',
            );
        }

        return $html;
    }

    /**
     * @param  array<string, mixed>  $cambios
     */
    private function inscripcionResumenTableHtml(array $cambios, bool $esModificacion): string
    {
        $filas = $this->inscripcionResumenFilas($cambios);
        if ($filas === []) {
            return '';
        }

        $lead = $esModificacion
            ? 'Se muestran únicamente los cambios realizados y el nuevo valor que debes pagar.'
            : 'Revisa el detalle antes de confirmar la inscripción.';
        $totalLabel = $esModificacion ? 'Valor nuevo a pagar' : 'Total a pagar';
        $total = (float) ($cambios['resumen']['total'] ?? collect($filas)->sum('total'));

        $body = '';
        foreach ($filas as $fila) {
            $body .= $this->inscripcionResumenFilaHtml($fila);
        }

        return '<div style="margin:0 0 18px;overflow:hidden;border:1px solid #dbe3f0;border-radius:12px;background:#ffffff;">'
            .'<p style="margin:0;padding:14px 16px 4px;font-size:16px;font-weight:700;color:#0b2f6b;">Resumen</p>'
            .'<p style="margin:0;padding:0 16px 12px;font-size:13px;line-height:1.45;color:#5b6b82;">'.e($lead).'</p>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">'
            .'<thead><tr style="background:#f4f7fb;">'
            .$this->inscripcionResumenThHtml('Participante', 'left')
            .$this->inscripcionResumenThHtml('Valor inscripción')
            .$this->inscripcionResumenThHtml('Seguro')
            .$this->inscripcionResumenThHtml('Servicios del evento')
            .$this->inscripcionResumenThHtml('Valor nuevo a pagar')
            .'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">'
            .'<tr><td style="padding:12px 16px;background:#eef3f9;font-size:14px;color:#5b6b82;">'.e($totalLabel).'</td>'
            .'<td style="padding:12px 16px;background:#eef3f9;text-align:right;font-size:18px;font-weight:700;color:#0b2f6b;white-space:nowrap;">'
            .e($this->moneyHtml($total)).'</td></tr></table>'
            .'</div>';
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @return list<array<string, mixed>>
     */
    private function inscripcionResumenFilas(array $cambios): array
    {
        $filas = $cambios['resumen']['filas'] ?? [];
        if (is_array($filas) && $filas !== []) {
            return array_values(array_filter($filas, fn ($fila) => is_array($fila) && trim((string) ($fila['nombre'] ?? '')) !== ''));
        }

        $filas = [];
        foreach (['participantes_agregados' => 'nuevo', 'participantes_retirados' => 'retirado'] as $key => $cambio) {
            foreach ($cambios[$key] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $nombre = trim((string) ($item['nombre'] ?? $item['identificacion'] ?? ''));
                if ($nombre === '') {
                    continue;
                }
                $signo = $cambio === 'retirado' ? -1 : 1;
                $filas[] = [
                    'nombre' => $nombre,
                    'tipo' => (string) ($item['tipo'] ?? ''),
                    'valor_inscripcion' => $signo * (float) ($item['valor_inscripcion'] ?? 0),
                    'valor_seguro' => $signo * (float) ($item['valor_seguro'] ?? 0),
                    'servicios' => $signo * (float) ($item['servicios'] ?? 0),
                    'total' => $signo * (
                        (float) ($item['valor_inscripcion'] ?? 0)
                        + (float) ($item['valor_seguro'] ?? 0)
                        + (float) ($item['servicios'] ?? 0)
                    ),
                    'cambio' => $cambio,
                ];
            }
        }

        return $filas;
    }

    /** @param  array<string, mixed>  $fila */
    private function inscripcionResumenFilaHtml(array $fila): string
    {
        $nombre = trim((string) ($fila['nombre'] ?? ''));
        $tipo = $this->inscripcionTipoLabel((string) ($fila['tipo'] ?? ''));
        $badge = $this->inscripcionCambioBadge((string) ($fila['cambio'] ?? ''));
        $detail = $tipo !== ''
            ? '<div style="margin-top:2px;font-size:12px;color:#5b6b82;">'.e($tipo).'</div>'
            : '';

        return '<tr>'
            .'<td style="padding:12px 16px;border-top:1px solid #e6edf5;vertical-align:top;">'
            .'<div style="font-size:14px;font-weight:700;color:#071e48;">'.e($nombre).'</div>'
            .$detail
            .$badge
            .'</td>'
            .$this->inscripcionResumenTdHtml((float) ($fila['valor_inscripcion'] ?? 0))
            .$this->inscripcionResumenTdHtml((float) ($fila['valor_seguro'] ?? 0))
            .$this->inscripcionResumenTdHtml((float) ($fila['servicios'] ?? 0))
            .$this->inscripcionResumenTdHtml((float) ($fila['total'] ?? 0), true)
            .'</tr>';
    }

    private function inscripcionResumenThHtml(string $label, string $align = 'right'): string
    {
        return '<th style="padding:10px 16px;text-align:'.$align.';font-size:11px;font-weight:700;letter-spacing:0.3px;text-transform:uppercase;color:#5b6b82;border-bottom:1px solid #e6edf5;">'
            .e($label).'</th>';
    }

    private function inscripcionResumenTdHtml(float $value, bool $emphasis = false): string
    {
        $color = $value < 0 ? '#b42318' : ($emphasis ? '#0b2f6b' : '#071e48');
        $weight = $emphasis ? '700' : '600';

        return '<td style="padding:12px 16px;border-top:1px solid #e6edf5;text-align:right;white-space:nowrap;font-size:14px;font-weight:'
            .$weight.';color:'.$color.';">'.e($this->moneyHtml($value)).'</td>';
    }

    private function inscripcionTipoLabel(string $tipo): string
    {
        return match ($tipo) {
            'miembro' => 'Miembro',
            'directiva' => 'Directiva',
            'acompanante' => 'Acompañante',
            'acompanante_menor' => 'Acompañante menor',
            'visitante_pasadia' => 'Visitante de pasadía',
            default => $tipo,
        };
    }

    private function inscripcionCambioBadge(string $cambio): string
    {
        $label = match ($cambio) {
            'nuevo' => 'Nuevo',
            'modificado' => 'Modificado',
            'retirado' => 'Retirado',
            default => '',
        };
        if ($label === '') {
            return '';
        }

        $bg = $cambio === 'retirado' ? '#fde8e8' : '#e8eef9';
        $color = $cambio === 'retirado' ? '#b42318' : '#1d4ed8';

        return '<div style="margin-top:6px;"><span style="display:inline-block;padding:2px 8px;border-radius:999px;background:'
            .$bg.';color:'.$color.';font-size:11px;font-weight:700;">'.e($label).'</span></div>';
    }

    private function inscripcionPersonasTableHtml(EventoInscripcion $inscripcion): string
    {
        $inscripcion->loadMissing([
            'personas.persona',
            'personas.reservas.oferta.producto',
            'personas.asignacionesCama' => fn ($query) => $query->where('estado', 'activa')
                ->with('cama.cuarto.piso.eventoCabana'),
        ]);
        $personas = $inscripcion->personas ?? collect();
        if ($personas->isEmpty()) {
            return '';
        }

        $body = '';
        $total = 0.0;
        foreach ($personas as $persona) {
            $servicios = (float) ($persona->reservas ?? collect())->sum('valor_total');
            $filaTotal = (float) ($persona->valor_inscripcion ?? 0) + (float) ($persona->valor_seguro ?? 0) + $servicios;
            $total += $filaTotal;
            $body .= $this->inscripcionPersonaFilaHtml($persona, $filaTotal);
        }

        return '<div style="margin:0 0 18px;overflow:hidden;border:1px solid #dbe3f0;border-radius:12px;background:#ffffff;">'
            .'<p style="margin:0;padding:14px 16px 10px;font-size:16px;font-weight:700;color:#0b2f6b;">Participantes inscritos</p>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">'
            .'<thead><tr style="background:#f4f7fb;">'
            .$this->inscripcionResumenThHtml('Persona', 'left')
            .$this->inscripcionResumenThHtml('Tipo', 'left')
            .$this->inscripcionResumenThHtml('Valor inscripción')
            .$this->inscripcionResumenThHtml('Seguro')
            .$this->inscripcionResumenThHtml('Cama', 'left')
            .$this->inscripcionResumenThHtml('Total')
            .$this->inscripcionResumenThHtml('Adicionales', 'left')
            .'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">'
            .'<tr><td style="padding:12px 16px;background:#eef3f9;font-size:14px;color:#5b6b82;">Total</td>'
            .'<td style="padding:12px 16px;background:#eef3f9;text-align:right;font-size:18px;font-weight:700;color:#0b2f6b;white-space:nowrap;">'
            .e($this->moneyHtml($total)).'</td></tr></table>'
            .'</div>';
    }

    private function inscripcionPersonaFilaHtml(EventoInscripcionPersona $persona, float $total): string
    {
        $nombre = trim((string) ($persona->nombre_snapshot ?: $persona->persona?->full_name ?: ''));
        if ($nombre === '') {
            $nombre = trim((string) ($persona->identificacion_snapshot ?: '#'.$persona->id));
        }
        $identificacion = trim((string) ($persona->identificacion_snapshot ?: ''));
        $tipo = $this->inscripcionTipoLabel((string) ($persona->tipo ?? ''));
        $cargo = $this->inscripcionCargoLabel((string) ($persona->cargo_directiva ?? ''));
        $tipoHtml = '<div style="font-size:13px;color:#071e48;">'.e($tipo).'</div>'
            .($cargo !== '' ? '<div style="margin-top:2px;font-size:12px;color:#0f766e;font-weight:700;">'.e($cargo).'</div>' : '');

        return '<tr>'
            .'<td style="padding:12px 16px;border-top:1px solid #e6edf5;vertical-align:top;">'
            .'<div style="font-size:14px;font-weight:700;color:#071e48;">'.e($nombre).'</div>'
            .($identificacion !== '' ? '<div style="margin-top:2px;font-size:12px;color:#5b6b82;">'.e($identificacion).'</div>' : '')
            .'</td>'
            .'<td style="padding:12px 16px;border-top:1px solid #e6edf5;vertical-align:top;">'.$tipoHtml.'</td>'
            .$this->inscripcionResumenTdHtml((float) ($persona->valor_inscripcion ?? 0))
            .$this->inscripcionResumenTdHtml((float) ($persona->valor_seguro ?? 0))
            .'<td style="padding:12px 16px;border-top:1px solid #e6edf5;vertical-align:top;font-size:13px;color:#071e48;">'
            .$this->inscripcionCamaHtml($persona)
            .'</td>'
            .$this->inscripcionResumenTdHtml($total, true)
            .'<td style="padding:12px 16px;border-top:1px solid #e6edf5;vertical-align:top;font-size:12px;color:#5b6b82;">'
            .$this->inscripcionAdicionalesHtml($persona)
            .'</td>'
            .'</tr>';
    }

    private function inscripcionCamaHtml(EventoInscripcionPersona $persona): string
    {
        $asignacion = ($persona->asignacionesCama ?? collect())->first();
        $cama = $asignacion?->cama;
        if ($cama === null) {
            return '<span style="color:#5b6b82;">Sin asignar</span>';
        }
        $cuarto = $cama->cuarto;
        $cabana = $cuarto?->piso?->eventoCabana;
        $titulo = trim((string) ($cabana?->nombre ?: ''));
        $detalle = trim(implode(' · ', array_filter([
            (string) ($cuarto?->nombre ?? ''),
            (string) ($cama->codigo ?? $cama->nombre ?? ''),
        ], fn (string $value) => $value !== '')));

        return ($titulo !== '' ? '<div style="font-weight:700;color:#071e48;">'.e($titulo).'</div>' : '')
            .($detalle !== '' ? '<div style="margin-top:2px;font-size:12px;color:#5b6b82;">'.e($detalle).'</div>' : '');
    }

    private function inscripcionAdicionalesHtml(EventoInscripcionPersona $persona): string
    {
        $lines = [];
        $descuento = trim((string) ($persona->descuento_nombre ?? ''));
        if ($descuento !== '') {
            $pct = (float) ($persona->descuento_porcentaje ?? 0);
            $lines[] = e($descuento).($pct > 0 ? ' · '.e(rtrim(rtrim(number_format($pct, 2, ',', '.'), '0'), ',')).'%' : '');
        }
        $parentesco = trim((string) ($persona->parentesco ?? ''));
        if ($parentesco !== '') {
            $lines[] = 'Parentesco: '.e($parentesco);
        }
        foreach ($persona->reservas ?? [] as $reserva) {
            $nombre = trim((string) ($reserva->oferta?->producto?->nombre ?: $reserva->oferta?->producto?->tipo ?: 'Servicio'));
            $cantidad = (int) ($reserva->cantidad ?? 1);
            $lines[] = e($nombre).' · '.$cantidad.' × '.e($this->moneyHtml((float) ($reserva->precio_unitario ?? 0)))
                .' = '.e($this->moneyHtml((float) ($reserva->valor_total ?? 0)));
        }
        if ($lines === []) {
            return 'Sin adicionales';
        }

        return implode('<br>', $lines);
    }

    private function inscripcionCargoLabel(string $cargo): string
    {
        return match ($cargo) {
            'director' => 'Director',
            'subdirector' => 'Subdirector',
            'secretario' => 'Secretario',
            'tesorero' => 'Tesorero',
            default => '',
        };
    }

    private function moneyHtml(float $value): string
    {
        return '$ '.number_format($value, 0, ',', '.');
    }

    private function lotDistributionUrl(Event $actividad): string
    {
        $root = $this->participation->resolveRoot($actividad);

        return $this->frontendBase().'/events/'.$root->id.'/distribucion';
    }

    private function participateUrl(Event $actividad): string
    {
        $root = $this->participation->resolveRoot($actividad);
        $url = $this->frontendBase().'/events/'.$root->id.'/participate';
        if ((int) $actividad->id !== (int) $root->id) {
            $url .= '?'.http_build_query(['subevento_id' => (int) $actividad->id]);
        }

        return $url;
    }

    private function judgeUrl(Event $actividad, int $organizacionId): string
    {
        $root = $this->participation->resolveRoot($actividad);
        $query = [];
        if ((int) $actividad->id !== (int) $root->id) {
            $query['subevento_id'] = (int) $actividad->id;
        }
        if ($organizacionId > 0) {
            $query['organizacion_id'] = $organizacionId;
        }
        $url = $this->frontendBase().'/events/'.$root->id.'/judge';

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    private function frontendBase(): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/');
    }
}
