<?php

namespace App\Models\Dte\Catalogos;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection as BaseCollection;

class MhDistrito extends MhCatalogo
{
    protected $table = 'mh_distritos';

    protected static string $columnaEtiqueta = 'nombre';

    protected $casts = [
        'departamento_codigo' => 'string',
        'municipio_codigo'    => 'string',
        'codigo'              => 'string',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(MhDepartamento::class, 'departamento_codigo', 'codigo');
    }

    /**
     * @return Collection<int, self>
     */
    public static function porDepartamento(string $departamentoCodigo): Collection
    {
        return static::todos()
            ->where('departamento_codigo', $departamentoCodigo)
            ->values();
    }

    public static function paraSelectPorDepartamento(string $departamentoCodigo): BaseCollection
    {
        return static::porDepartamento($departamentoCodigo)->pluck('nombre', 'codigo');
    }

    public static function buscar(string $departamentoCodigo, string $codigo): ?self
    {
        return static::todos()->first(
            static fn (self $d): bool => $d->departamento_codigo === $departamentoCodigo
                && $d->codigo === $codigo
        );
    }
}
