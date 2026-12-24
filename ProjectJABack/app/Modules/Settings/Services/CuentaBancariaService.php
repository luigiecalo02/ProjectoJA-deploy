<?php

namespace App\Modules\Settings\Services;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Settings\Models\CuentaBancaria;
use App\Modules\Shared\Models\StoredFile;
use App\Modules\Shared\Services\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class CuentaBancariaService
{
    public function __construct(private readonly ImageOptimizer $imageOptimizer) {}

    /** @return Collection<int, CuentaBancaria> */
    public function list(bool $soloActivas = false): Collection
    {
        return CuentaBancaria::query()
            ->with(['qrFile', 'logoFile'])
            ->when($soloActivas, fn ($query) => $query->where('activo', true))
            ->orderBy('orden')
            ->orderBy('nombre')
            ->get();
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): CuentaBancaria
    {
        $cuenta = CuentaBancaria::query()->create($this->normalized($data));

        return $cuenta->load(['qrFile', 'logoFile']);
    }

    /** @param array<string, mixed> $data */
    public function update(CuentaBancaria $cuenta, array $data): CuentaBancaria
    {
        $cuenta->update($this->normalized($data, $cuenta));

        return $cuenta->fresh(['qrFile', 'logoFile']);
    }

    public function delete(CuentaBancaria $cuenta): void
    {
        $usedOnEvents = DB::table('events')->where('cuenta_bancaria_id', $cuenta->id)->exists()
            || (Schema::hasTable('evento_cuenta_bancaria')
                && DB::table('evento_cuenta_bancaria')->where('cuenta_bancaria_id', $cuenta->id)->exists());
        if ($usedOnEvents) {
            throw ValidationException::withMessages([
                'cuenta' => ['No se puede eliminar: hay eventos que usan esta cuenta.'],
            ]);
        }
        $this->deleteQrFile($cuenta);
        $this->deleteLogoFile($cuenta);
        $cuenta->delete();
    }

    public function storeQr(CuentaBancaria $cuenta, UploadedFile $file, User $actor): CuentaBancaria
    {
        $stored = $this->imageOptimizer->store($file, 'cuentas-bancarias/'.$cuenta->id, 'qr');
        $this->deleteQrFile($cuenta);
        $record = StoredFile::query()->create([
            'name' => $file->getClientOriginalName(),
            'path' => $stored->path,
            'size' => $stored->size,
            'mime_type' => $stored->mime,
            'hash' => $stored->hash,
            'uploaded_by' => $actor->id,
        ]);
        $cuenta->update(['qr_file_id' => $record->id]);

        return $cuenta->fresh(['qrFile', 'logoFile']);
    }

    public function deleteQr(CuentaBancaria $cuenta): CuentaBancaria
    {
        $this->deleteQrFile($cuenta);
        $cuenta->update(['qr_file_id' => null]);

        return $cuenta->fresh(['qrFile', 'logoFile']);
    }

    public function storeLogo(CuentaBancaria $cuenta, UploadedFile $file, User $actor): CuentaBancaria
    {
        $stored = $this->imageOptimizer->store($file, 'cuentas-bancarias/'.$cuenta->id, 'logo');
        $this->deleteLogoFile($cuenta);
        $record = StoredFile::query()->create([
            'name' => $file->getClientOriginalName(),
            'path' => $stored->path,
            'size' => $stored->size,
            'mime_type' => $stored->mime,
            'hash' => $stored->hash,
            'uploaded_by' => $actor->id,
        ]);
        $cuenta->update(['logo_file_id' => $record->id]);

        return $cuenta->fresh(['qrFile', 'logoFile']);
    }

    public function deleteLogo(CuentaBancaria $cuenta): CuentaBancaria
    {
        $this->deleteLogoFile($cuenta);
        $cuenta->update(['logo_file_id' => null]);

        return $cuenta->fresh(['qrFile', 'logoFile']);
    }

    /** @return array<string, mixed> */
    public function toPayload(?CuentaBancaria $cuenta): ?array
    {
        if (! $cuenta) {
            return null;
        }
        $cuenta->loadMissing(['qrFile', 'logoFile']);

        return [
            'id' => $cuenta->id,
            'nombre' => $cuenta->nombre,
            'banco' => $cuenta->banco,
            'tipo_cuenta' => $cuenta->tipo_cuenta,
            'numero_cuenta' => $cuenta->numero_cuenta,
            'titular' => $cuenta->titular,
            'identificacion_titular' => $cuenta->identificacion_titular,
            'activo' => (bool) $cuenta->activo,
            'orden' => (int) $cuenta->orden,
            'qr_url' => $this->publicUrl($cuenta->qrFile?->path),
            'logo_url' => $this->publicUrl($cuenta->logoFile?->path),
            'logo_forma' => $this->normalizedForma($cuenta->logo_forma),
        ];
    }

    /**
     * @param  iterable<int, CuentaBancaria|null>  $cuentas
     * @return list<array<string, mixed>>
     */
    public function toPayloadList(iterable $cuentas): array
    {
        $list = [];
        foreach ($cuentas as $cuenta) {
            $payload = $this->toPayload($cuenta instanceof CuentaBancaria ? $cuenta : null);
            if ($payload) {
                $list[] = $payload;
            }
        }

        return $list;
    }

    /**
     * @return array{
     *     cuenta_bancaria_id: int|null,
     *     cuenta_bancaria: array<string, mixed>|null,
     *     cuenta_bancaria_ids: list<int>,
     *     cuentas_bancarias: list<array<string, mixed>>
     * }
     */
    public function eventAccountsPayload(Event $event): array
    {
        $list = $this->toPayloadList($event->resolvedCuentasBancarias());
        $first = $list[0] ?? null;

        return [
            'cuenta_bancaria_id' => isset($first['id']) ? (int) $first['id'] : null,
            'cuenta_bancaria' => $first,
            'cuenta_bancaria_ids' => array_values(array_map(
                static fn (array $row): int => (int) $row['id'],
                $list,
            )),
            'cuentas_bancarias' => $list,
        ];
    }

    public function assertAccountForEvent(Event $event, ?int $cuentaId): ?int
    {
        $cuentas = $event->resolvedCuentasBancarias();
        if ($cuentaId === null || $cuentaId <= 0) {
            if ($cuentas->count() === 1) {
                return (int) $cuentas->first()->id;
            }
            if ($cuentas->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'cuenta_bancaria_id' => ['Selecciona la cuenta a la que consignaste.'],
                ]);
            }

            return null;
        }

        if ($cuentas->isNotEmpty() && ! $cuentas->contains(fn (CuentaBancaria $cuenta) => (int) $cuenta->id === $cuentaId)) {
            throw ValidationException::withMessages([
                'cuenta_bancaria_id' => ['Esa cuenta no está habilitada para este evento.'],
            ]);
        }

        return $cuentaId;
    }

    /** @param array<string, mixed> $data */
    private function normalized(array $data, ?CuentaBancaria $cuenta = null): array
    {
        return [
            'nombre' => trim((string) $data['nombre']),
            'banco' => isset($data['banco']) ? trim((string) $data['banco']) ?: null : $cuenta?->banco,
            'tipo_cuenta' => (string) $data['tipo_cuenta'],
            'numero_cuenta' => trim((string) $data['numero_cuenta']),
            'titular' => isset($data['titular']) ? trim((string) $data['titular']) ?: null : $cuenta?->titular,
            'identificacion_titular' => isset($data['identificacion_titular'])
                ? trim((string) $data['identificacion_titular']) ?: null
                : $cuenta?->identificacion_titular,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : ($cuenta?->activo ?? true),
            'orden' => isset($data['orden']) ? (int) $data['orden'] : ($cuenta?->orden ?? 0),
            'logo_forma' => $this->normalizedForma($data['logo_forma'] ?? $cuenta?->logo_forma),
        ];
    }

    private function normalizedForma(mixed $value): string
    {
        return $value === CuentaBancaria::LOGO_FORMA_RECTANGULAR
            ? CuentaBancaria::LOGO_FORMA_RECTANGULAR
            : CuentaBancaria::LOGO_FORMA_CUADRADO;
    }

    private function publicUrl(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }

    private function deleteQrFile(CuentaBancaria $cuenta): void
    {
        $cuenta->loadMissing('qrFile');
        $this->deleteStoredFile($cuenta->qrFile);
    }

    private function deleteLogoFile(CuentaBancaria $cuenta): void
    {
        $cuenta->loadMissing('logoFile');
        $this->deleteStoredFile($cuenta->logoFile);
    }

    private function deleteStoredFile(?StoredFile $file): void
    {
        if (! $file) {
            return;
        }
        if ($file->path) {
            Storage::disk('public')->delete($file->path);
        }
        $file->delete();
    }
}
