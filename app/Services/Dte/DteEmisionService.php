<?php

declare(strict_types=1);

namespace App\Services\Dte;

use App\Models\Dte\DteDocumento;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DteEmisionService
{
    public function __construct(
        private readonly NumeroControlService $numeroControl,
        private readonly DteJsonBuilder $jsonBuilder,
        private readonly DteSchemaValidator $schemaValidator,
        private readonly DteSignerService $signer,
        private readonly DteMhClient $mhClient,
    ) {}

    /**
     * Emite (o reintenta) un DTE-01 (FCF) o DTE-03 (CCF) a partir de ventas.id.
     *
     * @param  array<string, mixed>  $opciones
     *   Opciones adicionales:
     *   - solo_firmar: bool (detiene el flujo en estado FIRMADO sin llamar a MH)
     *   - ambiente: string ('00' o '01')
     *   - observaciones, ivaRete, ivaPerci, condicionOperacion, plazo, periodo, referenciaPago, apendice
     */
    public function emitirPorVenta(string $ventaId, ?string $tipoDte = null, array $opciones = []): DteDocumento
    {
        $venta = DB::table('ventas')->where('id', $ventaId)->first();
        if (! $venta) {
            throw new RuntimeException("No se encontró la venta id={$ventaId}.");
        }

        if ($venta->estado === 'Anulado') {
            throw new RuntimeException("No se puede emitir DTE para la venta {$ventaId} porque está en estado Anulado.");
        }

        $tipo = $tipoDte !== null
            ? str_pad(trim($tipoDte), 2, '0', STR_PAD_LEFT)
            : $this->resolverTipoDteDesdeVenta((string) $venta->tipo_documento);

        if (! in_array($tipo, [DteDocumento::TIPO_FACTURA, DteDocumento::TIPO_CCF], true)) {
            throw new InvalidArgumentException("emitirPorVenta solo admite tipo '01' o '03' (recibido: '{$tipo}').");
        }

        $ambiente = $this->resolverAmbiente($opciones['ambiente'] ?? null);

        $dte = $this->obtenerOReservarDocumentoVenta($ventaId, $tipo, $ambiente);

        if ($dte->esProcesado()) {
            return $dte;
        }

        if ($dte->estado === DteDocumento::ESTADO_CONTINGENCIA) {
            throw new RuntimeException(
                "El DTE id={$dte->id} ({$dte->numero_control}) está en CONTINGENCIA; debe transmitirse dentro de su lote de evento."
            );
        }

        return $this->procesarDte($dte, $opciones);
    }

    /**
     * Emite (o reintenta) un DTE-14 (Factura de Sujeto Excluido) desde compras_sujeto_excluido.id.
     *
     * @param  array<string, mixed>  $opciones
     */
    public function emitirPorCompraFse(int $compraFseId, array $opciones = []): DteDocumento
    {
        $compra = DB::table('compras_sujeto_excluido')->where('id', $compraFseId)->first();
        if (! $compra) {
            throw new RuntimeException("No se encontró compras_sujeto_excluido id={$compraFseId}.");
        }

        $ambiente = $this->resolverAmbiente($opciones['ambiente'] ?? null);

        $dte = $this->obtenerOReservarDocumentoFse($compraFseId, $ambiente);

        if ($dte->esProcesado()) {
            return $dte;
        }

        if ($dte->estado === DteDocumento::ESTADO_CONTINGENCIA) {
            throw new RuntimeException(
                "El DTE FSE id={$dte->id} ({$dte->numero_control}) está en CONTINGENCIA; debe transmitirse dentro de su lote de evento."
            );
        }

        return $this->procesarDte($dte, $opciones);
    }

    /**
     * Emite una Nota de Crédito Electrónica (DTE-05) vinculada a un CCF ('03') PROCESADO.
     * Siempre reserva un nuevo documento para permitir múltiples NC parciales sobre el mismo CCF.
     *
     * @param  array<string, mixed>  $opciones
     */
    public function emitirNotaCredito(int $dteOrigenId, array $opciones = []): DteDocumento
    {
        $origen = DteDocumento::query()->find($dteOrigenId);
        if (! $origen) {
            throw new RuntimeException("No se encontró el DTE origen id={$dteOrigenId}.");
        }

        if ($origen->tipo_dte !== DteDocumento::TIPO_CCF) {
            throw new InvalidArgumentException(
                "Una Nota de Crédito (05) debe referenciar un CCF (03); el documento {$dteOrigenId} es tipo '{$origen->tipo_dte}'."
            );
        }

        if (! $origen->esProcesado()) {
            throw new RuntimeException(
                "El CCF origen id={$dteOrigenId} aún no está PROCESADO con sello de recepción."
            );
        }

        $ambiente = $this->resolverAmbiente($opciones['ambiente'] ?? $origen->ambiente);

        $dte = $this->crearReservaDte(
            tipoDte: DteDocumento::TIPO_NOTA_CREDITO,
            ambiente: $ambiente,
            extra: ['dte_origen_id' => $origen->id],
        );

        return $this->procesarDte($dte, $opciones);
    }

    /**
     * Ejecuta el pipeline sobre un DteDocumento existente:
     * Reconciliar (si ya se intentó enviar) -> Construir -> Validar -> Firmar -> Transmitir.
     *
     * @param  array<string, mixed>  $opciones
     */
    public function procesarDte(DteDocumento $dte, array $opciones = []): DteDocumento
    {
        if ($dte->esProcesado()) {
            return $dte;
        }

        $soloFirmar = (bool) ($opciones['solo_firmar'] ?? false);

        // Fase A: si ya hubo un intento previo con JWS guardado, reconciliar en MH antes de retransmitir
        if (! $soloFirmar && $dte->intentos_envio > 0 && filled($dte->jws_firmado)) {
            $reconciliado = $this->intentarReconciliarEnMh($dte);
            if ($reconciliado->esProcesado()) {
                return $reconciliado;
            }
            $dte = $reconciliado;
        }

        // Fase B: construir y validar JSON (solo si aún no está firmado, para preservar integridad del JWS)
        $json = $dte->json_enviado;
        if (! is_array($json) || $json === [] || ($dte->estado === DteDocumento::ESTADO_PENDIENTE && empty($dte->jws_firmado))) {
            $json = $this->jsonBuilder->build($dte, $opciones);
            $this->schemaValidator->validateOrFail($dte->tipo_dte, $json);

            $dte->forceFill([
                'json_enviado' => $json,
            ])->save();
        }

        // Fase C: firmar contra svfe-api-firmador (8113)
        if (empty($dte->jws_firmado)) {
            $jws = $this->signer->firmar($json);

            $dte->forceFill([
                'jws_firmado' => $jws,
                'estado' => DteDocumento::ESTADO_FIRMADO,
            ])->save();
        }

        if ($soloFirmar) {
            return $dte->fresh() ?? $dte;
        }

        // Fase D: registrar incremento de intento antes de salir a red (permite reconciliar tras caída)
        $intentoActual = ((int) $dte->intentos_envio) + 1;
        $dte->forceFill([
            'intentos_envio' => $intentoActual,
        ])->save();

        try {
            $resp = $this->mhClient->enviarDte(
                tipoDte: $dte->tipo_dte,
                version: (int) $dte->version_esquema,
                jwsFirmado: (string) $dte->jws_firmado,
                codigoGeneracion: (string) $dte->codigo_generacion,
                idEnvio: $intentoActual,
                ambiente: (string) $dte->ambiente,
            );
        } catch (RuntimeException $e) {
            $dte->forceFill([
                'observaciones_mh' => [
                    'Timeout o error de red durante envío: ' . $e->getMessage(),
                ],
            ])->save();

            throw $e;
        }

        return $this->aplicarRespuestaMh($dte, $resp);
    }

    /**
     * Reintenta un DteDocumento concreto en estado PENDIENTE o FIRMADO (por ejemplo desde consola o Job).
     *
     * @param  array<string, mixed>  $opciones
     */
    public function reintentar(int $dteId, array $opciones = []): DteDocumento
    {
        $dte = DteDocumento::query()->findOrFail($dteId);

        if ($dte->esProcesado()) {
            return $dte;
        }

        if (! in_array($dte->estado, [DteDocumento::ESTADO_PENDIENTE, DteDocumento::ESTADO_FIRMADO], true)) {
            throw new RuntimeException(
                "No se puede reintentar el DTE id={$dte->id} en estado '{$dte->estado}'."
            );
        }

        return $this->procesarDte($dte, $opciones);
    }

    private function obtenerOReservarDocumentoVenta(string $ventaId, string $tipoDte, string $ambiente): DteDocumento
    {
        return DB::transaction(function () use ($ventaId, $tipoDte, $ambiente): DteDocumento {
            $existente = DteDocumento::query()
                ->where('venta_id', $ventaId)
                ->where('tipo_dte', $tipoDte)
                ->where('ambiente', $ambiente)
                ->whereIn('estado', [
                    DteDocumento::ESTADO_PROCESADO,
                    DteDocumento::ESTADO_PENDIENTE,
                    DteDocumento::ESTADO_FIRMADO,
                    DteDocumento::ESTADO_CONTINGENCIA,
                ])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existente !== null) {
                return $existente;
            }

            return $this->crearReservaDte(
                tipoDte: $tipoDte,
                ambiente: $ambiente,
                extra: ['venta_id' => $ventaId],
            );
        });
    }

    private function obtenerOReservarDocumentoFse(int $compraFseId, string $ambiente): DteDocumento
    {
        return DB::transaction(function () use ($compraFseId, $ambiente): DteDocumento {
            $existente = DteDocumento::query()
                ->where('compra_fse_id', $compraFseId)
                ->where('tipo_dte', DteDocumento::TIPO_SUJETO_EXCLUIDO)
                ->where('ambiente', $ambiente)
                ->whereIn('estado', [
                    DteDocumento::ESTADO_PROCESADO,
                    DteDocumento::ESTADO_PENDIENTE,
                    DteDocumento::ESTADO_FIRMADO,
                    DteDocumento::ESTADO_CONTINGENCIA,
                ])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existente !== null) {
                return $existente;
            }

            return $this->crearReservaDte(
                tipoDte: DteDocumento::TIPO_SUJETO_EXCLUIDO,
                ambiente: $ambiente,
                extra: ['compra_fse_id' => $compraFseId],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function crearReservaDte(string $tipoDte, string $ambiente, array $extra): DteDocumento
    {
        return DB::transaction(function () use ($tipoDte, $ambiente, $extra): DteDocumento {
            $tz = (string) config('hacienda.timezone', 'America/El_Salvador');
            $ahora = Carbon::now($tz);
            $anio = (int) $ahora->format('Y');

            $reserva = $this->numeroControl->reservarSiguiente(
                tipoDte: $tipoDte,
                ambiente: $ambiente,
                anioFiscal: $anio,
            );

            $version = (int) config("hacienda.schemas.{$tipoDte}.version", match ($tipoDte) {
                DteDocumento::TIPO_FACTURA, DteDocumento::TIPO_SUJETO_EXCLUIDO => 2,
                default => 4,
            });

            return DteDocumento::create(array_merge([
                'tipo_dte' => $tipoDte,
                'version_esquema' => $version,
                'ambiente' => $ambiente,
                'modelo_facturacion' => (int) config('hacienda.tipo_modelo_default', 1), // 1 = Modelo previo
                'tipo_transmision' => (int) config('hacienda.tipo_operacion_default', 1), // 1 = Transmisión normal
                'codigo_generacion' => DteDocumento::generarCodigoGeneracion(),
                'numero_control' => $reserva['numero_control'],
                'anio_fiscal' => $reserva['anio_fiscal'],
                'correlativo_anual' => $reserva['correlativo_anual'],
                'estado' => DteDocumento::ESTADO_PENDIENTE,
                'fecha_emision' => $ahora->format('Y-m-d'),
                'hora_emision' => $ahora->format('H:i:s'),
                'intentos_envio' => 0,
            ], $extra));
        });
    }

    private function intentarReconciliarEnMh(DteDocumento $dte): DteDocumento
    {
        $consulta = $this->mhClient->consultarDte(
            tipoDte: (string) $dte->tipo_dte,
            codigoGeneracion: (string) $dte->codigo_generacion,
            ambiente: (string) $dte->ambiente,
        );

        if ($consulta['ok'] && $consulta['sello_recepcion'] !== null) {
            return $this->aplicarRespuestaMh($dte, $consulta);
        }

        return $dte;
    }

    /**
     * @param  array{
     *     ok: bool,
     *     http_status: int,
     *     estado_mh: ?string,
     *     sello_recepcion: ?string,
     *     fh_procesamiento: ?string,
     *     codigo_msg: ?string,
     *     descripcion_msg: ?string,
     *     observaciones: array<int, string>,
     *     raw: array<string, mixed>|null
     * }  $resp
     */
    private function aplicarRespuestaMh(DteDocumento $dte, array $resp): DteDocumento
    {
        return DB::transaction(function () use ($dte, $resp): DteDocumento {
            $rawRespuesta = $resp['raw'] ?? [
                'http_status' => $resp['http_status'],
                'codigoMsg' => $resp['codigo_msg'],
                'descripcionMsg' => $resp['descripcion_msg'],
            ];

            if ($resp['ok'] && $resp['sello_recepcion'] !== null) {
                $dte->forceFill([
                    'estado' => DteDocumento::ESTADO_PROCESADO,
                    'sello_recepcion' => $resp['sello_recepcion'],
                    'fecha_procesamiento' => $this->parsearFechaProcesamiento($resp['fh_procesamiento']),
                    'json_respuesta_mh' => $rawRespuesta,
                    'observaciones_mh' => $resp['observaciones'],
                ])->save();
            } else {
                // Solo pasar a RECHAZADO cuando MH lo indica explícitamente; ante 5xx se mantiene FIRMADO
                $nuevoEstado = $resp['estado_mh'] === 'RECHAZADO'
                    ? DteDocumento::ESTADO_RECHAZADO
                    : DteDocumento::ESTADO_FIRMADO;

                $observaciones = $resp['observaciones'];
                if ($observaciones === [] && filled($resp['descripcion_msg'])) {
                    $observaciones = [(string) $resp['descripcion_msg']];
                }

                $dte->forceFill([
                    'estado' => $nuevoEstado,
                    'json_respuesta_mh' => $rawRespuesta,
                    'observaciones_mh' => $observaciones,
                ])->save();
            }

            // Sincronizar columnas de trazabilidad DTE en ventas (cuando aplica)
            if (! empty($dte->venta_id)) {
                $updateVenta = [
                    'codigo_generacion' => $dte->codigo_generacion,
                    'estado_dte' => $dte->estado,
                    'updated_at' => now(),
                ];

                if ($dte->estado === DteDocumento::ESTADO_PROCESADO) {
                    $updateVenta['sello_recepcion'] = $dte->sello_recepcion;
                }

                DB::table('ventas')
                    ->where('id', $dte->venta_id)
                    ->update($updateVenta);
            }

            return $dte->fresh() ?? $dte;
        });
    }

    private function resolverTipoDteDesdeVenta(string $tipoDocVenta): string
    {
        return match (trim($tipoDocVenta)) {
            'CCF' => DteDocumento::TIPO_CCF,
            'FCF', 'Ticket' => DteDocumento::TIPO_FACTURA,
            default => throw new InvalidArgumentException(
                "Tipo de documento de venta no mapeado a DTE: '{$tipoDocVenta}'."
            ),
        };
    }

    private function resolverAmbiente(?string $ambiente): string
    {
        $amb = str_pad(trim((string) ($ambiente ?? config('hacienda.ambiente', '00'))), 2, '0', STR_PAD_LEFT);

        if (! in_array($amb, ['00', '01'], true)) {
            throw new InvalidArgumentException("Ambiente DTE inválido: '{$amb}'. Use '00' o '01'.");
        }

        return $amb;
    }

    private function parsearFechaProcesamiento(?string $fh): Carbon
    {
        $tz = (string) config('hacienda.timezone', 'America/El_Salvador');

        if ($fh !== null && trim($fh) !== '') {
            $limpio = trim($fh);

            try {
                $dt = Carbon::createFromFormat('d/m/Y H:i:s', $limpio, $tz);
                if ($dt instanceof Carbon) {
                    return $dt;
                }
            } catch (Throwable) {
                // Continuar al fallback
            }

            try {
                return Carbon::parse($limpio, $tz);
            } catch (Throwable) {
                // Continuar al fallback
            }
        }

        return Carbon::now($tz);
    }
}
