<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            $table->string('nombre_comercial', 150)->nullable();
            $table->unsignedTinyInteger('tipo_persona')->nullable(); // CAT-029
            $table->string('tipo_documento', 2)->nullable();         // CAT-022
            $table->string('num_documento_otro', 25)->nullable();    // Pasaporte, Carnet u Otro
            $table->string('cod_actividad', 6)->nullable();          // CAT-019
            $table->string('pais_codigo', 2)->nullable();            // CAT-020
            $table->string('departamento_codigo', 2)->nullable();    // CAT-012
            $table->string('municipio_codigo', 2)->nullable();       // CAT-013
            $table->string('distrito_codigo', 2)->nullable();        // CAT-008

            $table->foreign('tipo_persona', 'clientes_mh_tipo_persona_foreign')
                ->references('codigo')
                ->on('mh_tipos_persona')
                ->restrictOnDelete();

            $table->foreign('tipo_documento', 'clientes_mh_tipo_doc_foreign')
                ->references('codigo')
                ->on('mh_tipos_documento_identificacion')
                ->restrictOnDelete();

            $table->foreign('cod_actividad', 'clientes_mh_act_foreign')
                ->references('codigo')
                ->on('mh_actividades_economicas')
                ->restrictOnDelete();

            $table->foreign('pais_codigo', 'clientes_mh_pais_foreign')
                ->references('codigo')
                ->on('mh_paises')
                ->restrictOnDelete();

            $table->foreign(['departamento_codigo', 'municipio_codigo'], 'clientes_mh_mun_foreign')
                ->references(['departamento_codigo', 'codigo'])
                ->on('mh_municipios')
                ->restrictOnDelete();

            $table->foreign(['departamento_codigo', 'distrito_codigo'], 'clientes_mh_dist_foreign')
                ->references(['departamento_codigo', 'codigo'])
                ->on('mh_distritos')
                ->restrictOnDelete();

            $table->index('dui');
            $table->index('nit');
            $table->index('nrc');
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            $table->dropForeign('clientes_mh_tipo_persona_foreign');
            $table->dropForeign('clientes_mh_tipo_doc_foreign');
            $table->dropForeign('clientes_mh_act_foreign');
            $table->dropForeign('clientes_mh_pais_foreign');
            $table->dropForeign('clientes_mh_mun_foreign');
            $table->dropForeign('clientes_mh_dist_foreign');

            $table->dropIndex(['dui']);
            $table->dropIndex(['nit']);
            $table->dropIndex(['nrc']);

            $table->dropColumn([
                'nombre_comercial',
                'tipo_persona',
                'tipo_documento',
                'num_documento_otro',
                'cod_actividad',
                'pais_codigo',
                'departamento_codigo',
                'municipio_codigo',
                'distrito_codigo',
            ]);
        });
    }
};
