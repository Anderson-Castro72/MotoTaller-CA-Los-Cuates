<?php

namespace App\Models\Dte\Catalogos;

class MhMotivoInvalidacion extends MhCatalogo
{
    protected $table = 'mh_motivos_invalidacion';

    protected $casts = [
        'codigo' => 'integer',
    ];
}
