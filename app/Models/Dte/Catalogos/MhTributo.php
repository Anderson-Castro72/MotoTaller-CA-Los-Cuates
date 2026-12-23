<?php

namespace App\Models\Dte\Catalogos;

use Illuminate\Database\Eloquent\Collection;

class MhTributo extends MhCatalogo
{
    protected $table = 'mh_tributos';

    protected $casts = [
        'seccion' => 'integer',
        'codigo'  => 'string',
    ];

    /**
     * @return Collection<int, self>
     */
    public static function porSeccion(int $seccion): Collection
    {
        return static::todos()
            ->where('seccion', $seccion)
            ->values();
    }

    public static function buscar(int $seccion, string $codigo): ?self
    {
        return static::todos()->first(
            static fn (self $t): bool => $t->seccion === $seccion
                && $t->codigo === $codigo
        );
    }
}
