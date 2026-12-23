<?php

namespace App\Models\Dte\Catalogos;

class MhTipoDocumentoIdentificacion extends MhCatalogo
{
    protected $table = 'mh_tipos_documento_identificacion';

    protected $casts = [
        'codigo' => 'string',
    ];
}
