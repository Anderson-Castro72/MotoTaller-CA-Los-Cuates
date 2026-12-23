<?php

declare(strict_types=1);

namespace App\Services\Dte;

use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;

class DteSchemaValidator
{
    private Validator $validator;
    private ErrorFormatter $formatter;
    private string $schemasPath;

    /** @var array<string, object> */
    private array $schemaCache = [];

    public function __construct(?string $schemasPath = null)
    {
        $this->validator = new Validator();
        $this->validator->setMaxErrors(50);
        $this->formatter = new ErrorFormatter();

        $defaultPath = database_path('data/dte/schemas');
        $configuredPath = config('hacienda.schemas_path', $defaultPath);
        $resolvedPath = $schemasPath !== null && trim($schemasPath) !== ''
            ? $schemasPath
            : (is_string($configuredPath) && trim($configuredPath) !== '' ? $configuredPath : $defaultPath);

        $this->schemasPath = rtrim(trim($resolvedPath), "\\/");
    }

    /**
     * Valida un DTE o evento contra su JSON Schema oficial local.
     *
     * @param  string  $tipo  '01', '03', '05', '14', 'invalidacion' o 'contingencia'
     * @param  array<string, mixed>|object|string  $payload
     * @return array{valid: bool, schema: string, errors: array<string, array<int, string>>}
     */
    public function validate(string $tipo, array|object|string $payload): array
    {
        $schemaFile = $this->resolveSchemaFile($tipo);
        $schema = $this->loadSchema($schemaFile);
        $data = $this->normalizePayload($payload);

        $result = $this->validator->validate($data, $schema);

        if ($result->isValid()) {
            return [
                'valid' => true,
                'schema' => $schemaFile,
                'errors' => [],
            ];
        }

        $error = $result->error();
        $formatted = $error !== null ? $this->formatter->format($error) : [];

        return [
            'valid' => false,
            'schema' => $schemaFile,
            'errors' => $formatted,
        ];
    }

    /**
     * Lanza excepción con detalle legible si el JSON no cumple el esquema.
     * Útil justo antes de persistir json_enviado o invocar el firmador (puerto 8113).
     *
     * @param  array<string, mixed>|object|string  $payload
     */
    public function validateOrFail(string $tipo, array|object|string $payload): void
    {
        $result = $this->validate($tipo, $payload);

        if ($result['valid']) {
            return;
        }

        $lineas = [];
        foreach ($result['errors'] as $campo => $mensajes) {
            $path = $campo !== '' ? $campo : '/';
            $lineas[] = "{$path}: " . implode('; ', $mensajes);
        }

        throw new RuntimeException(
            "El documento [{$tipo}] no cumple el esquema {$result['schema']}:\n- "
            . implode("\n- ", $lineas)
        );
    }

    /**
     * @return array<int, string>
     */
    public function availableTypes(): array
    {
        return array_map('strval', array_keys($this->schemaMap()));
    }

    /**
     * Obtiene el mapa tipo => archivo desde config/hacienda.php (clave 'schemas').
     *
     * @return array<string, string>
     */
    private function schemaMap(): array
    {
        $schemas = config('hacienda.schemas', []);
        if (! is_array($schemas)) {
            return [];
        }

        $map = [];
        foreach ($schemas as $tipo => $definicion) {
            $key = strtolower(trim((string) $tipo));
            if ($key === '' || ! is_array($definicion)) {
                continue;
            }

            $archivo = trim((string) ($definicion['archivo'] ?? ''));
            if ($archivo !== '') {
                $map[$key] = $archivo;
            }
        }

        return $map;
    }

    private function resolveSchemaFile(string $tipo): string
    {
        $key = strtolower(trim($tipo));
        $map = $this->schemaMap();

        if ($map === []) {
            throw new RuntimeException(
                "No hay esquemas configurados en config/hacienda.php (clave 'schemas')."
            );
        }

        if (! isset($map[$key])) {
            throw new InvalidArgumentException(
                "Tipo de esquema DTE no soportado o sin 'archivo' en config/hacienda.php: '{$tipo}'. Permitidos: "
                . implode(', ', array_map('strval', array_keys($map)))
            );
        }

        return $map[$key];
    }

    private function loadSchema(string $filename): object
    {
        if (isset($this->schemaCache[$filename])) {
            return $this->schemaCache[$filename];
        }

        $fullPath = $this->schemasPath . DIRECTORY_SEPARATOR . $filename;

        if (! is_file($fullPath)) {
            throw new RuntimeException("No se encontró el archivo de esquema JSON: {$fullPath}");
        }

        $raw = file_get_contents($fullPath);
        if ($raw === false) {
            throw new RuntimeException("No se pudo leer el archivo de esquema JSON: {$fullPath}");
        }

        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (! is_object($decoded)) {
            throw new RuntimeException("El esquema JSON '{$filename}' no es un objeto JSON válido.");
        }

        return $this->schemaCache[$filename] = $decoded;
    }

    /**
     * @param  array<string, mixed>|object|string  $payload
     */
    private function normalizePayload(array|object|string $payload): mixed
    {
        $json = is_string($payload)
            ? $payload
            : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }
}
