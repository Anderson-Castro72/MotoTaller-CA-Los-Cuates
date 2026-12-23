<?php

namespace App\Models\Dte;

use App\Models\Dte\Catalogos\MhTipoContingencia;
use App\Models\Dte\Catalogos\MhTipoDocumentoDte;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class DteDocumento extends Model
{
    protected $table = 'dte_documentos';

    // Tipos DTE soportados por MotoTaller
    public const TIPO_FACTURA         = '01';
    public const TIPO_CCF             = '03';
    public const TIPO_NOTA_CREDITO    = '05';
    public const TIPO_SUJETO_EXCLUIDO = '14';

    // Estados del ciclo de vida (confirmar contra el CHECK constraint de tu migración)
    public const ESTADO_PENDIENTE    = 'PENDIENTE';
    public const ESTADO_FIRMADO      = 'FIRMADO';
    public const ESTADO_PROCESADO    = 'PROCESADO';
    public const ESTADO_RECHAZADO    = 'RECHAZADO';
    public const ESTADO_CONTINGENCIA = 'CONTINGENCIA';
    public const ESTADO_INVALIDADO   = 'INVALIDADO';

    protected $fillable = [
        'venta_id',
        'compra_fse_id',
        'dte_origen_id',
        'dte_reemplazo_id',
        'evento_contingencia_id',
        'evento_invalidacion_id',
        'tipo_dte',
        'version_esquema',
        'ambiente',
        'modelo_facturacion',
        'tipo_transmision',
        'tipo_contingencia',
        'motivo_contingencia',
        'codigo_generacion',
        'numero_control',
        'anio_fiscal',
        'correlativo_anual',
        'estado',
        'sello_recepcion',
        'fecha_emision',
        'hora_emision',
        'fecha_procesamiento',
        'intentos_envio',
        'json_enviado',
        'jws_firmado',
        'json_respuesta_mh',
        'observaciones_mh',
    ];

    protected $hidden = [
        'jws_firmado',
    ];

    protected $casts = [
        'venta_id' => 'string',
        'compra_fse_id'          => 'integer',
        'dte_origen_id'          => 'integer',
        'dte_reemplazo_id'       => 'integer',
        'evento_contingencia_id' => 'integer',
        'evento_invalidacion_id' => 'integer',
        'version_esquema'        => 'integer',
        'modelo_facturacion'     => 'integer',
        'tipo_transmision'       => 'integer',
        'tipo_contingencia'      => 'integer',
        'anio_fiscal'            => 'integer',
        'correlativo_anual'      => 'integer',
        'intentos_envio'         => 'integer',
        'fecha_emision'          => 'date:Y-m-d',
        'fecha_procesamiento'    => 'datetime',
        'json_enviado'           => 'array',
        'json_respuesta_mh'      => 'array',
        'observaciones_mh'       => 'array',
    ];

    /**
     * UUID v4 en MAYÚSCULAS (36 chars) requerido por todos los esquemas MH.
     */
    public static function generarCodigoGeneracion(): string
    {
        return strtoupper((string) Str::uuid());
    }

    // -------------------------------------------------------------------------
    // Relaciones de negocio y trazabilidad DTE
    // -------------------------------------------------------------------------

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'venta_id');
    }

    /**
     * Documento base (ej. CCF '03' al que referencia una Nota de Crédito '05').
     */
    public function dteOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'dte_origen_id');
    }

    /**
     * Documentos derivados (ej. Notas de Crédito emitidas contra este CCF).
     */
    public function documentosDerivados(): HasMany
    {
        return $this->hasMany(self::class, 'dte_origen_id');
    }

    /**
     * Nuevo DTE que reemplaza a este documento tras una invalidación (codigoGeneracionR).
     */
    public function dteReemplazo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'dte_reemplazo_id');
    }

    /**
     * Documento anterior que fue reemplazado por este DTE.
     */
    public function reemplazaA(): HasOne
    {
        return $this->hasOne(self::class, 'dte_reemplazo_id');
    }

    public function eventoContingencia(): BelongsTo
    {
        return $this->belongsTo(DteEvento::class, 'evento_contingencia_id');
    }

    public function eventoInvalidacion(): BelongsTo
    {
        return $this->belongsTo(DteEvento::class, 'evento_invalidacion_id');
    }

    // -------------------------------------------------------------------------
    // Relaciones con catálogos MH
    // -------------------------------------------------------------------------

    public function tipoDocumentoDte(): BelongsTo
    {
        return $this->belongsTo(MhTipoDocumentoDte::class, 'tipo_dte', 'codigo');
    }

    public function tipoContingenciaCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhTipoContingencia::class, 'tipo_contingencia', 'codigo');
    }

    // -------------------------------------------------------------------------
    // Scopes y helpers de estado
    // -------------------------------------------------------------------------

    public function scopeDelAmbiente(Builder $query, ?string $ambiente = null): Builder
    {
        return $query->where('ambiente', $ambiente ?? (string) config('hacienda.ambiente', '00'));
    }

    public function scopePorTipo(Builder $query, string $tipoDte): Builder
    {
        return $query->where('tipo_dte', $tipoDte);
    }

    public function scopeProcesados(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_PROCESADO);
    }

    public function scopePendientes(Builder $query): Builder
    {
        return $query->whereIn('estado', [self::ESTADO_PENDIENTE, self::ESTADO_FIRMADO]);
    }

    public function scopeEnContingencia(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_CONTINGENCIA);
    }

    public function esProcesado(): bool
    {
        return $this->estado === self::ESTADO_PROCESADO && filled($this->sello_recepcion);
    }

    public function esInvalidable(): bool
    {
        return $this->esProcesado() && $this->evento_invalidacion_id === null;
    }

    public function esSimulado(): bool
    {
        return is_array($this->json_respuesta_mh)
            && (bool) ($this->json_respuesta_mh['simulado'] ?? false);
    }
}
