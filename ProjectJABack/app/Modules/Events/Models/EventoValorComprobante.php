<?php

namespace App\Modules\Events\Models;

use App\Models\User;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Settings\Models\CuentaBancaria;
use App\Modules\Shared\Models\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventoValorComprobante extends Model
{
    protected $table = 'evento_valor_comprobante';

    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_APROBADO = 'aprobado';

    public const ESTADO_RECHAZADO = 'rechazado';

    protected $fillable = [
        'evento_id',
        'organizacion_id',
        'file_id',
        'valor',
        'cuenta_bancaria_id',
        'estado',
        'observacion',
        'subido_por',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
        ];
    }

    public function evento(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'evento_id');
    }

    public function organizacion(): BelongsTo
    {
        return $this->belongsTo(Organizacion::class, 'organizacion_id');
    }

    public function archivo(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id');
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }
}
