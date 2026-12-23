<?php

namespace App\Models\Dte\Catalogos;

class MhTipoItem extends MhCatalogo
{
    protected $table = 'mh_tipos_item';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
