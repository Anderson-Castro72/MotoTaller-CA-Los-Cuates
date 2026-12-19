<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CAT-012 Departamento (15 filas: '00' Otro + '01'..'14')
        Schema::create('mh_departamentos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-013 Municipio (45 filas: '00' Otro + 44 municipios)
        Schema::create('mh_municipios', function (Blueprint $table) {
            $table->id();
            $table->string('departamento_codigo', 2);
            $table->string('codigo', 2);
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->foreign('departamento_codigo', 'mh_mun_depto_foreign')
                ->references('codigo')
                ->on('mh_departamentos')
                ->restrictOnDelete();

            $table->unique(['departamento_codigo', 'codigo'], 'mh_mun_depto_cod_unique');
        });

        // CAT-008 Distrito (263 filas: '00' Otro + 262 distritos)
        Schema::create('mh_distritos', function (Blueprint $table) {
            $table->id();
            $table->string('departamento_codigo', 2);
            $table->string('municipio_codigo', 2)->nullable();
            $table->string('codigo', 2);
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->foreign('departamento_codigo', 'mh_dist_depto_foreign')
                ->references('codigo')
                ->on('mh_departamentos')
                ->restrictOnDelete();

            $table->foreign(['departamento_codigo', 'municipio_codigo'], 'mh_dist_mun_foreign')
                ->references(['departamento_codigo', 'codigo'])
                ->on('mh_municipios')
                ->restrictOnDelete();

            $table->unique(['departamento_codigo', 'codigo'], 'mh_dist_depto_cod_unique');
            $table->index(['departamento_codigo', 'municipio_codigo'], 'mh_dist_depto_mun_idx');
        });

        // CAT-019 Actividad Económica (774 filas de 5 dígitos; máx 144 chars)
        Schema::create('mh_actividades_economicas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 6)->unique();
            $table->string('descripcion', 255);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-020 País (249 filas ISO-2; útil si un cliente extranjero usa domicilio 00/00/00)
        Schema::create('mh_paises', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-002 Tipo de Documento / Evento (13 filas, incluye eventos 17 y 18)
        Schema::create('mh_tipos_documento_dte', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('descripcion', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-005 Tipo de Contingencia (5 filas; máx 103 chars)
        Schema::create('mh_tipos_contingencia', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 150);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-007 Tipo de Generación del Documento (2 filas: 1 Físico, 2 Electrónico)
        Schema::create('mh_tipos_generacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 50);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-011 Tipo de ítem (4 filas; máx 81 chars)
        Schema::create('mh_tipos_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 120);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-014 Unidad de Medida (40 filas; enteros 1..99, ej. 59 = Unidad)
        Schema::create('mh_unidades_medida', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('codigo')->unique();
            $table->string('descripcion', 60);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-015 Tributos (49 filas en 3 secciones; D4 y D5 se repiten en sec 1 y 2)
        Schema::create('mh_tributos', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('seccion'); // 1=Resumen, 2=Cuerpo, 3=Ad-valorem informativo
            $table->string('codigo', 2);
            $table->string('descripcion', 150);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['seccion', 'codigo'], 'mh_trib_sec_cod_unique');
        });

        // CAT-016 Condición de la Operación (3 filas: 1 Contado, 2 Crédito, 3 Otro)
        Schema::create('mh_condiciones_operacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 50);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-017 Forma de Pago (12 filas: '01'..'99')
        Schema::create('mh_formas_pago', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('descripcion', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-018 Plazo (3 filas: '01' Días, '02' Meses, '03' Años)
        Schema::create('mh_plazos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('descripcion', 30);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-022 Tipo de documento de identificación (5 filas: 36, 13, 37, 03, 02)
        Schema::create('mh_tipos_documento_identificacion', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 2)->unique();
            $table->string('descripcion', 60);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-024 Motivo del evento de invalidación (3 filas; máx 73 chars)
        Schema::create('mh_motivos_invalidacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 120);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // CAT-029 Tipo de persona (2 filas: 1 Natural, 2 Jurídica)
        Schema::create('mh_tipos_persona', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('codigo')->unique();
            $table->string('descripcion', 40);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mh_tipos_persona');
        Schema::dropIfExists('mh_motivos_invalidacion');
        Schema::dropIfExists('mh_tipos_documento_identificacion');
        Schema::dropIfExists('mh_plazos');
        Schema::dropIfExists('mh_formas_pago');
        Schema::dropIfExists('mh_condiciones_operacion');
        Schema::dropIfExists('mh_tributos');
        Schema::dropIfExists('mh_unidades_medida');
        Schema::dropIfExists('mh_tipos_item');
        Schema::dropIfExists('mh_tipos_generacion');
        Schema::dropIfExists('mh_tipos_contingencia');
        Schema::dropIfExists('mh_tipos_documento_dte');
        Schema::dropIfExists('mh_paises');
        Schema::dropIfExists('mh_actividades_economicas');
        Schema::dropIfExists('mh_distritos');
        Schema::dropIfExists('mh_municipios');
        Schema::dropIfExists('mh_departamentos');
    }
};
