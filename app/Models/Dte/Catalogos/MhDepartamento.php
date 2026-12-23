<?php

namespace App\Models\Dte\Catalogos;

use Illuminate\Database\Eloquent\Relations\HasMany;

class MhDepartamento extends MhCatalogo
{
    protected $table = 'mh_departamentos';

    protected static string $columnaEtiqueta = 'nombre';

    protected $casts = [
        'codigo' => 'string',
    ];

    public function municipios(): HasMany
    {
        return $this->hasMany(MhMunicipio::class, 'departamento_codigo', 'codigo');
    }

    public function distritos(): HasMany
    {
        return $this->hasMany(MhDistrito::class, 'departamento_codigo', 'codigo');
    }
}
