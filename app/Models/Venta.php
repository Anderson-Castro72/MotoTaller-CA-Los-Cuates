<?php

namespace App\Models;

use App\Models\Dte\DteDocumento;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Venta extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'ventas';

    protected $fillable = [
        'orden_entrada_id',
        'cliente_id',
        'subtotal',
        'descuento',
        'total_iva',
        'total_pagar',
        'tipo_documento',
        'estado',
        'uuid_generacion',
        'sello_recepcion',
        'codigo_generacion',
        'estado_dte',
    ];

    // -------------------------------------------------------------------------
    // Relaciones existentes
    // -------------------------------------------------------------------------

    public function detalles(): HasMany
    {
        return $this->hasMany(VentaDetalle::class);
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenEntrada::class, 'orden_entrada_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    // -------------------------------------------------------------------------
    // Relaciones DTE (fuente de verdad fiscal: dte_documentos)
    // -------------------------------------------------------------------------

    public function dteDocumentos(): HasMany
    {
        return $this->hasMany(DteDocumento::class, 'venta_id');
    }

    public function dteActual(): HasOne
    {
        return $this->hasOne(DteDocumento::class, 'venta_id')->latestOfMany();
    }

    public function dteProcesado(): HasOne
    {
        return $this->hasOne(DteDocumento::class, 'venta_id')
            ->where('estado', DteDocumento::ESTADO_PROCESADO)
            ->latestOfMany();
    }

    /**
     * Refleja el resumen en `ventas` para mantener compatibilidad con historial y tickets.
     */
    public function sincronizarResumenDte(DteDocumento $dte): void
    {
        $this->forceFill([
            'codigo_generacion' => $dte->codigo_generacion,
            'sello_recepcion'   => $dte->sello_recepcion,
            'estado_dte'        => $dte->estado,
        ])->save();
    }
}
