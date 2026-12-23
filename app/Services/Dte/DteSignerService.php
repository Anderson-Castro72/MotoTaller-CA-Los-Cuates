<?php

declare(strict_types=1);

namespace App\Services\Dte;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class DteSignerService
{
    /**
     * Firma un DTE o evento JSON contra el servicio local svfe-api-firmador
     * y devuelve el JWS compacto.
     *
     * @param  array<string, mixed>  $dteJson
     */
    public function firmar(array $dteJson, ?string $nit = null, ?string $passwordPri = null): string
    {
        $baseUrl = trim((string) config('hacienda.firmador.url', 'http://127.0.0.1:8113/firmardocumento/'));
        if ($baseUrl === '') {
            throw new InvalidArgumentException('Falta configurar MH_FIRMADOR_URL en .env para firmar el DTE.');
        }

        $url = rtrim($baseUrl, '/') . '/';
        $nitLimpio = preg_replace('/\D+/', '', (string) ($nit ?? config('hacienda.emisor.nit', ''))) ?? '';

        $clavePrivada = (string) ($passwordPri ?? config('hacienda.credenciales.password_pri', ''));


        if ($nitLimpio === '') {
            throw new InvalidArgumentException('No hay NIT del emisor configurado para firmar el DTE.');
        }

        if ($clavePrivada === '') {
            throw new InvalidArgumentException('Falta configurar MH_PASSWORD_PRI en .env para firmar el DTE.');
        }

        $payloadJson = json_encode([
            'nit' => $nitLimpio,
            'activo' => (bool) config('hacienda.firmador.activo', true),
            'passwordPri' => $clavePrivada,
            'dteJson' => $dteJson,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $response = Http::connectTimeout((int) config('hacienda.firmador.connect_timeout', 5))
                ->timeout((int) config('hacienda.firmador.timeout', 15))
                ->acceptJson()
                ->withBody($payloadJson, 'application/json')
                ->post($url);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                "No se pudo conectar al firmador local en {$url}. Verifica que svfe-api-firmador esté ejecutándose. Detalle: {$e->getMessage()}",
                0,
                $e
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                "El firmador devolvió una respuesta no JSON (HTTP {$response->status()}): "
                . mb_substr($response->body(), 0, 500, 'UTF-8')
            );
        }

        $status = strtoupper(trim((string) ($data['status'] ?? '')));
        $body = $data['body'] ?? null;

        if (! $response->successful() || $status !== 'OK' || ! is_string($body)) {
            $detalle = is_string($body)
                ? $body
                : json_encode($body ?? $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            throw new RuntimeException(
                "El firmador rechazó la solicitud (HTTP {$response->status()}, status={$status}): {$detalle}"
            );
        }

        $jws = trim($body);
        if (substr_count($jws, '.') !== 2) {
            throw new RuntimeException('El firmador respondió OK, pero el body no tiene formato JWS compacto válido (3 segmentos).');
        }

        return $jws;
    }

    /**
     * Comprueba mediante socket TCP si el host y puerto del firmador están escuchando.
     */
    public function estaDisponible(float $timeoutSegundos = 1.5): bool
    {
        $url = (string) config('hacienda.firmador.url', 'http://127.0.0.1:8113/firmardocumento/');
        $parts = parse_url($url);

        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, $timeoutSegundos);

        if (! is_resource($socket)) {
            return false;
        }

        fclose($socket);
        return true;
    }
}
