<?php

namespace App\Models\Dte\Catalogos;

class MhCondicionOperacion extends MhCatalogo
{
    protected $table = 'mh_condiciones_operacion';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
