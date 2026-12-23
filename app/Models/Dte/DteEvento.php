<?php

namespace App\Models\Dte;

use App\Models\Dte\Catalogos\MhMotivoInvalidacion;
use App\Models\Dte\Catalogos\MhTipoContingencia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DteEvento extends Model
{
    protected $table = 'dte_eventos';

    // Tipos de evento (confirmar contra el CHECK constraint de tu migración)
    public const TIPO_CONTINGENCIA = 'CONTINGENCIA';
    public const TIPO_INVALIDACION = 'INVALIDACION';

    // Estados (confirmar contra el CHECK constraint de tu migración)
    public const ESTADO_PENDIENTE = 'PENDIENTE';
    public const ESTADO_FIRMADO   = 'FIRMADO';
    public const ESTADO_PROCESADO = 'PROCESADO';
    public const ESTADO_RECHAZADO = 'RECHAZADO';

    protected $fillable = [
        'tipo_evento',
        'version_esquema',
        'ambiente',
        'codigo_generacion',
        'fusion',
        'fecha_evento',
        'hora_evento',
        'estado',
        'sello_recepcion',
        'fecha_procesamiento',
        'intentos_envio',
        'tipo_contingencia',
        'motivo_contingencia',
        'fecha_inicio',
        'hora_inicio',
        'fecha_fin',
        'hora_fin',
        'tipo_invalidacion',
        'motivo_invalidacion',
        'json_enviado',
        'jws_firmado',
        'json_respuesta_mh',
        'observaciones_mh',
    ];

    protected $hidden = [
        'jws_firmado',
    ];

    protected $casts = [
        'version_esquema'     => 'integer',
        'intentos_envio'      => 'integer',
        'tipo_contingencia'   => 'integer',
        'tipo_invalidacion'   => 'integer',
        'fecha_evento'        => 'date:Y-m-d',
        'fecha_inicio'        => 'date:Y-m-d',
        'fecha_fin'           => 'date:Y-m-d',
        'fecha_procesamiento' => 'datetime',
        'json_enviado'        => 'array',
        'json_respuesta_mh'   => 'array',
        'observaciones_mh'    => 'array',
    ];

    public static function generarCodigoGeneracion(): string
    {
        return strtoupper((string) Str::uuid());
    }

    // -------------------------------------------------------------------------
    // Relaciones
    // -------------------------------------------------------------------------

    public function documentosContingencia(): HasMany
    {
        return $this->hasMany(DteDocumento::class, 'evento_contingencia_id');
    }

    public function documentosInvalidados(): HasMany
    {
        return $this->hasMany(DteDocumento::class, 'evento_invalidacion_id');
    }

    public function tipoContingenciaCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhTipoContingencia::class, 'tipo_contingencia', 'codigo');
    }

    public function motivoInvalidacionCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhMotivoInvalidacion::class, 'tipo_invalidacion', 'codigo');
    }

    // -------------------------------------------------------------------------
    // Scopes y helpers
    // -------------------------------------------------------------------------

    public function scopeDelAmbiente(Builder $query, ?string $ambiente = null): Builder
    {
        return $query->where('ambiente', $ambiente ?? (string) config('hacienda.ambiente', '00'));
    }

    public function scopeContingencia(Builder $query): Builder
    {
        return $query->where('tipo_evento', self::TIPO_CONTINGENCIA);
    }

    public function scopeInvalidacion(Builder $query): Builder
    {
        return $query->where('tipo_evento', self::TIPO_INVALIDACION);
    }

    public function scopeProcesados(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_PROCESADO);
    }

    public function esContingencia(): bool
    {
        return $this->tipo_evento === self::TIPO_CONTINGENCIA;
    }

    public function esInvalidacion(): bool
    {
        return $this->tipo_evento === self::TIPO_INVALIDACION;
    }

    public function esProcesado(): bool
    {
        return $this->estado === self::ESTADO_PROCESADO && filled($this->sello_recepcion);
    }
}
