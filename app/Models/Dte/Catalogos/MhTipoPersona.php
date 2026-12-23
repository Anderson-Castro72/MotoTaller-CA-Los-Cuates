<?php

namespace App\Models\Dte\Catalogos;

class MhTipoPersona extends MhCatalogo
{
    protected $table = 'mh_tipos_persona';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
