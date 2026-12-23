<?php

$ambiente = trim((string) env('MH_AMBIENTE', '00'));

$urlBase = $ambiente === '01'
    ? rtrim((string) env('MH_URL_PRODUCCION', 'https://api.dtes.mh.gob.sv'), '/')
    : rtrim((string) env('MH_URL_PRUEBAS', 'https://apitest.dtes.mh.gob.sv'), '/');

$codEstableRaw        = trim((string) env('MH_COD_ESTABLE', ''));
$codPuntoVentaRaw     = trim((string) env('MH_COD_PUNTO_VENTA', ''));
$codEstableMhRaw      = trim((string) env('MH_COD_ESTABLE_MH', ''));
$codPuntoVentaMhRaw   = trim((string) env('MH_COD_PUNTO_VENTA_MH', ''));
$nombreComercialRaw   = trim((string) env('MH_EMISOR_NOMBRE_COMERCIAL', ''));

return [
    /*
    |--------------------------------------------------------------------------
    | Modo de operación y ambiente MH
    |--------------------------------------------------------------------------
    | ambiente: '00' = Pruebas, '01' = Producción
    | modo_simulado: true solo permitido fuera de producción y con ambiente '00'
    */
    'ambiente'      => $ambiente,
    'modo_simulado' => filter_var(env('MH_MODO_SIMULADO', true), FILTER_VALIDATE_BOOLEAN),
    'timeout'       => (int) env('MH_TIMEOUT', 15),

    'tipo_modelo_default'    => 1, // 1 = Modelo Facturación Previo
    'tipo_operacion_default' => 1, // 1 = Transmisión Normal
    'tipo_moneda'            => 'USD',

    /*
    |--------------------------------------------------------------------------
    | Endpoints API Hacienda y Firmador local
    |--------------------------------------------------------------------------
    */
    'url_base'     => $urlBase,
    'firmador_url' => trim((string) env('MH_FIRMADOR_URL', 'http://127.0.0.1:8113/firmardocumento/')),

    'rutas' => [
        'auth'          => '/seguridad/auth',
        'recepcion_dte' => '/fesv/recepciondte',
        'consulta_dte'  => '/fesv/consultadte',
        'invalidacion'  => '/fesv/anulardte',
        'contingencia'  => '/fesv/contingencia',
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

        // Segmentos para numeroControl: DTE-XX-{estable_control}{punto_venta_control}-{correlativo 15}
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
            'version'             => 2,
            'archivo'             => 'fe-f-v2.json',
            'usa_codigos_emisor'  => true,
            'usa_codigos_mh'      => false,
            'usa_nombre_comercial'=> true,
        ],
        '03' => [
            'version'             => 4,
            'archivo'             => 'fe-ccf-v4.json',
            'usa_codigos_emisor'  => true,
            'usa_codigos_mh'      => false,
            'usa_nombre_comercial'=> true,
        ],
        '05' => [
            'version'             => 4,
            'archivo'             => 'fe-nc-v4.json',
            'usa_codigos_emisor'  => false,
            'usa_codigos_mh'      => false,
            'usa_nombre_comercial'=> true,
        ],
        '14' => [
            'version'             => 2,
            'archivo'             => 'fe-fse-v2.json',
            'usa_codigos_emisor'  => true,
            'usa_codigos_mh'      => false,
            'usa_nombre_comercial'=> false,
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
