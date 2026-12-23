<?php

declare(strict_types=1);

$ambiente = str_pad(trim((string) env('MH_AMBIENTE', '00')), 2, '0', STR_PAD_LEFT);

$urlPruebas = rtrim((string) env('MH_URL_PRUEBAS', 'https://apitest.dtes.mh.gob.sv'), '/');
$urlProduccion = rtrim((string) env('MH_URL_PRODUCCION', 'https://api.dtes.mh.gob.sv'), '/');
$urlBase = $ambiente === '01' ? $urlProduccion : $urlPruebas;

$firmadorUrl = rtrim(trim((string) env('MH_FIRMADOR_URL', 'http://127.0.0.1:8113/firmardocumento/')), '/') . '/';

$codEstableRaw      = trim((string) env('MH_COD_ESTABLE', ''));
$codPuntoVentaRaw   = trim((string) env('MH_COD_PUNTO_VENTA', ''));
$codEstableMhRaw    = trim((string) env('MH_COD_ESTABLE_MH', ''));
$codPuntoVentaMhRaw = trim((string) env('MH_COD_PUNTO_VENTA_MH', ''));
$nombreComercialRaw = trim((string) env('MH_EMISOR_NOMBRE_COMERCIAL', ''));

return [
    /*
    |--------------------------------------------------------------------------
    | Modo de operación, ambiente y zona horaria
    |--------------------------------------------------------------------------
    | ambiente: '00' = Pruebas, '01' = Producción
    | modo_simulado: true solo permitido fuera de producción y con ambiente '00'
    */
    'ambiente'      => $ambiente,
    'modo_simulado' => filter_var(env('MH_MODO_SIMULADO', true), FILTER_VALIDATE_BOOLEAN),
    'timezone'      => trim((string) env('MH_TIMEZONE', 'America/El_Salvador')),
    'timeout'       => (int) env('MH_TIMEOUT', 20),

    'tipo_modelo_default'    => 1, // 1 = Modelo Facturación Previo
    'tipo_operacion_default' => 1, // 1 = Transmisión Normal
    'tipo_moneda'            => 'USD',

    /*
    |--------------------------------------------------------------------------
    | Parámetros fiscales y mapeo de pagos POS -> CAT-017
    |--------------------------------------------------------------------------
    */
    'iva_tasa'           => 0.13,
    'uni_medida_default' => 59, // CAT-014: Unidad

    'map_metodos_pago' => [
        'efectivo'        => '01',
        'cash'            => '01',
        'debito'          => '02',
        'tarjeta debito'  => '02',
        'tarjeta_debito'  => '02',
        'tarjeta'         => '03',
        'credito'         => '03',
        'tarjeta credito' => '03',
        'tarjeta_credito' => '03',
        'cheque'          => '04',
        'transferencia'   => '05',
        'deposito'        => '05',
        'transfer365'     => '05',
        'otro'            => '99',
        'otros'           => '99',
    ],

    /*
    |--------------------------------------------------------------------------
    | Endpoints API Hacienda y Firmador local (incluye bloques estructurados)
    |--------------------------------------------------------------------------
    */
    'url_base'     => $urlBase,
    'firmador_url' => $firmadorUrl,

    'rutas' => [
        'auth'          => trim((string) env('MH_RUTA_AUTH', '/seguridad/auth')),
        'recepcion_dte' => trim((string) env('MH_RUTA_RECEPCION_DTE', '/fesv/recepciondte')),
        // Verificar contra Swagger/documentación oficial de MH al habilitar ambiente 00
        'consulta_dte'  => trim((string) env('MH_RUTA_CONSULTA_DTE', '/fesv/consultadte')),
        'invalidacion'  => trim((string) env('MH_RUTA_INVALIDACION', '/fesv/anulardte')),
        'contingencia'  => trim((string) env('MH_RUTA_CONTINGENCIA', '/fesv/contingencia')),
    ],

    'firmador' => [
        'url'             => $firmadorUrl,
        'activo'          => filter_var(env('MH_FIRMADOR_ACTIVO', true), FILTER_VALIDATE_BOOLEAN),
        'connect_timeout' => (int) env('MH_FIRMADOR_CONNECT_TIMEOUT', 5),
        'timeout'         => (int) env('MH_FIRMADOR_TIMEOUT', 15),
    ],

    'mh' => [
        'urls' => [
            '00' => $urlPruebas,
            '01' => $urlProduccion,
        ],
        'connect_timeout'    => (int) env('MH_CONNECT_TIMEOUT', 5),
        'timeout'            => (int) env('MH_TIMEOUT', 20),
        'token_ttl_segundos' => (int) env('MH_TOKEN_TTL', 82800), // Respaldo 23h si el JWT no trae exp
        'token_cache_prefix' => 'dte_mh_token_',
    ],

    /*
    |--------------------------------------------------------------------------
    | Credenciales y certificado (.crt)
    |--------------------------------------------------------------------------
    */
    'credenciales' => [
        'usuario_api'      => trim((string) env('MH_USUARIO_API', '')),
        'password_api'     => (string) env('MH_PASSWORD_API', ''),
        'password_pri'     => (string) env('MH_PASSWORD_PRI', ''),
        'certificado_path' => trim((string) env('MH_CERTIFICADO_PATH', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Datos del emisor y ambos pares de códigos
    |--------------------------------------------------------------------------
    */
    'emisor' => [
        'nit'                  => trim((string) env('MH_EMISOR_NIT', '')),
        'nrc'                  => trim((string) env('MH_EMISOR_NRC', '')),
        'nombre'               => trim((string) env('MH_EMISOR_NOMBRE', '')),
        'nombre_comercial'     => $nombreComercialRaw !== '' ? $nombreComercialRaw : null,
        'cod_actividad'        => trim((string) env('MH_EMISOR_COD_ACTIVIDAD', '45403')),
        'desc_actividad'       => trim((string) env('MH_EMISOR_DESC_ACTIVIDAD', 'Mantenimiento y reparación de motocicletas')),
        'tipo_establecimiento' => trim((string) env('MH_EMISOR_TIPO_ESTABLECIMIENTO', '02')), // CAT-009
        'telefono'             => trim((string) env('MH_EMISOR_TELEFONO', '')),
        'correo'               => trim((string) env('MH_EMISOR_CORREO', '')),

        'direccion' => [
            'departamento' => trim((string) env('MH_EMISOR_DEPARTAMENTO', '')),
            'municipio'    => trim((string) env('MH_EMISOR_MUNICIPIO', '')),
            'distrito'     => trim((string) env('MH_EMISOR_DISTRITO', '')),
            'complemento'  => trim((string) env('MH_EMISOR_COMPLEMENTO', '')),
        ],

        // Par 1: asignados por el contribuyente (fe-f-v2, fe-ccf-v4, fe-fse-v2, invalidacion-v3)
        'cod_estable'          => $codEstableRaw !== '' ? $codEstableRaw : null,
        'cod_punto_venta'      => $codPuntoVentaRaw !== '' ? $codPuntoVentaRaw : null,

        // Par 2: asignados por el MH (invalidacion-v3 [no nulos] y contingencia-v4 [nullable])
        'cod_estable_mh'       => $codEstableMhRaw !== '' ? $codEstableMhRaw : null,
        'cod_punto_venta_mh'   => $codPuntoVentaMhRaw !== '' ? $codPuntoVentaMhRaw : null,

        // Segmentos para numeroControl: DTE-XX-{control_estable}{control_punto_venta}-{correlativo 15}
        'control_estable'      => trim((string) env('MH_CONTROL_ESTABLE', 'M001')),
        'control_punto_venta'  => trim((string) env('MH_CONTROL_PUNTO_VENTA', 'P001')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Responsable predeterminado para eventos de invalidación / contingencia
    |--------------------------------------------------------------------------
    */
    'responsable' => [
        'nombre'   => trim((string) env('MH_RESPONSABLE_NOMBRE', '')),
        'tipo_doc' => trim((string) env('MH_RESPONSABLE_TIPO_DOC', '13')), // CAT-022 (13 = DUI)
        'num_doc'  => trim((string) env('MH_RESPONSABLE_NUM_DOC', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Esquemas JSON oficiales (verificados contra svfe-json-schemas.zip)
    |--------------------------------------------------------------------------
    */
    'schemas_path' => database_path('data/dte/schemas'),

    'schemas' => [
        '01' => [
            'version'              => 2,
            'archivo'              => 'fe-f-v2.json',
            'usa_codigos_emisor'   => true,
            'usa_codigos_mh'       => false,
            'usa_nombre_comercial' => true,
        ],
        '03' => [
            'version'              => 4,
            'archivo'              => 'fe-ccf-v4.json',
            'usa_codigos_emisor'   => true,
            'usa_codigos_mh'       => false,
            'usa_nombre_comercial' => true,
        ],
        '05' => [
            'version'              => 4,
            'archivo'              => 'fe-nc-v4.json',
            'usa_codigos_emisor'   => false,
            'usa_codigos_mh'       => false,
            'usa_nombre_comercial' => true,
        ],
        '14' => [
            'version'              => 2,
            'archivo'              => 'fe-fse-v2.json',
            'usa_codigos_emisor'   => true,
            'usa_codigos_mh'       => false,
            'usa_nombre_comercial' => false,
        ],
        'invalidacion' => [
            'version'             => 3,
            'archivo'             => 'invalidacion-schema-v3.json',
            'usa_codigos_emisor'  => true,
            'usa_codigos_mh'      => true,
            'codigos_mh_nullable' => false,
        ],
        'contingencia' => [
            'version'             => 4,
            'archivo'             => 'contingencia-schema-v4.json',
            'usa_codigos_emisor'  => false,
            'usa_codigos_mh'      => true,
            'codigos_mh_nullable' => true,
        ],
    ],
];
