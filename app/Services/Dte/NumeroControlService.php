<?php

declare(strict_types=1);

namespace App\Services\Dte;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class NumeroControlService
{
    /**
     * Reserva atómicamente el siguiente correlativo anual en dte_secuencias
     * y devuelve el numeroControl formateado según MH (31 caracteres exactos).
     *
     * Debe invocarse dentro de la misma transacción corta que crea el registro
     * en dte_documentos para que un fallo al guardar revierta también el correlativo.
     *
     * @return array{anio_fiscal: int, correlativo_anual: int, numero_control: string, ambiente: string}
     */
    public function reservarSiguiente(
        string $tipoDte,
        ?string $ambiente = null,
        ?int $anioFiscal = null,
        ?string $codEstable = null,
        ?string $codPuntoVenta = null
    ): array {
        $tipo = str_pad(trim($tipoDte), 2, '0', STR_PAD_LEFT);
        if (! in_array($tipo, ['01', '03', '05', '14'], true)) {
            throw new InvalidArgumentException("Tipo DTE inválido para número de control: '{$tipo}'.");
        }

        $amb = str_pad(trim((string) ($ambiente ?? config('hacienda.ambiente', '00'))), 2, '0', STR_PAD_LEFT);
        if (! in_array($amb, ['00', '01'], true)) {
            throw new InvalidArgumentException("Ambiente inválido para número de control: '{$amb}'.");
        }

        $tz = (string) config('hacienda.timezone', 'America/El_Salvador');
        $anio = $anioFiscal ?? (int) Carbon::now($tz)->format('Y');
        $estable = strtoupper(trim((string) ($codEstable ?? config('hacienda.emisor.control_estable', 'M001'))));
        $puntoVenta = strtoupper(trim((string) ($codPuntoVenta ?? config('hacienda.emisor.control_punto_venta', 'P001'))));

        $this->validarCodigosEstablecimiento($estable, $puntoVenta);

        return DB::transaction(function () use ($tipo, $amb, $anio, $estable, $puntoVenta): array {
            $ahora = now();

            $fila = DB::table('dte_secuencias')
                ->where('tipo_dte', $tipo)
                ->where('ambiente', $amb)
                ->where('anio_fiscal', $anio)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($fila === null) {
                DB::table('dte_secuencias')->insertOrIgnore([
                    'tipo_dte' => $tipo,
                    'ambiente' => $amb,
                    'anio_fiscal' => $anio,
                    'ultimo_correlativo' => 0,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);

                $fila = DB::table('dte_secuencias')
                    ->where('tipo_dte', $tipo)
                    ->where('ambiente', $amb)
                    ->where('anio_fiscal', $anio)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
            }

            if ($fila === null) {
                throw new RuntimeException(
                    "No se pudo inicializar la secuencia DTE para tipo={$tipo}, ambiente={$amb}, año={$anio}."
                );
            }

            $siguiente = ((int) $fila->ultimo_correlativo) + 1;

            if ($siguiente > 999_999_999_999_999) {
                throw new RuntimeException("Se excedió el límite de 15 dígitos para el correlativo DTE-{$tipo}.");
            }

            DB::table('dte_secuencias')
                ->where('id', $fila->id)
                ->update([
                    'ultimo_correlativo' => $siguiente,
                    'updated_at' => $ahora,
                ]);

            $numeroControl = $this->formatear($tipo, $estable, $puntoVenta, $siguiente);

            return [
                'anio_fiscal' => $anio,
                'correlativo_anual' => $siguiente,
                'numero_control' => $numeroControl,
                'ambiente' => $amb,
            ];
        });
    }

    /**
     * Formatea DTE-XX-YYYYZZZZ-000000000000001 (exactamente 31 caracteres).
     */
    public function formatear(
        string $tipoDte,
        string $codEstable,
        string $codPuntoVenta,
        int $correlativo
    ): string {
        $tipo = str_pad(trim($tipoDte), 2, '0', STR_PAD_LEFT);
        $estable = strtoupper(trim($codEstable));
        $puntoVenta = strtoupper(trim($codPuntoVenta));

        $this->validarCodigosEstablecimiento($estable, $puntoVenta);

        if ($correlativo < 1) {
            throw new InvalidArgumentException("El correlativo DTE debe ser mayor o igual a 1 (recibido: {$correlativo}).");
        }

        $numero = sprintf('DTE-%s-%s%s-%015d', $tipo, $estable, $puntoVenta, $correlativo);

        if (strlen($numero) !== 31) {
            throw new RuntimeException("Número de control generado con longitud inválida ({$numero}).");
        }

        return $numero;
    }

    private function validarCodigosEstablecimiento(string $codEstable, string $codPuntoVenta): void
    {
        if (preg_match('/^(M|B|S|P)\d{3}$/', $codEstable) !== 1) {
            throw new InvalidArgumentException(
                "control_estable inválido: '{$codEstable}'. Debe seguir el patrón (M|B|S|P) + 3 dígitos, p. ej. M001."
            );
        }

        if (preg_match('/^P\d{3}$/', $codPuntoVenta) !== 1) {
            throw new InvalidArgumentException(
                "control_punto_venta inválido: '{$codPuntoVenta}'. Debe seguir el patrón P + 3 dígitos, p. ej. P001."
            );
        }
    }
}
