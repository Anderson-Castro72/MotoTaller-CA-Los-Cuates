<?php

namespace App\Models\Dte\Catalogos;

class MhTipoContingencia extends MhCatalogo
{
    protected $table = 'mh_tipos_contingencia';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
