<?php

declare(strict_types=1);

return [
    // '00' = Pruebas / Sandbox, '01' = Producción
    'ambiente' => env('DTE_AMBIENTE', '00'),

    // Versiones exactas de tus esquemas locales en database/data/dte/schemas/
    'versiones' => [
        '01' => 2, // fe-f-v2.json
        '03' => 4, // fe-ccf-v4.json
        '05' => 4, // fe-nc-v4.json
        '14' => 2, // fe-fse-v2.json
    ],

    // Datos del emisor (reemplazar en .env cuando el contador entregue credenciales)
    'emisor' => [
        'nit' => env('DTE_EMISOR_NIT', '06140101201010'),
        'nrc' => env('DTE_EMISOR_NRC', '1234567'),
        'nombre' => env('DTE_EMISOR_NOMBRE', 'TALLER DE MOTOS CHITO APARICIO'),
        'nombreComercial' => env('DTE_EMISOR_NOMBRE_COMERCIAL', 'LOS CUATES'),
        'codActividad' => env('DTE_EMISOR_COD_ACTIVIDAD', '45402'),
        'descActividad' => env('DTE_EMISOR_DESC_ACTIVIDAD', 'Venta de partes, piezas y accesorios para motocicletas'),
        'direccion' => [
            'departamento' => env('DTE_EMISOR_DEPTO', '06'),
            'municipio' => env('DTE_EMISOR_MUNI', '20'),
            'distrito' => env('DTE_EMISOR_DISTRITO', '01'),
            'complemento' => env('DTE_EMISOR_DIRECCION', 'Direccion pendiente de confirmar con contador'),
        ],
        'telefono' => env('DTE_EMISOR_TELEFONO', '22220000'),
        'correo' => env('DTE_EMISOR_CORREO', 'facturacion@example.com'),
        // Patrón obligatorio MH: (M|B|S|P) + 3 dígitos y P + 3 dígitos
        'codEstable' => env('DTE_EMISOR_COD_ESTABLE', 'M001'),
        'codPuntoVenta' => env('DTE_EMISOR_COD_PUNTO_VENTA', 'P001'),
    ],

    // Porcentajes fiscales
    'iva_tasa' => 0.13,
    'uni_medida_default' => 59, // CAT-014: Unidad

    // Mapeo de ventas.metodo_pago (en minúsculas) hacia CAT-017 (mh_formas_pago)
    'map_metodos_pago' => [
        'efectivo' => '01',
        'cash' => '01',
        'debito' => '02',
        'tarjeta debito' => '02',
        'tarjeta_debito' => '02',
        'tarjeta' => '03',
        'credito' => '03',
        'tarjeta credito' => '03',
        'tarjeta_credito' => '03',
        'cheque' => '04',
        'transferencia' => '05',
        'deposito' => '05',
        'transfer365' => '05',
        'otro' => '99',
        'otros' => '99',
    ],

        // Servicio local svfe-api-firmador (Spring Boot / JDK 17)
    'firmador' => [
        // Se normaliza la barra final en DteSignerService porque algunas versiones redirigen sin ella
        'url' => env('DTE_FIRMADOR_URL', 'http://127.0.0.1:8113/firmardocumento/'),
        'password_pri' => env('DTE_FIRMADOR_PASSWORD_PRI', ''),
        'activo' => (bool) env('DTE_FIRMADOR_ACTIVO', true),
        'connect_timeout' => (int) env('DTE_FIRMADOR_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('DTE_FIRMADOR_TIMEOUT', 15),
    ],
    
    // API de Facturación Electrónica del Ministerio de Hacienda
    'mh' => [
        'urls' => [
            '00' => env('DTE_MH_URL_PRUEBAS', 'https://apitest.dtes.mh.gob.sv'),
            '01' => env('DTE_MH_URL_PRODUCCION', 'https://api.dtes.mh.gob.sv'),
        ],
        // Credenciales de API MH (se completan cuando el contador habilite pruebas/producción)
        'user' => env('DTE_MH_USER', ''), // Normalmente el NIT sin guiones
        'pwd' => env('DTE_MH_PWD', ''),
        'connect_timeout' => (int) env('DTE_MH_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('DTE_MH_TIMEOUT', 20),
        // Respaldo si el token no trae claim "exp" decodificable (23 horas)
        'token_ttl_segundos' => (int) env('DTE_MH_TOKEN_TTL', 82800),
        'token_cache_prefix' => 'dte_mh_token_',
    ],

];
