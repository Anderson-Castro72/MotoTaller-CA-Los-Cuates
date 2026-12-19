<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sujetos_excluidos', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 250);                           // v2/fe-fse-v2: maxLength 250
            $table->string('tipo_documento', 2);                     // CAT-022
            $table->string('num_documento', 25);                     // schema maxLength 20
            $table->string('cod_actividad', 6)->nullable();          // CAT-019 (5-6 chars)
            $table->string('desc_actividad', 150)->nullable();       // v2/fe-fse-v2: 5-150 chars
            $table->string('departamento_codigo', 2);                // CAT-012
            $table->string('municipio_codigo', 2);                   // CAT-013
            $table->string('distrito_codigo', 2);                    // CAT-008
            $table->string('complemento_direccion', 200);            // 1-200 chars
            $table->string('telefono', 30)->nullable();              // 8-30 chars
            $table->string('correo', 100)->nullable();               // 6-100 chars
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->foreign('tipo_documento', 'suj_excl_tipo_doc_foreign')
                ->references('codigo')
                ->on('mh_tipos_documento_identificacion')
                ->restrictOnDelete();

            $table->foreign('cod_actividad', 'suj_excl_act_foreign')
                ->references('codigo')
                ->on('mh_actividades_economicas')
                ->restrictOnDelete();

            $table->foreign(['departamento_codigo', 'municipio_codigo'], 'suj_excl_mh_mun_foreign')
                ->references(['departamento_codigo', 'codigo'])
                ->on('mh_municipios')
                ->restrictOnDelete();

            $table->foreign(['departamento_codigo', 'distrito_codigo'], 'suj_excl_mh_dist_foreign')
                ->references(['departamento_codigo', 'codigo'])
                ->on('mh_distritos')
                ->restrictOnDelete();

            $table->unique(['tipo_documento', 'num_documento'], 'suj_excl_doc_unique');
        });

        Schema::create('compras_sujeto_excluido', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sujeto_excluido_id')
                ->constrained('sujetos_excluidos')
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->date('fecha_compra');
            $table->time('hora_compra');
            $table->unsignedTinyInteger('condicion_operacion')->default(1); // CAT-016
            $table->string('forma_pago_codigo', 2)->nullable();             // CAT-017
            $table->string('referencia_pago', 50)->nullable();              // pagos[].referencia (max 50)
            $table->string('plazo_codigo', 2)->nullable();                  // CAT-018
            $table->unsignedSmallInteger('periodo')->nullable();
            $table->decimal('total_compra', 12, 2);
            $table->decimal('descuento', 12, 2)->default(0);                // resumen.descu
            $table->decimal('subtotal', 12, 2);
            $table->decimal('rete_renta', 12, 2)->default(0);
            $table->decimal('total_pagar', 12, 2);
            $table->string('observaciones', 3000)->nullable();              // resumen.observaciones (max 3000)
            $table->string('estado', 20)->default('REGISTRADA');
            $table->timestamps();

            $table->foreign('condicion_operacion', 'comp_fse_cond_foreign')
                ->references('codigo')
                ->on('mh_condiciones_operacion')
                ->restrictOnDelete();

            $table->foreign('forma_pago_codigo', 'comp_fse_fpago_foreign')
                ->references('codigo')
                ->on('mh_formas_pago')
                ->restrictOnDelete();

            $table->foreign('plazo_codigo', 'comp_fse_plazo_foreign')
                ->references('codigo')
                ->on('mh_plazos')
                ->restrictOnDelete();

            $table->index('fecha_compra');
        });

        Schema::create('detalle_compras_sujeto_excluido', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_fse_id')
                ->constrained('compras_sujeto_excluido')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('num_item');                       // 1..2000
            $table->unsignedTinyInteger('tipo_item');                       // CAT-011
            $table->string('codigo', 25)->nullable();                       // v2/fe-fse-v2: required nullable (1-25)
            $table->decimal('cantidad', 18, 8);                             // multipleOf 1e-08
            $table->unsignedSmallInteger('unidad_medida_codigo');           // CAT-014 (entero >= 1)
            $table->string('descripcion', 1500);                            // maxLength 1500
            $table->decimal('precio_unitario', 18, 8);                      // multipleOf 1e-08
            $table->decimal('monto_descuento', 18, 8)->default(0);          // multipleOf 1e-08
            $table->decimal('compra', 18, 8);                               // multipleOf 1e-08
            $table->timestamps();

            $table->foreign('tipo_item', 'det_fse_tipo_item_foreign')
                ->references('codigo')
                ->on('mh_tipos_item')
                ->restrictOnDelete();

            $table->foreign('unidad_medida_codigo', 'det_fse_um_foreign')
                ->references('codigo')
                ->on('mh_unidades_medida')
                ->restrictOnDelete();

            $table->unique(['compra_fse_id', 'num_item'], 'det_fse_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detalle_compras_sujeto_excluido');
        Schema::dropIfExists('compras_sujeto_excluido');
        Schema::dropIfExists('sujetos_excluidos');
    }
};
