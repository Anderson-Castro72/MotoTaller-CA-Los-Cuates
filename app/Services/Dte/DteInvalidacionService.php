<?php

declare(strict_types=1);

namespace App\Services\Dte;

use App\Models\Dte\DteDocumento;
use App\Models\Dte\DteEvento;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DteInvalidacionService
{
    public function __construct(
        private readonly DteSchemaValidator $schemaValidator,
        private readonly DteSignerService $signer,
        private readonly DteMhClient $mhClient,
    ) {}

    /**
     * Crea (o retoma si quedó PENDIENTE/FIRMADO) y transmite un evento de
     * Invalidación v3 (invalidacion-schema-v3.json) para un DTE PROCESADO.
     *
     * @param  array<string, mixed>  $datos
     *   Campos de solicitud:
     *   - tipoAnulacion: int (1 = error en info, 2 = rescindir operación, 3 = otro)
     *   - motivoAnulacion: ?string (obligatorio cuando tipoAnulacion = 3, max 200)
     *   - codigoGeneracionR: ?string (UUID del DTE que reemplaza; obligatorio en 1, null en 2)
     *   - nombreResponsable: string (1..100)
     *   - tipDocResponsable: string (CAT-022, p. ej. '13' o '36')
     *   - numDocResponsable: string (1..20)
     *   - nombreSolicita: string (1..100)
     *   - tipDocSolicita: string (CAT-022)
     *   - numDocSolicita: string (1..20)
     *   - fusion: ?string (NIT de 9 o 14 dígitos, opcional)
     * @param  array<string, mixed>  $opciones
     *   - solo_firmar: bool (detiene el flujo en estado FIRMADO sin llamar a MH)
     */
    public function invalidar(int $dteId, array $datos, array $opciones = []): DteEvento
    {
        ['evento' => $evento, 'dte' => $dte] = $this->obtenerOReservarEvento($dteId, $datos);

        if ($evento->esProcesado()) {
            return $evento;
        }

        return $this->procesarEvento($evento, $dte, $datos, $opciones);
    }

    /**
     * Reintenta un evento de invalidación existente en estado PENDIENTE o FIRMADO
     * (por ejemplo desde un comando Artisan o Job). No requiere reenviar $datos si
     * json_enviado ya fue construido y validado.
     *
     * @param  array<string, mixed>  $opciones
     */
    public function reintentar(int $eventoId, array $opciones = []): DteEvento
    {
        $evento = DteEvento::query()->findOrFail($eventoId);

        if (! $evento->esInvalidacion()) {
            throw new InvalidArgumentException("El evento id={$evento->id} no es de tipo INVALIDACION (tipo='{$evento->tipo_evento}').");
        }

        if ($evento->esProcesado()) {
            return $evento;
        }

        if (! in_array($evento->estado, [DteEvento::ESTADO_PENDIENTE, DteEvento::ESTADO_FIRMADO], true)) {
            throw new RuntimeException("No se puede reintentar el evento id={$evento->id} en estado '{$evento->estado}'.");
        }

        if (! is_array($evento->json_enviado) || $evento->json_enviado === []) {
            throw new RuntimeException(
                "El evento id={$evento->id} no tiene json_enviado persistido; usa invalidar() con los datos del motivo."
            );
        }

        $dte = $this->resolverDteParaEvento($evento);

        return $this->procesarEvento($evento, $dte, [], $opciones);
    }

    /**
     * Construye el payload JSON exacto de invalidacion-schema-v3.json (sin persistir ni firmar).
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public function construirJson(DteEvento $evento, DteDocumento $dte, array $datos): array
    {
        $motivo = $this->normalizarYValidarDatos($dte, $datos);

        return [
            'identificacion' => $this->construirIdentificacion($evento, $dte, $motivo['fusion']),
            'emisor' => $this->construirEmisor(),
            'documento' => $this->construirDocumento($dte, $motivo['codigoGeneracionR']),
            'motivo' => [
                'tipoAnulacion' => $motivo['tipoAnulacion'],
                'motivoAnulacion' => $motivo['motivoAnulacion'],
                'nombreResponsable' => $motivo['nombreResponsable'],
                'tipDocResponsable' => $motivo['tipDocResponsable'],
                'numDocResponsable' => $motivo['numDocResponsable'],
                'nombreSolicita' => $motivo['nombreSolicita'],
                'tipDocSolicita' => $motivo['tipDocSolicita'],
                'numDocSolicita' => $motivo['numDocSolicita'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, mixed>  $opciones
     */
    private function procesarEvento(
        DteEvento $evento,
        DteDocumento $dte,
        array $datos,
        array $opciones = []
    ): DteEvento {
        if ($evento->esProcesado()) {
            return $evento;
        }

        $soloFirmar = (bool) ($opciones['solo_firmar'] ?? false);

        // Fase A: construir y validar JSON (solo si aún no está firmado para preservar integridad del JWS)
        $json = $evento->json_enviado;
        if (! is_array($json) || $json === [] || ($evento->estado === DteEvento::ESTADO_PENDIENTE && empty($evento->jws_firmado))) {
            $json = $this->construirJson($evento, $dte, $datos);
            $this->schemaValidator->validateOrFail('invalidacion', $json);

            $evento->forceFill([
                'json_enviado' => $json,
            ])->save();
        }

        // Fase B: firmar contra svfe-api-firmador (puerto 8113)
        if (empty($evento->jws_firmado)) {
            $jws = $this->signer->firmar($json);

            $evento->forceFill([
                'jws_firmado' => $jws,
                'estado' => DteEvento::ESTADO_FIRMADO,
            ])->save();
        }

        if ($soloFirmar) {
            return $evento->fresh() ?? $evento;
        }

        // Fase C: incrementar intento antes de salir a red para trazabilidad ante caídas
        $intentoActual = ((int) $evento->intentos_envio) + 1;
        $evento->forceFill([
            'intentos_envio' => $intentoActual,
        ])->save();

        try {
            $resp = $this->mhClient->enviarInvalidacion(
                version: (int) $evento->version_esquema,
                jwsFirmado: (string) $evento->jws_firmado,
                idEnvio: $intentoActual,
                ambiente: (string) $evento->ambiente,
            );
        } catch (RuntimeException $e) {
            $evento->forceFill([
                'observaciones_mh' => [
                    'Timeout o error de red durante envío de invalidación: ' . $e->getMessage(),
                ],
            ])->save();

            throw $e;
        }

        return $this->aplicarRespuestaMh($evento, $dte, $resp);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{evento: DteEvento, dte: DteDocumento}
     */
    private function obtenerOReservarEvento(int $dteId, array $datos): array
    {
        return DB::transaction(function () use ($dteId, $datos): array {
            $dte = DteDocumento::query()->lockForUpdate()->find($dteId);
            if (! $dte) {
                throw new RuntimeException("No se encontró el DTE id={$dteId}.");
            }

            if ($dte->estado === DteDocumento::ESTADO_INVALIDADO) {
                if (! empty($dte->evento_invalidacion_id)) {
                    $existente = DteEvento::query()->find($dte->evento_invalidacion_id);
                    if ($existente !== null && $existente->esProcesado()) {
                        return ['evento' => $existente, 'dte' => $dte];
                    }
                }

                throw new RuntimeException("El DTE id={$dte->id} ({$dte->numero_control}) ya figura como INVALIDADO.");
            }

            if (! $dte->esProcesado()) {
                throw new RuntimeException(
                    "Solo se puede invalidar un DTE PROCESADO con sello de recepción (id={$dte->id}, estado='{$dte->estado}')."
                );
            }

            if (! empty($dte->evento_invalidacion_id)) {
                $existente = DteEvento::query()->lockForUpdate()->find($dte->evento_invalidacion_id);
                if ($existente !== null && $existente->esInvalidacion()) {
                    if ($existente->esProcesado()) {
                        return ['evento' => $existente, 'dte' => $dte];
                    }

                    if (in_array($existente->estado, [DteEvento::ESTADO_PENDIENTE, DteEvento::ESTADO_FIRMADO], true)) {
                        return ['evento' => $existente, 'dte' => $dte];
                    }
                }
            }

            // Validar todos los campos antes de crear el registro en dte_eventos
            $normalizados = $this->normalizarYValidarDatos($dte, $datos);

            $tz = (string) config('hacienda.timezone', 'America/El_Salvador');
            $ahora = Carbon::now($tz);
            $version = (int) config('hacienda.schemas.invalidacion.version', 3);
            $ambiente = str_pad(trim((string) $dte->ambiente), 2, '0', STR_PAD_LEFT);

            if (! in_array($ambiente, ['00', '01'], true)) {
                throw new InvalidArgumentException("Ambiente inválido en DTE id={$dte->id}: '{$ambiente}'.");
            }

            $evento = DteEvento::create([
                'tipo_evento' => DteEvento::TIPO_INVALIDACION,
                'version_esquema' => $version,
                'ambiente' => $ambiente,
                'codigo_generacion' => DteEvento::generarCodigoGeneracion(),
                'fusion' => $normalizados['fusion'],
                'fecha_evento' => $ahora->format('Y-m-d'),
                'hora_evento' => $ahora->format('H:i:s'),
                'estado' => DteEvento::ESTADO_PENDIENTE,
                'intentos_envio' => 0,
                'tipo_invalidacion' => $normalizados['tipoAnulacion'],
                'motivo_invalidacion' => $normalizados['motivoAnulacion'],
            ]);

            $dte->forceFill([
                'evento_invalidacion_id' => $evento->id,
            ])->save();

            return ['evento' => $evento, 'dte' => $dte];
        });
    }

    private function resolverDteParaEvento(DteEvento $evento): DteDocumento
    {
        $dte = DteDocumento::query()
            ->where('evento_invalidacion_id', $evento->id)
            ->first();

        if ($dte !== null) {
            return $dte;
        }

        $codigoDoc = $evento->json_enviado['documento']['codigoGeneracion'] ?? null;
        if (is_string($codigoDoc) && trim($codigoDoc) !== '') {
            $dte = DteDocumento::query()
                ->where('codigo_generacion', strtoupper(trim($codigoDoc)))
                ->first();

            if ($dte !== null) {
                return $dte;
            }
        }

        throw new RuntimeException("No se encontró el DTE asociado al evento de invalidación id={$evento->id}.");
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
    private function aplicarRespuestaMh(DteEvento $evento, DteDocumento $dte, array $resp): DteEvento
    {
        return DB::transaction(function () use ($evento, $dte, $resp): DteEvento {
            $rawRespuesta = $resp['raw'] ?? [
                'http_status' => $resp['http_status'],
                'codigoMsg' => $resp['codigo_msg'],
                'descripcionMsg' => $resp['descripcion_msg'],
            ];

            if ($resp['ok'] && $resp['sello_recepcion'] !== null) {
                $evento->forceFill([
                    'estado' => DteEvento::ESTADO_PROCESADO,
                    'sello_recepcion' => $resp['sello_recepcion'],
                    'fecha_procesamiento' => $this->parsearFechaProcesamiento($resp['fh_procesamiento']),
                    'json_respuesta_mh' => $rawRespuesta,
                    'observaciones_mh' => $resp['observaciones'],
                ])->save();

                $dte->forceFill([
                    'estado' => DteDocumento::ESTADO_INVALIDADO,
                    'evento_invalidacion_id' => $evento->id,
                ])->save();

                // Sincronizar únicamente estado_dte; ventas.estado permanece bajo control de VentaController.
                if (! empty($dte->venta_id)) {
                    DB::table('ventas')
                        ->where('id', $dte->venta_id)
                        ->update([
                            'estado_dte' => DteDocumento::ESTADO_INVALIDADO,
                            'updated_at' => now(),
                        ]);
                }
            } else {
                $nuevoEstado = $resp['estado_mh'] === 'RECHAZADO'
                    ? DteEvento::ESTADO_RECHAZADO
                    : DteEvento::ESTADO_FIRMADO;

                $observaciones = $resp['observaciones'];
                if ($observaciones === [] && filled($resp['descripcion_msg'])) {
                    $observaciones = [(string) $resp['descripcion_msg']];
                }

                $evento->forceFill([
                    'estado' => $nuevoEstado,
                    'json_respuesta_mh' => $rawRespuesta,
                    'observaciones_mh' => $observaciones,
                ])->save();

                // Si MH rechazó el evento, liberar el enlace en el DTE para permitir enviar uno corregido.
                if (
                    $nuevoEstado === DteEvento::ESTADO_RECHAZADO
                    && $dte->estado !== DteDocumento::ESTADO_INVALIDADO
                    && (int) $dte->evento_invalidacion_id === (int) $evento->id
                ) {
                    $dte->forceFill([
                        'evento_invalidacion_id' => null,
                    ])->save();
                }
            }

            return $evento->fresh() ?? $evento;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function construirIdentificacion(DteEvento $evento, DteDocumento $dte, ?string $fusion): array
    {
        $version = (int) config('hacienda.schemas.invalidacion.version', $evento->version_esquema ?: 3);
        $ambiente = str_pad(trim((string) ($evento->ambiente ?: $dte->ambiente)), 2, '0', STR_PAD_LEFT);
        $codigoGeneracion = strtoupper(trim((string) $evento->codigo_generacion));
        $fusionFinal = $this->normalizarFusion($evento->fusion ?? $fusion);

        return [
            'version' => $version,
            'ambiente' => $ambiente,
            'codigoGeneracion' => $codigoGeneracion,
            'fecEmi' => $this->formatearFecha($evento->fecha_evento),
            'horEmi' => $this->formatearHora($evento->hora_evento),
            'fusion' => $fusionFinal,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function construirEmisor(): array
    {
        $cfg = config('hacienda.emisor', []);

        $nit = $this->soloDigitos($cfg['nit'] ?? null);
        $nombre = $this->limpiarTexto($cfg['nombre'] ?? null, 250);
        $codEstableMh = strtoupper(trim((string) ($cfg['cod_estable_mh'] ?? '')));
        $codPuntoVentaMh = strtoupper(trim((string) ($cfg['cod_punto_venta_mh'] ?? '')));
        $telefono = $this->limpiarTelefono($cfg['telefono'] ?? null);
        $correo = $this->limpiarCorreo($cfg['correo'] ?? null);

        $faltantes = [];
        if ($nit === null) {
            $faltantes[] = 'emisor.nit';
        }
        if ($nombre === null) {
            $faltantes[] = 'emisor.nombre';
        }
        if (mb_strlen($codEstableMh, 'UTF-8') !== 4) {
            $faltantes[] = 'emisor.cod_estable_mh (exactamente 4 caracteres, p. ej. M001)';
        }
        if (mb_strlen($codPuntoVentaMh, 'UTF-8') !== 4) {
            $faltantes[] = 'emisor.cod_punto_venta_mh (exactamente 4 caracteres, p. ej. P001)';
        }
        if ($telefono === null) {
            $faltantes[] = 'emisor.telefono (mínimo 8 dígitos)';
        }
        if ($correo === null) {
            $faltantes[] = 'emisor.correo';
        }

        if ($faltantes !== []) {
            throw new InvalidArgumentException(
                'Faltan o son inválidos campos obligatorios del emisor en config/hacienda.php para Invalidación v3: '
                . implode(', ', $faltantes)
            );
        }

        return [
            'nit' => $nit,
            'nombre' => $nombre,
            'codEstableMH' => $codEstableMh,
            'codEstable' => $this->limpiarTexto($cfg['cod_estable'] ?? null, 10),
            'codPuntoVentaMH' => $codPuntoVentaMh,
            'codPuntoVenta' => $this->limpiarTexto($cfg['cod_punto_venta'] ?? null, 15),
            'telefono' => $telefono,
            'correo' => $correo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function construirDocumento(DteDocumento $dte, ?string $codigoGeneracionR): array
    {
        $tipoDte = str_pad(trim((string) $dte->tipo_dte), 2, '0', STR_PAD_LEFT);
        $codigoGeneracion = strtoupper(trim((string) $dte->codigo_generacion));
        $selloRecibido = trim((string) $dte->sello_recepcion);
        $numeroControl = $this->limpiarTexto($dte->numero_control, 31);

        if (! $this->esUuidValido($codigoGeneracion)) {
            throw new InvalidArgumentException("codigo_generacion inválido en DTE id={$dte->id}: '{$codigoGeneracion}'.");
        }

        if (strlen($selloRecibido) !== 40) {
            throw new InvalidArgumentException(
                "sello_recepcion inválido en DTE id={$dte->id}: debe tener exactamente 40 caracteres."
            );
        }

        if ($numeroControl !== null && strlen($numeroControl) !== 31) {
            throw new InvalidArgumentException(
                "numero_control inválido en DTE id={$dte->id}: debe tener exactamente 31 caracteres."
            );
        }

        $receptor = is_array($dte->json_enviado['receptor'] ?? null)
            ? $dte->json_enviado['receptor']
            : [];

        // En CCF (03) el snapshot del receptor usa 'nit' en lugar de tipoDocumento/numDocumento.
        if ($tipoDte === DteDocumento::TIPO_CCF) {
            $numDoc = $this->soloDigitos($receptor['nit'] ?? null);
            $tipoDoc = $numDoc !== null ? '36' : null;
        } else {
            $numDocRaw = $this->limpiarTexto($receptor['numDocumento'] ?? null, 20);
            $tipoDocRaw = $this->limpiarTexto($receptor['tipoDocumento'] ?? null, 2);
            $tipoDoc = $numDocRaw !== null && $tipoDocRaw !== null
                ? str_pad($tipoDocRaw, 2, '0', STR_PAD_LEFT)
                : null;
            $numDoc = $tipoDoc !== null
                ? $this->normalizarNumeroDocumento($tipoDoc, $numDocRaw)
                : null;
        }

        return [
            'tipoDte' => $tipoDte,
            'codigoGeneracion' => $codigoGeneracion,
            'selloRecibido' => $selloRecibido,
            'numeroControl' => $numeroControl,
            'fecEmi' => $this->formatearFecha($dte->fecha_emision),
            'codigoGeneracionR' => $codigoGeneracionR,
            'tipoDocumento' => $tipoDoc,
            'numDocumento' => $numDoc,
            'nombre' => $this->limpiarTexto($receptor['nombre'] ?? null, 250),
            'telefono' => $this->limpiarTelefono($receptor['telefono'] ?? null),
            'correo' => $this->limpiarCorreo($receptor['correo'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{
     *     tipoAnulacion: int,
     *     motivoAnulacion: ?string,
     *     codigoGeneracionR: ?string,
     *     nombreResponsable: string,
     *     tipDocResponsable: string,
     *     numDocResponsable: string,
     *     nombreSolicita: string,
     *     tipDocSolicita: string,
     *     numDocSolicita: string,
     *     fusion: ?string
     * }
     */
    private function normalizarYValidarDatos(DteDocumento $dte, array $datos): array
    {
        $tipoAnulacion = isset($datos['tipoAnulacion']) ? (int) $datos['tipoAnulacion'] : 0;
        if (! in_array($tipoAnulacion, [1, 2, 3], true)) {
            throw new InvalidArgumentException(
                "tipoAnulacion inválido ('{$tipoAnulacion}'). Valores permitidos (CAT-024): 1, 2 o 3."
            );
        }

        $motivoAnulacion = $this->limpiarTexto(
            isset($datos['motivoAnulacion']) ? (string) $datos['motivoAnulacion'] : null,
            200
        );
        if ($tipoAnulacion === 3 && $motivoAnulacion === null) {
            throw new InvalidArgumentException('Cuando tipoAnulacion es 3 (Otro), motivoAnulacion es obligatorio.');
        }

        $codGenRRaw = $this->limpiarTexto(
            isset($datos['codigoGeneracionR']) ? (string) $datos['codigoGeneracionR'] : null,
            36
        );
        $codigoGeneracionR = $codGenRRaw !== null ? strtoupper($codGenRRaw) : null;

        if ($tipoAnulacion === 1) {
            if ($codigoGeneracionR === null || ! $this->esUuidValido($codigoGeneracionR)) {
                throw new InvalidArgumentException(
                    'Cuando tipoAnulacion es 1 (Error en información), codigoGeneracionR debe ser un UUID válido.'
                );
            }
            if ($codigoGeneracionR === strtoupper(trim((string) $dte->codigo_generacion))) {
                throw new InvalidArgumentException(
                    'codigoGeneracionR no puede ser igual al codigo_generacion del DTE que se invalida.'
                );
            }
        } elseif ($tipoAnulacion === 2) {
            if ($codigoGeneracionR !== null) {
                throw new InvalidArgumentException(
                    'Cuando tipoAnulacion es 2 (Rescindir operación), codigoGeneracionR debe ser null.'
                );
            }
        } elseif ($codigoGeneracionR !== null && ! $this->esUuidValido($codigoGeneracionR)) {
            throw new InvalidArgumentException('codigoGeneracionR no tiene formato UUID válido.');
        }

        $nombreResponsable = $this->limpiarTexto(
            isset($datos['nombreResponsable']) ? (string) $datos['nombreResponsable'] : null,
            100
        );
        $tipDocResponsableRaw = $this->limpiarTexto(
            isset($datos['tipDocResponsable']) ? (string) $datos['tipDocResponsable'] : null,
            2
        );
        $tipDocResponsable = $tipDocResponsableRaw !== null ? str_pad($tipDocResponsableRaw, 2, '0', STR_PAD_LEFT) : null;
        $numDocResponsable = $this->normalizarNumeroDocumento(
            $tipDocResponsable,
            isset($datos['numDocResponsable']) ? (string) $datos['numDocResponsable'] : null
        );

        $nombreSolicita = $this->limpiarTexto(
            isset($datos['nombreSolicita']) ? (string) $datos['nombreSolicita'] : null,
            100
        );
        $tipDocSolicitaRaw = $this->limpiarTexto(
            isset($datos['tipDocSolicita']) ? (string) $datos['tipDocSolicita'] : null,
            2
        );
        $tipDocSolicita = $tipDocSolicitaRaw !== null ? str_pad($tipDocSolicitaRaw, 2, '0', STR_PAD_LEFT) : null;
        $numDocSolicita = $this->normalizarNumeroDocumento(
            $tipDocSolicita,
            isset($datos['numDocSolicita']) ? (string) $datos['numDocSolicita'] : null
        );

        $faltantes = [];
        if ($nombreResponsable === null) {
            $faltantes[] = 'nombreResponsable';
        }
        if ($tipDocResponsable === null) {
            $faltantes[] = 'tipDocResponsable';
        }
        if ($numDocResponsable === null) {
            $faltantes[] = 'numDocResponsable';
        }
        if ($nombreSolicita === null) {
            $faltantes[] = 'nombreSolicita';
        }
        if ($tipDocSolicita === null) {
            $faltantes[] = 'tipDocSolicita';
        }
        if ($numDocSolicita === null) {
            $faltantes[] = 'numDocSolicita';
        }

        if ($faltantes !== []) {
            throw new InvalidArgumentException(
                'Faltan campos obligatorios en motivo de invalidación: ' . implode(', ', $faltantes)
            );
        }

        return [
            'tipoAnulacion' => $tipoAnulacion,
            'motivoAnulacion' => $motivoAnulacion,
            'codigoGeneracionR' => $codigoGeneracionR,
            'nombreResponsable' => $nombreResponsable,
            'tipDocResponsable' => $tipDocResponsable,
            'numDocResponsable' => $numDocResponsable,
            'nombreSolicita' => $nombreSolicita,
            'tipDocSolicita' => $tipDocSolicita,
            'numDocSolicita' => $numDocSolicita,
            'fusion' => $this->normalizarFusion(
                isset($datos['fusion']) ? (string) $datos['fusion'] : null
            ),
        ];
    }

    private function normalizarFusion(?string $valor): ?string
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }

        $digitos = $this->soloDigitos($valor);
        if ($digitos === null || preg_match('/^([0-9]{14}|[0-9]{9})$/', $digitos) !== 1) {
            throw new InvalidArgumentException(
                "fusion inválida ('{$valor}'). Debe ser un NIT de 9 o 14 dígitos o null."
            );
        }

        return $digitos;
    }

    private function esUuidValido(string $valor): bool
    {
        return preg_match('/^[A-F0-9]{8}-[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{12}$/', $valor) === 1;
    }

    private function normalizarNumeroDocumento(?string $tipoDoc, ?string $valor): ?string
    {
        $limpio = $this->limpiarTexto($valor, 20);
        if ($limpio === null) {
            return null;
        }

        if ($tipoDoc === '13') {
            $digitos = $this->soloDigitos($limpio);
            if ($digitos !== null && strlen($digitos) === 9) {
                return substr($digitos, 0, 8) . '-' . substr($digitos, 8, 1);
            }
            return $limpio;
        }

        if ($tipoDoc === '36') {
            return $this->soloDigitos($limpio);
        }

        return $limpio;
    }

    private function soloDigitos(mixed $valor): ?string
    {
        if (! is_string($valor) && ! is_numeric($valor)) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string) $valor);
        return ($digitos !== null && $digitos !== '') ? $digitos : null;
    }

    private function limpiarTelefono(mixed $valor): ?string
    {
        $digitos = $this->soloDigitos($valor);
        if ($digitos === null || strlen($digitos) < 8) {
            return null;
        }

        return substr($digitos, 0, 30);
    }

    private function limpiarCorreo(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $correo = $this->limpiarTexto($valor, 100);
        if ($correo === null || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return mb_strtolower($correo, 'UTF-8');
    }

    private function limpiarTexto(?string $valor, int $maxLength = 200): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) preg_replace('/\s+/u', ' ', $valor));
        if ($texto === '') {
            return null;
        }

        return mb_substr($texto, 0, $maxLength, 'UTF-8');
    }

    private function formatearFecha(mixed $valor): string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        return substr(trim((string) $valor), 0, 10);
    }

    private function formatearHora(mixed $valor): string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('H:i:s');
        }

        return substr(trim((string) $valor), 0, 8);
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
