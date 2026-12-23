<?php

namespace App\Models\Dte\Catalogos;

class MhFormaPago extends MhCatalogo
{
    protected $table = 'mh_formas_pago';

    protected $casts = [
        'codigo' => 'string',
    ];
}
