<?php

namespace App\Models;

use App\Models\Dte\Catalogos\MhActividadEconomica;
use App\Models\Dte\Catalogos\MhDepartamento;
use App\Models\Dte\Catalogos\MhDistrito;
use App\Models\Dte\Catalogos\MhMunicipio;
use App\Models\Dte\Catalogos\MhPais;
use App\Models\Dte\Catalogos\MhTipoDocumentoIdentificacion;
use App\Models\Dte\Catalogos\MhTipoPersona;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cliente extends Model
{
    use HasFactory;

    protected $fillable = [
        // Campos existentes
        'nombre',
        'dui',
        'telefono',
        'direccion',
        'email',
        'nit',
        'nrc',
        'actividad_economica',

        // Campos nuevos para DTE (MH)
        'nombre_comercial',
        'tipo_persona',
        'tipo_documento',
        'num_documento_otro',
        'cod_actividad',
        'pais_codigo',
        'departamento_codigo',
        'municipio_codigo',
        'distrito_codigo',
    ];

    protected $casts = [
        'tipo_persona' => 'integer',
    ];

    // -------------------------------------------------------------------------
    // Relaciones de negocio
    // -------------------------------------------------------------------------

    // Relación: Un cliente puede tener muchas motos
    public function motocicletas(): BelongsToMany
    {
        return $this->belongsToMany(Motocicleta::class, 'cliente_motocicleta');
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    // -------------------------------------------------------------------------
    // Relaciones con catálogos MH (llave simple)
    // -------------------------------------------------------------------------

    public function tipoPersonaCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhTipoPersona::class, 'tipo_persona', 'codigo');
    }

    public function tipoDocumentoCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhTipoDocumentoIdentificacion::class, 'tipo_documento', 'codigo');
    }

    public function actividadEconomicaCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhActividadEconomica::class, 'cod_actividad', 'codigo');
    }

    public function paisCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhPais::class, 'pais_codigo', 'codigo');
    }

    public function departamentoCatalogo(): BelongsTo
    {
        return $this->belongsTo(MhDepartamento::class, 'departamento_codigo', 'codigo');
    }

    // -------------------------------------------------------------------------
    // Helpers para catálogos MH con llave compuesta (departamento + código)
    // -------------------------------------------------------------------------

    public function municipioCatalogo(): ?MhMunicipio
    {
        if (! $this->departamento_codigo || ! $this->municipio_codigo) {
            return null;
        }

        return MhMunicipio::buscar((string) $this->departamento_codigo, (string) $this->municipio_codigo);
    }

    public function distritoCatalogo(): ?MhDistrito
    {
        if (! $this->departamento_codigo || ! $this->distrito_codigo) {
            return null;
        }

        return MhDistrito::buscar((string) $this->departamento_codigo, (string) $this->distrito_codigo);
    }

    /**
     * Valida requisitos mínimos para emitir Comprobante de Crédito Fiscal (03).
     * En fe-ccf-v4.json, nombreComercial, telefono y correo aceptan null.
     */
    public function tieneDatosCompletosParaCcf(): bool
    {
        return filled($this->nit)
            && filled($this->nrc)
            && filled($this->nombre)
            && filled($this->cod_actividad)
            && filled($this->departamento_codigo)
            && filled($this->municipio_codigo)
            && filled($this->distrito_codigo)
            && filled($this->direccion);
    }
}
