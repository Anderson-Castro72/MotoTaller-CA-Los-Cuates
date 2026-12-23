<?php

namespace App\Models\Dte\Catalogos;

class MhPlazo extends MhCatalogo
{
    protected $table = 'mh_plazos';

    protected $casts = [
        'codigo' => 'string',
    ];
}
