<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use Illuminate\Pagination\Paginator;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // ... conserva aquí lo que ya tengas (ej. Paginator::useBootstrapFive())

        $this->validarConfiguracionHacienda();
    }

    private function validarConfiguracionHacienda(): void
    {
        $ambiente      = config('hacienda.ambiente');
        $modoSimulado  = (bool) config('hacienda.modo_simulado');

        if (! in_array($ambiente, ['00', '01'], true)) {
            throw new RuntimeException(
                "Configuración MH inválida: MH_AMBIENTE debe ser '00' (pruebas) o '01' (producción). Valor actual: '{$ambiente}'."
            );
        }

        // Bloqueo principal: prohibido emitir DTEs simulados en producción o con ambiente '01'
        if ($modoSimulado && ($this->app->isProduction() || $ambiente === '01')) {
            throw new RuntimeException(
                'BLOQUEO DE SEGURIDAD DTE: MH_MODO_SIMULADO no puede estar en true cuando APP_ENV=production o MH_AMBIENTE=01.'
            );
        }

        // Validar longitudes de ambos pares de códigos siempre que no sean null
        $codEstable      = config('hacienda.emisor.cod_estable');
        $codPuntoVenta   = config('hacienda.emisor.cod_punto_venta');
        $codEstableMh    = config('hacienda.emisor.cod_estable_mh');
        $codPuntoVentaMh = config('hacienda.emisor.cod_punto_venta_mh');

        if ($codEstable !== null && strlen($codEstable) !== 4) {
            throw new RuntimeException(
                "MH_COD_ESTABLE debe tener exactamente 4 caracteres (requerido por F v2, CCF v4 y FSE v2) o quedar vacío para null."
            );
        }

        if ($codPuntoVenta !== null && (strlen($codPuntoVenta) < 1 || strlen($codPuntoVenta) > 15)) {
            throw new RuntimeException(
                'MH_COD_PUNTO_VENTA debe tener entre 1 y 15 caracteres o quedar vacío para null.'
            );
        }

        if ($codEstableMh !== null && strlen($codEstableMh) !== 4) {
            throw new RuntimeException(
                'MH_COD_ESTABLE_MH debe tener exactamente 4 caracteres.'
            );
        }

        if ($codPuntoVentaMh !== null && strlen($codPuntoVentaMh) !== 4) {
            throw new RuntimeException(
                'MH_COD_PUNTO_VENTA_MH debe tener exactamente 4 caracteres.'
            );
        }

        $controlEstable     = (string) config('hacienda.emisor.control_estable');
        $controlPuntoVenta  = (string) config('hacienda.emisor.control_punto_venta');

        if (! preg_match('/^[MBSP]\d{3}$/', $controlEstable) || ! preg_match('/^P\d{3}$/', $controlPuntoVenta)) {
            throw new RuntimeException(
                'MH_CONTROL_ESTABLE debe cumplir ^[MBSP]\\d{3}$ (ej. M001) y MH_CONTROL_PUNTO_VENTA debe cumplir ^P\\d{3}$ (ej. P001).'
            );
        }

        // Validaciones estrictas cuando se desactiva el modo simulado (excepto en unit tests)
        if (! $modoSimulado && ! $this->app->runningUnitTests()) {
            $requeridos = [
                'MH_EMISOR_NIT'         => config('hacienda.emisor.nit'),
                'MH_EMISOR_NRC'         => config('hacienda.emisor.nrc'),
                'MH_EMISOR_NOMBRE'      => config('hacienda.emisor.nombre'),
                'MH_EMISOR_DEPARTAMENTO'=> config('hacienda.emisor.direccion.departamento'),
                'MH_EMISOR_MUNICIPIO'   => config('hacienda.emisor.direccion.municipio'),
                'MH_EMISOR_DISTRITO'    => config('hacienda.emisor.direccion.distrito'),
                'MH_COD_ESTABLE_MH'     => $codEstableMh,
                'MH_COD_PUNTO_VENTA_MH' => $codPuntoVentaMh,
                'MH_FIRMADOR_URL'       => config('hacienda.firmador_url'),
                'MH_USUARIO_API'        => config('hacienda.credenciales.usuario_api'),
                'MH_PASSWORD_API'       => config('hacienda.credenciales.password_api'),
                'MH_PASSWORD_PRI'       => config('hacienda.credenciales.password_pri'),
                'MH_CERTIFICADO_PATH'   => config('hacienda.credenciales.certificado_path'),
            ];

            $faltantes = array_keys(array_filter(
                $requeridos,
                static fn ($valor) => $valor === null || trim((string) $valor) === ''
            ));

            if ($faltantes !== []) {
                throw new RuntimeException(
                    'Faltan variables obligatorias para operar con MH (MH_MODO_SIMULADO=false): ' . implode(', ', $faltantes)
                );
            }

            $nit = (string) config('hacienda.emisor.nit');
            if (! preg_match('/^(\d{9}|\d{14})$/', $nit)) {
                throw new RuntimeException(
                    'MH_EMISOR_NIT debe contener 9 dígitos (DUI homologado) o 14 dígitos (jurídico), sin guiones.'
                );
            }

            $nrc = (string) config('hacienda.emisor.nrc');
            if (! preg_match('/^\d{2,8}$/', $nrc)) {
                throw new RuntimeException(
                    'MH_EMISOR_NRC debe contener entre 2 y 8 dígitos, sin guiones.'
                );
            }

            $tipoEstable = (string) config('hacienda.emisor.tipo_establecimiento');
            if (! in_array($tipoEstable, ['01', '02', '04', '07'], true)) {
                throw new RuntimeException(
                    "MH_EMISOR_TIPO_ESTABLECIMIENTO inválido ('{$tipoEstable}'). Valores CAT-009: 01, 02, 04, 07."
                );
            }

            $certPath = (string) config('hacienda.credenciales.certificado_path');
            if (! file_exists($certPath)) {
                throw new RuntimeException(
                    "No se encontró el certificado MH en MH_CERTIFICADO_PATH: {$certPath}"
                );
            }
        }
    }
}
