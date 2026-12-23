<?php

namespace App\Models\Dte\Catalogos;

class MhTipoDocumentoDte extends MhCatalogo
{
    protected $table = 'mh_tipos_documento_dte';

    protected $casts = [
        'codigo' => 'string',
    ];
}
