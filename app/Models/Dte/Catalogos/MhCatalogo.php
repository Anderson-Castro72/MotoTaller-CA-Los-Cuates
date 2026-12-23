<?php

namespace App\Models\Dte\Catalogos;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Cache;

abstract class MhCatalogo extends Model
{
    /**
     * Catálogos oficiales de solo lectura (se actualizan vía MhCatalogosSeeder).
     */
    protected $guarded = ['*'];

    public $timestamps = true;

    protected static string $columnaEtiqueta = 'descripcion';

    protected static string $columnaOrden = 'codigo';

    public static function cacheKey(): string
    {
        return 'mh_catalogo:' . (new static())->getTable();
    }

    /**
     * @return Collection<int, static>
     */
    public static function todos(): Collection
    {
        return Cache::rememberForever(
            static::cacheKey(),
            static fn (): Collection => static::query()->orderBy(static::$columnaOrden)->get()
        );
    }

    /**
     * Devuelve [codigo => etiqueta] listo para <select> en Blade.
     */
    public static function paraSelect(): BaseCollection
    {
        return static::todos()->pluck(static::$columnaEtiqueta, 'codigo');
    }

    public static function porCodigo(string|int $codigo): ?static
    {
        return static::todos()->first(
            static fn (self $item): bool => (string) $item->codigo === (string) $codigo
        );
    }

    public static function etiqueta(string|int $codigo): ?string
    {
        $registro = static::porCodigo($codigo);

        return $registro?->{static::$columnaEtiqueta};
    }

    public static function limpiarCache(): void
    {
        Cache::forget(static::cacheKey());
    }
}
