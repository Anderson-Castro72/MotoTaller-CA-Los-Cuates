<?php

declare(strict_types=1);

namespace App\Services\Dte;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class DteMhClient
{
    /**
     * Obtiene y cachea el token JWT de MH para el ambiente indicado.
     */
    public function obtenerToken(?string $ambiente = null, bool $forzarRenovacion = false): string
    {
        $amb = $this->resolverAmbiente($ambiente);
        $cacheKey = (string) config('hacienda.mh.token_cache_prefix', 'dte_mh_token_') . $amb;

        if ($forzarRenovacion) {
            Cache::forget($cacheKey);
        } else {
            $cacheado = Cache::get($cacheKey);
            if (is_string($cacheado) && $cacheado !== '') {
                return $cacheado;
            }
        }

        $user = trim((string) config('hacienda.credenciales.usuario_api', ''));
        $pwd = (string) config('hacienda.credenciales.password_api', '');

        if ($user === '' || $pwd === '') {
            throw new InvalidArgumentException('Faltan configurar MH_USUARIO_API y/o MH_PASSWORD_API en .env para autenticar con MH.');
        }

        $url = $this->baseUrl($amb) . '/' . ltrim((string) config('hacienda.rutas.auth', '/seguridad/auth'), '/');

        try {
            $response = Http::connectTimeout((int) config('hacienda.mh.connect_timeout', 5))
                ->timeout((int) config('hacienda.mh.timeout', 20))
                ->asForm()
                ->acceptJson()
                ->post($url, [
                    'user' => $user,
                    'pwd' => $pwd,
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                "Error de conexión al autenticar con MH ({$url}): {$e->getMessage()}",
                0,
                $e
            );
        }

        $data = $response->json();

        if (! $response->successful() || ! is_array($data)) {
            throw new RuntimeException(
                "MH rechazó la autenticación (HTTP {$response->status()}): "
                . mb_substr($response->body(), 0, 500, 'UTF-8')
            );
        }

        $status = strtoupper(trim((string) ($data['status'] ?? '')));
        $rawToken = (string) ($data['body']['token'] ?? '');
        $token = trim((string) preg_replace('/^Bearer\s+/i', '', $rawToken));

        if ($status !== 'OK' || $token === '') {
            $detalle = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            throw new RuntimeException("Respuesta de autenticación MH inválida: {$detalle}");
        }

        $ttl = $this->calcularTtlSegundos($token);
        if ($ttl > 0) {
            Cache::put($cacheKey, $token, $ttl);
        }

        return $token;
    }

    /**
     * Envía un DTE firmado (JWS) al endpoint de recepción de MH.
     * Reintenta una sola vez si MH devuelve HTTP 401 (token expirado/revocado).
     *
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     estado_mh: ?string,
     *     sello_recepcion: ?string,
     *     fh_procesamiento: ?string,
     *     codigo_msg: ?string,
     *     descripcion_msg: ?string,
     *     observaciones: array<int, string>,
     *     raw: array<string, mixed>|null
     * }
     */
    public function enviarDte(
        string $tipoDte,
        int $version,
        string $jwsFirmado,
        string $codigoGeneracion,
        int $idEnvio = 1,
        ?string $ambiente = null
    ): array {
        $amb = $this->resolverAmbiente($ambiente);
        $tipoNormalizado = str_pad(trim($tipoDte), 2, '0', STR_PAD_LEFT);
        $url = $this->baseUrl($amb) . '/' . ltrim((string) config('hacienda.rutas.recepcion_dte', '/fesv/recepciondte'), '/');

        $payload = [
            'ambiente' => $amb,
            'idEnvio' => $idEnvio,
            'version' => $version,
            'tipoDte' => $tipoNormalizado,
            'documento' => trim($jwsFirmado),
            'codigoGeneracion' => strtoupper(trim($codigoGeneracion)),
        ];

        $token = $this->obtenerToken($amb);
        $response = $this->postConToken($url, $token, $payload);

        if ($response->status() === 401) {
            $token = $this->obtenerToken($amb, forzarRenovacion: true);
            $response = $this->postConToken($url, $token, $payload);
        }

        return $this->normalizarRespuesta($response->status(), $response->json(), $response->body());
    }

    /**
     * Consulta el estado de un DTE en MH (usar antes de retransmitir tras un timeout).
     *
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     estado_mh: ?string,
     *     sello_recepcion: ?string,
     *     fh_procesamiento: ?string,
     *     codigo_msg: ?string,
     *     descripcion_msg: ?string,
     *     observaciones: array<int, string>,
     *     raw: array<string, mixed>|null
     * }
     */
    public function consultarDte(
        string $tipoDte,
        string $codigoGeneracion,
        ?string $nitEmisor = null,
        ?string $ambiente = null
    ): array {
        $amb = $this->resolverAmbiente($ambiente);
        $nitLimpio = preg_replace('/\D+/', '', (string) ($nitEmisor ?? config('hacienda.emisor.nit', ''))) ?? '';
        $url = $this->baseUrl($amb) . '/' . ltrim((string) config('hacienda.rutas.consulta_dte', '/fesv/consultadte'), '/');

        $payload = [
            'nitEmisor' => $nitLimpio,
            'tdte' => str_pad(trim($tipoDte), 2, '0', STR_PAD_LEFT),
            'codigoGeneracion' => strtoupper(trim($codigoGeneracion)),
        ];

        $token = $this->obtenerToken($amb);
        $response = $this->postConToken($url, $token, $payload);

        if ($response->status() === 401) {
            $token = $this->obtenerToken($amb, forzarRenovacion: true);
            $response = $this->postConToken($url, $token, $payload);
        }

        return $this->normalizarRespuesta($response->status(), $response->json(), $response->body());
    }

        /**
     * Envía un evento de invalidación firmado (JWS) al endpoint de MH (/fesv/anulardte).
     * Reintenta una sola vez si MH devuelve HTTP 401 (token expirado/revocado).
     *
     * Nota: al habilitar credenciales, confirma en el Swagger oficial de MH si la versión 3
     * mantiene exactamente las llaves { ambiente, idEnvio, version, documento }.
     *
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     estado_mh: ?string,
     *     sello_recepcion: ?string,
     *     fh_procesamiento: ?string,
     *     codigo_msg: ?string,
     *     descripcion_msg: ?string,
     *     observaciones: array<int, string>,
     *     raw: array<string, mixed>|null
     * }
     */
    public function enviarInvalidacion(
        int $version,
        string $jwsFirmado,
        int $idEnvio = 1,
        ?string $ambiente = null
    ): array {
        $amb = $this->resolverAmbiente($ambiente);
        $url = $this->baseUrl($amb) . '/' . ltrim((string) config('hacienda.rutas.invalidacion', '/fesv/anulardte'), '/');

        $payload = [
            'ambiente' => $amb,
            'idEnvio' => $idEnvio,
            'version' => $version,
            'documento' => trim($jwsFirmado),
        ];

        $token = $this->obtenerToken($amb);
        $response = $this->postConToken($url, $token, $payload);

        if ($response->status() === 401) {
            $token = $this->obtenerToken($amb, forzarRenovacion: true);
            $response = $this->postConToken($url, $token, $payload);
        }

        return $this->normalizarRespuesta($response->status(), $response->json(), $response->body());
    }


    /**
     * @param  array<string, mixed>  $payload
     */
    private function postConToken(string $url, string $token, array $payload): \Illuminate\Http\Client\Response
    {
        try {
            return Http::connectTimeout((int) config('hacienda.mh.connect_timeout', 5))
                ->timeout((int) config('hacienda.mh.timeout', 20))
                ->withToken($token)
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                "Timeout o error de red comunicándose con MH ({$url}): {$e->getMessage()}",
                0,
                $e
            );
        }
    }

