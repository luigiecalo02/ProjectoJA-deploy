<?php

namespace Tests\Unit;

use App\Modules\Events\Models\Event;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class EventEvidenceDeadlineTest extends TestCase
{
    public function test_deadline_lock_compares_wall_clock_in_display_timezone(): void
    {
        config(['app.timezone' => 'UTC', 'app.display_timezone' => 'America/Bogota']);
        Carbon::setTestNow(Carbon::parse('2026-12-24 08:13:00', 'UTC'));

        try {
            $event = new Event([
                'maneja_fecha_fin' => true,
                'permite_editar_despues_fin' => false,
                'ends_at' => '2026-12-24 03:30:00',
                'estado' => Event::ESTADO_PUBLICADO,
            ]);

            $this->assertFalse($event->locksDirectorAfterDeadline());
            $this->assertFalse($event->locksDirectorEvidence());

            Carbon::setTestNow(Carbon::parse('2026-12-24 08:31:00', 'UTC'));
            $this->assertTrue($event->locksDirectorAfterDeadline());
        } finally {
            Carbon::setTestNow();
        }
    }
}
