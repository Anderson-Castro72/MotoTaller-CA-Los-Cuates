<?php

namespace App\Models\Dte\Catalogos;

class MhTipoGeneracion extends MhCatalogo
{
    protected $table = 'mh_tipos_generacion';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
