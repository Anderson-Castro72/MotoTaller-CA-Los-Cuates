<?php

namespace App\Models\Dte\Catalogos;

class MhActividadEconomica extends MhCatalogo
{
    protected $table = 'mh_actividades_economicas';

    protected $casts = [
        'codigo' => 'string',
    ];
}
