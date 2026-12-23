<?php

namespace App\Models\Dte\Catalogos;

class MhPais extends MhCatalogo
{
    protected $table = 'mh_paises';

    protected static string $columnaEtiqueta = 'nombre';

    protected $casts = [
        'codigo' => 'string',
    ];
}
