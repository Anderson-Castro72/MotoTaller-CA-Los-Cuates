<?php

namespace App\Models\Dte\Catalogos;

class MhUnidadMedida extends MhCatalogo
{
    protected $table = 'mh_unidades_medida';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
