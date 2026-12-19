<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MhCatalogosSeeder extends Seeder
{
    /**
     * Orden estricto por dependencias de llaves foráneas.
     * [tabla => [uniqueBy, updateCols]]
     */
    private const TABLAS = [
        'mh_departamentos'                  => [['codigo'], ['nombre', 'updated_at']],
        'mh_municipios'                     => [['departamento_codigo', 'codigo'], ['nombre', 'updated_at']],
        // No incluimos municipio_codigo en updateCols para no sobrescribir un mapeo posterior
        'mh_distritos'                      => [['departamento_codigo', 'codigo'], ['nombre', 'updated_at']],
        'mh_actividades_economicas'         => [['codigo'], ['descripcion', 'updated_at']],
        'mh_paises'                         => [['codigo'], ['nombre', 'updated_at']],
        'mh_tipos_documento_dte'            => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tipos_contingencia'             => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tipos_generacion'               => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tipos_item'                     => [['codigo'], ['descripcion', 'updated_at']],
        'mh_unidades_medida'                => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tributos'                       => [['seccion', 'codigo'], ['descripcion', 'updated_at']],
        'mh_condiciones_operacion'          => [['codigo'], ['descripcion', 'updated_at']],
        'mh_formas_pago'                    => [['codigo'], ['descripcion', 'updated_at']],
        'mh_plazos'                         => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tipos_documento_identificacion' => [['codigo'], ['descripcion', 'updated_at']],
        'mh_motivos_invalidacion'           => [['codigo'], ['descripcion', 'updated_at']],
        'mh_tipos_persona'                  => [['codigo'], ['descripcion', 'updated_at']],
    ];

    public function run(): void
    {
        $ruta = database_path('data/dte/catalogos/mh_catalogos_v1_1.json');

        if (! file_exists($ruta)) {
            throw new RuntimeException("No se encontró el archivo de catálogos en: {$ruta}");
        }

        $payload = json_decode(file_get_contents($ruta), true, 512, JSON_THROW_ON_ERROR);
        $ahora = now();

        DB::transaction(function () use ($payload, $ahora) {
            foreach (self::TABLAS as $tabla => [$uniqueBy, $updateCols]) {
                if (! isset($payload[$tabla]) || ! is_array($payload[$tabla])) {
                    throw new RuntimeException("Falta la clave '{$tabla}' en mh_catalogos_v1_1.json");
                }

                $filas = array_map(function (array $fila) use ($ahora) {
                    $fila['created_at'] = $ahora;
                    $fila['updated_at'] = $ahora;

                    return $fila;
                }, $payload[$tabla]);

                foreach (array_chunk($filas, 250) as $lote) {
                    DB::table($tabla)->upsert($lote, $uniqueBy, $updateCols);
                }

                $this->command?->info(sprintf('  [OK] %-35s %d filas', $tabla, count($filas)));
            }
        });
    }
}
