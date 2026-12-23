<?php

namespace App\Models\Dte;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class DteSecuencia extends Model
{
    protected $table = 'dte_secuencias';

    protected $fillable = [
        'tipo_dte',
        'ambiente',
        'anio_fiscal',
        'ultimo_correlativo',
    ];

    protected $casts = [
        'anio_fiscal'        => 'integer',
        'ultimo_correlativo' => 'integer',
    ];

    public const TIPOS_SOPORTADOS = ['01', '03', '05', '14'];

    public const MAX_CORRELATIVO = 999999999999999; // 15 dígitos

    /**
     * Reserva y devuelve de forma atómica el siguiente correlativo anual en PostgreSQL.
     *
     * Requiere índice único en (tipo_dte, ambiente, anio_fiscal).
     *
     * @return array{anio_fiscal: int, correlativo_anual: int, numero_control: string}
     */
    public static function reservarSiguiente(
        string $tipoDte,
        ?string $ambiente = null,
        ?int $anioFiscal = null,
        ?string $estableControl = null,
        ?string $puntoVentaControl = null
    ): array {
        $ambiente   = $ambiente ?? (string) config('hacienda.ambiente', '00');
        $anioFiscal = $anioFiscal ?? (int) now()->format('Y');

        if (! in_array($tipoDte, self::TIPOS_SOPORTADOS, true)) {
            throw new InvalidArgumentException("Tipo DTE no soportado para correlativo: '{$tipoDte}'.");
        }

        if (! in_array($ambiente, ['00', '01'], true)) {
            throw new InvalidArgumentException("Ambiente MH inválido: '{$ambiente}'.");
        }

        $correlativo = DB::transaction(static function () use ($tipoDte, $ambiente, $anioFiscal): int {
            $fila = DB::table('dte_secuencias')
                ->where('tipo_dte', $tipoDte)
                ->where('ambiente', $ambiente)
                ->where('anio_fiscal', $anioFiscal)
                ->lockForUpdate()
                ->first();

            if (! $fila) {
                // ON CONFLICT DO NOTHING evita abortar la transacción activa en PostgreSQL
                DB::table('dte_secuencias')->insertOrIgnore([
                    'tipo_dte'           => $tipoDte,
                    'ambiente'           => $ambiente,
                    'anio_fiscal'        => $anioFiscal,
                    'ultimo_correlativo' => 0,
                    'created_at'         => now(),
                    'updated_at'         => now(),
                ]);

                $fila = DB::table('dte_secuencias')
                    ->where('tipo_dte', $tipoDte)
                    ->where('ambiente', $ambiente)
                    ->where('anio_fiscal', $anioFiscal)
                    ->lockForUpdate()
                    ->first();
            }

            if (! $fila) {
                throw new RuntimeException(
                    "No se pudo reservar la secuencia DTE ({$tipoDte}, {$ambiente}, {$anioFiscal})."
                );
            }

            $siguiente = ((int) $fila->ultimo_correlativo) + 1;

            if ($siguiente > self::MAX_CORRELATIVO) {
                throw new RuntimeException(
                    "Se alcanzó el límite máximo de correlativos (15 dígitos) para DTE {$tipoDte} ({$anioFiscal})."
                );
            }

            DB::table('dte_secuencias')
                ->where('id', $fila->id)
                ->update([
                    'ultimo_correlativo' => $siguiente,
                    'updated_at'         => now(),
                ]);

            return $siguiente;
        });

        return [
            'anio_fiscal'       => $anioFiscal,
            'correlativo_anual' => $correlativo,
            'numero_control'    => self::formatearNumeroControl(
                $tipoDte,
                $correlativo,
                $estableControl,
                $puntoVentaControl
            ),
        ];
    }

    /**
     * Genera el numeroControl oficial: DTE-XX-(M|B|S|P)###P###-############### (31 chars).
     */
    public static function formatearNumeroControl(
        string $tipoDte,
        int $correlativo,
        ?string $estableControl = null,
        ?string $puntoVentaControl = null
    ): string {
        if (! in_array($tipoDte, self::TIPOS_SOPORTADOS, true)) {
            throw new InvalidArgumentException("Tipo DTE inválido para numeroControl: '{$tipoDte}'.");
        }

        if ($correlativo < 1 || $correlativo > self::MAX_CORRELATIVO) {
            throw new InvalidArgumentException("Correlativo fuera de rango (1..15 dígitos): {$correlativo}.");
        }

        $estable    = $estableControl ?? (string) config('hacienda.emisor.control_estable', 'M001');
        $puntoVenta = $puntoVentaControl ?? (string) config('hacienda.emisor.control_punto_venta', 'P001');

        $numeroControl = sprintf(
            'DTE-%s-%s%s-%015d',
            $tipoDte,
            $estable,
            $puntoVenta,
            $correlativo
        );

        if (strlen($numeroControl) !== 31 || ! preg_match('/^DTE-(01|03|05|14)-[MBSP]\d{3}P\d{3}-\d{15}$/', $numeroControl)) {
            throw new RuntimeException("numeroControl generado no cumple el formato MH: '{$numeroControl}'.");
        }

        return $numeroControl;
    }
}
