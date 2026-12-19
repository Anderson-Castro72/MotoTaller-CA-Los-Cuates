<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dte_secuencias', function (Blueprint $table) {
            $table->id();
            $table->string('tipo_dte', 2);          // CAT-002 (01, 03, 05, 14)
            $table->string('ambiente', 2);          // CAT-001 (00 pruebas, 01 producción)
            $table->unsignedSmallInteger('anio_fiscal');
            $table->unsignedBigInteger('ultimo_correlativo')->default(0);
            $table->timestamps();

            $table->foreign('tipo_dte', 'dte_sec_tipo_foreign')
                ->references('codigo')
                ->on('mh_tipos_documento_dte')
                ->restrictOnDelete();

            $table->unique(['tipo_dte', 'ambiente', 'anio_fiscal'], 'dte_sec_unico');
        });

        // Eventos fiscales: CONTINGENCIA (v4) e INVALIDACION (v3)
        Schema::create('dte_eventos', function (Blueprint $table) {
            $table->id();
            $table->string('tipo_evento', 20);                              // CONTINGENCIA | INVALIDACION
            $table->unsignedTinyInteger('version_esquema');                 // 4 contingencia, 3 invalidación
            $table->string('ambiente', 2);                                  // 00 | 01
            $table->uuid('codigo_generacion')->unique();
            $table->string('fusion', 14)->nullable();                       // invalidacion-v3 (9 o 14 dígitos)

            $table->date('fecha_evento');                                   // fecEmi | fTransmision
            $table->time('hora_evento');                                    // horEmi | hTransmision
            $table->string('estado', 20)->default('PENDIENTE');             // PENDIENTE | PROCESADO | RECHAZADO
            $table->string('sello_recepcion', 40)->nullable();
            $table->timestamp('fecha_procesamiento')->nullable();
            $table->unsignedSmallInteger('intentos_envio')->default(0);

            // Campos específicos de Contingencia v4
            $table->unsignedTinyInteger('tipo_contingencia')->nullable();   // CAT-005
            $table->string('motivo_contingencia', 500)->nullable();
            $table->date('fecha_inicio')->nullable();
            $table->time('hora_inicio')->nullable();
            $table->date('fecha_fin')->nullable();
            $table->time('hora_fin')->nullable();

            // Campos específicos de Invalidación v3
            $table->unsignedTinyInteger('tipo_invalidacion')->nullable();   // CAT-024
            $table->string('motivo_invalidacion', 200)->nullable();         // maxLength 200

            // Resguardo legal de 10 años
            $table->jsonb('json_enviado')->nullable();
            $table->text('jws_firmado')->nullable();
            $table->jsonb('json_respuesta_mh')->nullable();
            $table->jsonb('observaciones_mh')->nullable();

            $table->timestamps();

            $table->foreign('tipo_contingencia', 'dte_evt_cont_foreign')
                ->references('codigo')
                ->on('mh_tipos_contingencia')
                ->restrictOnDelete();

            $table->foreign('tipo_invalidacion', 'dte_evt_inv_foreign')
                ->references('codigo')
                ->on('mh_motivos_invalidacion')
                ->restrictOnDelete();

            $table->index(['tipo_evento', 'estado', 'ambiente'], 'dte_evt_tipo_est_amb_idx');
            $table->index('fecha_evento');
        });

        Schema::create('dte_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('venta_id')
                ->nullable()
                ->constrained('ventas')
                ->restrictOnDelete();
            $table->foreignId('compra_fse_id')
                ->nullable()
                ->constrained('compras_sujeto_excluido')
                ->restrictOnDelete();
            $table->foreignId('dte_origen_id')
                ->nullable()
                ->constrained('dte_documentos')
                ->restrictOnDelete();
            $table->foreignId('dte_reemplazo_id')                           // documento.codigoGeneracionR (Inv v3)
                ->nullable()
                ->constrained('dte_documentos')
                ->restrictOnDelete();
            $table->foreignId('evento_contingencia_id')
                ->nullable()
                ->constrained('dte_eventos')
                ->restrictOnDelete();
            $table->foreignId('evento_invalidacion_id')
                ->nullable()
                ->constrained('dte_eventos')
                ->restrictOnDelete();

            $table->string('tipo_dte', 2);                                  // CAT-002 (01, 03, 05, 14)
            $table->unsignedTinyInteger('version_esquema');                 // 2 (01/14) | 4 (03/05)
            $table->string('ambiente', 2);                                  // CAT-001 (00 | 01)
            $table->unsignedTinyInteger('modelo_facturacion')->default(1);  // CAT-003
            $table->unsignedTinyInteger('tipo_transmision')->default(1);    // CAT-004
            $table->unsignedTinyInteger('tipo_contingencia')->nullable();   // CAT-005
            $table->string('motivo_contingencia', 500)->nullable();         // identificacion.motivoContin

            $table->uuid('codigo_generacion')->unique();
            $table->string('numero_control', 31)->unique();
            $table->unsignedSmallInteger('anio_fiscal');
            $table->unsignedBigInteger('correlativo_anual');

            $table->string('estado', 20)->default('PENDIENTE');
            $table->string('sello_recepcion', 40)->nullable();
            $table->date('fecha_emision');
            $table->time('hora_emision');
            $table->timestamp('fecha_procesamiento')->nullable();
            $table->unsignedSmallInteger('intentos_envio')->default(0);

            // Resguardo legal de 10 años
            $table->jsonb('json_enviado')->nullable();
            $table->text('jws_firmado')->nullable();
            $table->jsonb('json_respuesta_mh')->nullable();
            $table->jsonb('observaciones_mh')->nullable();

            $table->timestamps();

            $table->foreign('tipo_dte', 'dte_doc_tipo_foreign')
                ->references('codigo')
                ->on('mh_tipos_documento_dte')
                ->restrictOnDelete();

            $table->foreign('tipo_contingencia', 'dte_doc_cont_foreign')
                ->references('codigo')
                ->on('mh_tipos_contingencia')
                ->restrictOnDelete();

            $table->unique(
                ['tipo_dte', 'ambiente', 'anio_fiscal', 'correlativo_anual'],
                'dte_correlativo_unico'
            );
            $table->index(['estado', 'ambiente']);
            $table->index('fecha_emision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dte_documentos');
        Schema::dropIfExists('dte_eventos');
        Schema::dropIfExists('dte_secuencias');
    }
};