    /**
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     estado_mh: ?string,
     *     sello_recepcion: ?string,
     *     fh_procesamiento: ?string,
     *     codigo_msg: ?string,
     *     descripcion_msg: ?string,
     *     observaciones: array<int, string>,
     *     raw: array<string, mixed>|null
     * }
     */
    private function normalizarRespuesta(int $httpStatus, mixed $json, string $rawBody): array
    {
        $data = is_array($json) ? $json : null;
        $estadoMh = $data !== null && isset($data['estado']) ? strtoupper(trim((string) $data['estado'])) : null;
        $sello = $data !== null && isset($data['selloRecibido']) && is_string($data['selloRecibido']) && trim($data['selloRecibido']) !== ''
            ? trim($data['selloRecibido'])
            : null;
        $observaciones = [];

        if ($data !== null && isset($data['observaciones']) && is_array($data['observaciones'])) {
            $observaciones = array_values(array_map(static fn ($item) => is_string($item) ? $item : (string) json_encode($item), $data['observaciones']));
        }

        return [
            'ok' => $httpStatus >= 200 && $httpStatus < 300 && $estadoMh === 'PROCESADO',
            'http_status' => $httpStatus,
            'estado_mh' => $estadoMh,
            'sello_recepcion' => $sello,
            'fh_procesamiento' => $data !== null && isset($data['fhProcesamiento']) ? (string) $data['fhProcesamiento'] : null,
            'codigo_msg' => $data !== null && isset($data['codigoMsg']) ? (string) $data['codigoMsg'] : null,
            'descripcion_msg' => $data !== null && isset($data['descripcionMsg']) ? (string) $data['descripcionMsg'] : mb_substr($rawBody, 0, 500, 'UTF-8'),
            'observaciones' => $observaciones,
            'raw' => $data,
        ];
    }

    private function resolverAmbiente(?string $ambiente): string
    {
        $amb = str_pad(trim((string) ($ambiente ?? config('hacienda.ambiente', '00'))), 2, '0', STR_PAD_LEFT);

        if (! in_array($amb, ['00', '01'], true)) {
            throw new InvalidArgumentException("Ambiente MH inválido: '{$amb}'. Use '00' (pruebas) o '01' (producción).");
        }

        return $amb;
    }

    private function baseUrl(string $ambiente): string
    {
        $url = rtrim((string) config("hacienda.mh.urls.{$ambiente}", ''), '/');

        if ($url === '') {
            throw new RuntimeException("No está configurada la URL de MH para el ambiente '{$ambiente}' en config/hacienda.php.");
        }

        return $url;
    }

    private function calcularTtlSegundos(string $token): int
    {
        $segmentos = explode('.', $token);
        if (count($segmentos) === 3) {
            $b64 = strtr($segmentos[1], '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad > 0) {
                $b64 .= str_repeat('=', 4 - $pad);
            }

            $payload = json_decode((string) base64_decode($b64, true), true);
            if (is_array($payload) && isset($payload['exp']) && is_numeric($payload['exp'])) {
                $restante = (int) $payload['exp'] - time() - 300; // 5 min de margen
                return $restante > 60 ? $restante : 0;
            }
        }

        return max(60, (int) config('hacienda.mh.token_ttl_segundos', 82800));
    }
}
