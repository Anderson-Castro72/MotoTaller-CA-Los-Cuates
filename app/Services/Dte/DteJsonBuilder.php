<?php

declare(strict_types=1);

namespace App\Services\Dte;

use App\Models\Dte\DteDocumento;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class DteJsonBuilder
{
    private const TRIBUTO_IVA = '20';

    public function __construct(
        private readonly MontoALetrasService $montoALetras
    ) {}

    /**
     * Construye el payload JSON (como array PHP) según $dte->tipo_dte.
     *
     * @param  array<string, mixed>  $opciones
     *   Opciones soportadas:
     *   - observaciones: ?string
     *   - ivaRete: float (0.0 por defecto)
     *   - ivaPerci: float (0.0 por defecto, solo 03 y 05)
     *   - condicionOperacion: int (1 = contado por defecto)
     *   - plazo: ?string (CAT-018, solo crédito)
     *   - periodo: ?int (solo crédito)
     *   - referenciaPago: ?string
     *   - fusion: ?string (solo 05 NC v4)
     *   - codigoRetencionMH: ?string (solo 05 NC v4)
     *   - items: array (solo 05 NC v4 si es devolución/ajuste parcial)
     *   - apendice: ?array
     * @return array<string, mixed>
     */
    public function build(DteDocumento $dte, array $opciones = []): array
    {
        $tipoDte = str_pad(trim((string) $dte->tipo_dte), 2, '0', STR_PAD_LEFT);

        return match ($tipoDte) {
            '01' => $this->buildFactura($dte, $opciones),
            '03' => $this->buildCcf($dte, $opciones),
            '05' => $this->buildNotaCredito($dte, $opciones),
            '14' => $this->buildFse($dte, $opciones),
            default => throw new InvalidArgumentException("Tipo DTE no soportado por DteJsonBuilder: '{$tipoDte}'."),
        };
    }

    /**
     * DTE-01: Factura Electrónica (fe-f-v2.json, versión 2).
     * Los precios unitarios y ventaGravada llevan IVA incluido.
     *
     * @param  array<string, mixed>  $opciones
     * @return array<string, mixed>
     */
    public function buildFactura(DteDocumento $dte, array $opciones = []): array
    {
        [$venta, $cliente, $detalles] = $this->cargarDatosVenta($dte);

        $ivaTasa = (float) config('hacienda.iva_tasa', 0.13);
        $uniMedidaDefault = (int) config('hacienda.uni_medida_default', 59);

        $cuerpoDocumento = [];
        $totalGravada = 0.0;
        $sumaIvaItems = 0.0;

        foreach ($detalles as $index => $detalle) {
            $cantidad = (float) $detalle->cantidad;
            $precioConIva = $this->roundPrecio((float) $detalle->precio_unitario_sin_iva + (float) $detalle->monto_iva_unitario);
            $montoDescu = 0.0;
            $ventaGravada = $this->roundMonto(($precioConIva * $cantidad) - $montoDescu);
            $ivaItem = $this->roundMonto(($ventaGravada / (1 + $ivaTasa)) * $ivaTasa);

            $totalGravada = $this->roundMonto($totalGravada + $ventaGravada);
            $sumaIvaItems = $this->roundMonto($sumaIvaItems + $ivaItem);

            $cuerpoDocumento[] = [
                'numItem' => $index + 1,
                'tipoItem' => $detalle->es_servicio ? 2 : 1,
                'numeroDocumento' => null,
                'codigo' => $this->limpiarTexto($detalle->producto_codigo, 25),
                'codTributo' => null,
                'descripcion' => $this->limpiarTexto($detalle->producto_nombre, 1000) ?? 'PRODUCTO',
                'cantidad' => $cantidad,
                'uniMedida' => $uniMedidaDefault,
                'precioUni' => $precioConIva,
                'montoDescu' => $montoDescu,
                'ventaNoSuj' => 0.0,
                'ventaExenta' => 0.0,
                'ventaGravada' => $ventaGravada,
                'tributos' => null,
                'psv' => 0.0,
                'noGravado' => 0.0,
                'ivaItem' => $ivaItem,
            ];
        }

        // En FCF el descuento global de ventas.descuento se asume con IVA incluido.
        $descuGravada = $this->roundMonto((float) ($venta->descuento ?? 0));
        if ($descuGravada > $totalGravada) {
            throw new RuntimeException("El descuento ({$descuGravada}) no puede superar el total gravado ({$totalGravada}).");
        }

        $subTotal = $this->roundMonto($totalGravada - $descuGravada);
        $porcentajeDescuento = $totalGravada > 0
            ? $this->roundMonto(($descuGravada / $totalGravada) * 100)
            : 0.0;
        $totalIva = $descuGravada > 0
            ? $this->roundMonto(($subTotal / (1 + $ivaTasa)) * $ivaTasa)
            : $sumaIvaItems;

        $ivaRete = $this->roundMonto((float) ($opciones['ivaRete'] ?? 0));
        $montoTotalOperacion = $subTotal;
        $totalPagar = $this->roundMonto($montoTotalOperacion - $ivaRete);

        $condicionOperacion = (int) ($opciones['condicionOperacion'] ?? 1);
        $pagos = $this->construirPagos(
            formaPago: $this->resolverFormaPago($venta->metodo_pago),
            montoPago: $totalPagar,
            condicionOperacion: $condicionOperacion,
            referencia: $this->limpiarTexto($opciones['referenciaPago'] ?? null, 50),
            plazo: $this->limpiarTexto($opciones['plazo'] ?? null, 2),
            periodo: isset($opciones['periodo']) ? (int) $opciones['periodo'] : null,
        );

        return [
            'identificacion' => $this->construirIdentificacion($dte, '01'),
            'documentoRelacionado' => null,
            'emisor' => $this->construirEmisor('01'),
            'receptor' => $this->construirReceptorFactura($cliente),
            'otrosDocumentos' => null,
            'ventaTercero' => null,
            'cuerpoDocumento' => $cuerpoDocumento,
            'resumen' => [
                'totalNoSuj' => 0.0,
                'totalExenta' => 0.0,
                'totalGravada' => $totalGravada,
                'subTotalVentas' => $totalGravada,
                'descuNoSuj' => 0.0,
                'descuExenta' => 0.0,
                'descuGravada' => $descuGravada,
                'porcentajeDescuento' => $porcentajeDescuento,
                'totalDescu' => $descuGravada,
                'tributos' => null,
                'subTotal' => $subTotal,
                'ivaRete' => $ivaRete,
                'montoTotalOperacion' => $montoTotalOperacion,
                'totalNoGravado' => 0.0,
                'totalPagar' => $totalPagar,
                'totalLetras' => $this->montoALetras->convertir($totalPagar),
                'totalIva' => $totalIva,
                'saldoFavor' => 0.0,
                'condicionOperacion' => $condicionOperacion,
                'pagos' => $pagos,
                'numPagoElectronico' => null,
                'observaciones' => $this->limpiarTexto($opciones['observaciones'] ?? null, 3000),
            ],
            'apendice' => $opciones['apendice'] ?? null,
        ];
    }

    /**
     * DTE-03: Comprobante de Crédito Fiscal (fe-ccf-v4.json, versión 4).
     * Los precios unitarios y ventaGravada son SIN IVA; el IVA se reporta en tributos ['20'].
     *
     * @param  array<string, mixed>  $opciones
     * @return array<string, mixed>
     */
    public function buildCcf(DteDocumento $dte, array $opciones = []): array
    {
        [$venta, $cliente, $detalles] = $this->cargarDatosVenta($dte);

        $ivaTasa = (float) config('hacienda.iva_tasa', 0.13);
        $uniMedidaDefault = (int) config('hacienda.uni_medida_default', 59);

        $cuerpoDocumento = [];
        $totalGravada = 0.0;

        foreach ($detalles as $index => $detalle) {
            $cantidad = (float) $detalle->cantidad;
            $precioSinIva = $this->roundPrecio((float) $detalle->precio_unitario_sin_iva);
            $montoDescu = 0.0;
            $ventaGravada = $this->roundMonto(($precioSinIva * $cantidad) - $montoDescu);

            $totalGravada = $this->roundMonto($totalGravada + $ventaGravada);

            $cuerpoDocumento[] = [
                'numItem' => $index + 1,
                'tipoItem' => $detalle->es_servicio ? 2 : 1,
                'numeroDocumento' => null,
                'codigo' => $this->limpiarTexto($detalle->producto_codigo, 25),
                'codTributo' => null,
                'descripcion' => $this->limpiarTexto($detalle->producto_nombre, 1000) ?? 'PRODUCTO',
                'cantidad' => $cantidad,
                'uniMedida' => $uniMedidaDefault,
                'precioUni' => $precioSinIva,
                'montoDescu' => $montoDescu,
                'ventaNoSuj' => 0.0,
                'ventaExenta' => 0.0,
                'ventaGravada' => $ventaGravada,
                'tributos' => [self::TRIBUTO_IVA],
                'psv' => 0.0,
                'noGravado' => 0.0,
            ];
        }

        // IMPORTANTE: verifica en VentaController si ventas.descuento se guarda sin IVA para CCF.
        $descuGravada = $this->roundMonto((float) ($venta->descuento ?? 0));
        if ($descuGravada > $totalGravada) {
            throw new RuntimeException("El descuento ({$descuGravada}) no puede superar el total gravado ({$totalGravada}).");
        }

        $subTotal = $this->roundMonto($totalGravada - $descuGravada);
        $porcentajeDescuento = $totalGravada > 0
            ? $this->roundMonto(($descuGravada / $totalGravada) * 100)
            : 0.0;
        $totalIva = $this->roundMonto($subTotal * $ivaTasa);

        $ivaPerci = $this->roundMonto((float) ($opciones['ivaPerci'] ?? 0));
        $ivaRete = $this->roundMonto((float) ($opciones['ivaRete'] ?? 0));
        $montoTotalOperacion = $this->roundMonto($subTotal + $totalIva);
        $totalPagar = $this->roundMonto($montoTotalOperacion + $ivaPerci - $ivaRete);

        $tributosResumen = $totalGravada > 0 ? [[
            'codigo' => self::TRIBUTO_IVA,
            'descripcion' => $this->resolverDescTributo(self::TRIBUTO_IVA),
            'valor' => $totalIva,
        ]] : null;

        $condicionOperacion = (int) ($opciones['condicionOperacion'] ?? 1);
        $pagos = $this->construirPagos(
            formaPago: $this->resolverFormaPago($venta->metodo_pago),
            montoPago: $totalPagar,
            condicionOperacion: $condicionOperacion,
            referencia: $this->limpiarTexto($opciones['referenciaPago'] ?? null, 50),
            plazo: $this->limpiarTexto($opciones['plazo'] ?? null, 2),
            periodo: isset($opciones['periodo']) ? (int) $opciones['periodo'] : null,
        );

        return [
            'identificacion' => $this->construirIdentificacion($dte, '03'),
            'documentoRelacionado' => null,
            'emisor' => $this->construirEmisor('03'),
            'receptor' => $this->construirReceptorCcf($cliente),
            'otrosDocumentos' => null,
            'ventaTercero' => null,
            'cuerpoDocumento' => $cuerpoDocumento,
            'resumen' => [
                'totalNoSuj' => 0.0,
                'totalExenta' => 0.0,
                'totalGravada' => $totalGravada,
                'subTotalVentas' => $totalGravada,
                'descuNoSuj' => 0.0,
                'descuExenta' => 0.0,
                'descuGravada' => $descuGravada,
                'porcentajeDescuento' => $porcentajeDescuento,
                'totalDescu' => $descuGravada,
                'tributos' => $tributosResumen,
                'subTotal' => $subTotal,
                'ivaPerci' => $ivaPerci,
                'ivaRete' => $ivaRete,
                'montoTotalOperacion' => $montoTotalOperacion,
                'totalNoGravado' => 0.0,
                'totalPagar' => $totalPagar,
                'totalLetras' => $this->montoALetras->convertir($totalPagar),
                'saldoFavor' => 0.0,
                'condicionOperacion' => $condicionOperacion,
                'pagos' => $pagos,
                'numPagoElectronico' => null,
                'observaciones' => $this->limpiarTexto($opciones['observaciones'] ?? null, 3000),
            ],
            'apendice' => $opciones['apendice'] ?? null,
        ];
    }

    /**
     * DTE-05: Nota de Crédito Electrónica (fe-nc-v4.json, versión 4).
     * Requiere dte_origen_id apuntando a un CCF ('03') emitido previamente.
     * Si no se pasa $opciones['items'], toma todas las líneas de la venta del DTE origen.
     *
     * @param  array<string, mixed>  $opciones
     * @return array<string, mixed>
     */
    public function buildNotaCredito(DteDocumento $dte, array $opciones = []): array
    {
        if (empty($dte->dte_origen_id)) {
            throw new InvalidArgumentException('Una Nota de Crédito (05) requiere dte_origen_id apuntando al DTE origen.');
        }

        $dteOrigen = DteDocumento::query()->find($dte->dte_origen_id);
        if (! $dteOrigen) {
            throw new RuntimeException("No se encontró el DTE origen id={$dte->dte_origen_id}.");
        }

        [$ventaOrigen, $cliente, $detallesOrigen] = $this->cargarDatosVenta($dteOrigen);

        $ivaTasa = (float) config('hacienda.iva_tasa', 0.13);
        $uniMedidaDefault = (int) config('hacienda.uni_medida_default', 59);
        $numDocOrigen = strtoupper((string) $dteOrigen->codigo_generacion);
        $tipoDocOrigen = str_pad(trim((string) $dteOrigen->tipo_dte), 2, '0', STR_PAD_LEFT);

        $lineasFuente = $opciones['items'] ?? null;
        if (is_array($lineasFuente) && count($lineasFuente) === 0) {
            throw new InvalidArgumentException('Si envías $opciones["items"] en NC, debe contener al menos un ítem.');
        }

        $cuerpoDocumento = [];
        $totalGravada = 0.0;
        $totalDescu = 0.0;
        $totalIva = 0.0;
        $totalIvaPerci = 0.0;
        $totalIvaRete = 0.0;

        if (is_array($lineasFuente)) {
            foreach (array_values($lineasFuente) as $index => $item) {
                $cantidad = (float) ($item['cantidad'] ?? 1);
                $precioSinIva = $this->roundPrecio((float) ($item['precioUni'] ?? 0));
                $montoDescu = $this->roundMonto((float) ($item['montoDescu'] ?? 0));
                $ventaGravada = $this->roundMonto(($precioSinIva * $cantidad) - $montoDescu);
                $ivaLinea = $this->roundMonto((float) ($item['totalIva'] ?? ($ventaGravada * $ivaTasa)));
                $ivaPerciLinea = $this->roundMonto((float) ($item['ivaPerci'] ?? 0));
                $ivaReteLinea = $this->roundMonto((float) ($item['ivaRete'] ?? 0));

                $totalGravada = $this->roundMonto($totalGravada + $ventaGravada);
                $totalDescu = $this->roundMonto($totalDescu + $montoDescu);
                $totalIva = $this->roundMonto($totalIva + $ivaLinea);
                $totalIvaPerci = $this->roundMonto($totalIvaPerci + $ivaPerciLinea);
                $totalIvaRete = $this->roundMonto($totalIvaRete + $ivaReteLinea);

                $cuerpoDocumento[] = [
                    'numItem' => $index + 1,
                    'tipoItem' => (int) ($item['tipoItem'] ?? 1),
                    'numeroDocumento' => $numDocOrigen,
                    'cantidad' => $cantidad,
                    'codigo' => $this->limpiarTexto($item['codigo'] ?? null, 25),
                    'codTributo' => null,
                    'uniMedida' => (int) ($item['uniMedida'] ?? $uniMedidaDefault),
                    'descripcion' => $this->limpiarTexto($item['descripcion'] ?? 'AJUSTE', 1000) ?? 'AJUSTE',
                    'precioUni' => $precioSinIva,
                    'montoDescu' => $montoDescu,
                    'ventaNoSuj' => 0.0,
                    'ventaExenta' => 0.0,
                    'ventaGravada' => $ventaGravada,
                    'tributos' => [self::TRIBUTO_IVA],
                    'noGravado' => 0.0,
                    'ivaPerci' => $ivaPerciLinea,
                    'totalIva' => $ivaLinea,
                    'ivaRete' => $ivaReteLinea,
                ];
            }
        } else {
            foreach ($detallesOrigen as $index => $detalle) {
                $cantidad = (float) $detalle->cantidad;
                $precioSinIva = $this->roundPrecio((float) $detalle->precio_unitario_sin_iva);
                $montoDescu = 0.0;
                $ventaGravada = $this->roundMonto(($precioSinIva * $cantidad) - $montoDescu);
                $ivaLinea = $this->roundMonto($ventaGravada * $ivaTasa);

                $totalGravada = $this->roundMonto($totalGravada + $ventaGravada);
                $totalIva = $this->roundMonto($totalIva + $ivaLinea);

                $cuerpoDocumento[] = [
                    'numItem' => $index + 1,
                    'tipoItem' => $detalle->es_servicio ? 2 : 1,
                    'numeroDocumento' => $numDocOrigen,
                    'cantidad' => $cantidad,
                    'codigo' => $this->limpiarTexto($detalle->producto_codigo, 25),
                    'codTributo' => null,
                    'uniMedida' => $uniMedidaDefault,
                    'descripcion' => $this->limpiarTexto($detalle->producto_nombre, 1000) ?? 'PRODUCTO',
                    'precioUni' => $precioSinIva,
                    'montoDescu' => $montoDescu,
                    'ventaNoSuj' => 0.0,
                    'ventaExenta' => 0.0,
                    'ventaGravada' => $ventaGravada,
                    'tributos' => [self::TRIBUTO_IVA],
                    'noGravado' => 0.0,
                    'ivaPerci' => 0.0,
                    'totalIva' => $ivaLinea,
                    'ivaRete' => 0.0,
                ];
            }
        }

        $montoTotalOperacion = $this->roundMonto($totalGravada + $totalIva);
        $totalPagar = $this->roundMonto($montoTotalOperacion + $totalIvaPerci - $totalIvaRete);

        $tributosResumen = $totalGravada > 0 ? [[
            'codigo' => self::TRIBUTO_IVA,
            'descripcion' => $this->resolverDescTributo(self::TRIBUTO_IVA),
            'valor' => $totalIva,
        ]] : null;

        return [
            'identificacion' => $this->construirIdentificacion($dte, '05', $opciones['fusion'] ?? null),
            'documentoRelacionado' => [[
                'tipoDocumento' => $tipoDocOrigen,
                'tipoGeneracion' => 2, // 2 = Electrónico
                'numeroDocumento' => $numDocOrigen,
                'fechaEmision' => $this->formatearFecha($dteOrigen->fecha_emision),
            ]],
            'emisor' => $this->construirEmisor('05'),
            'receptor' => $this->construirReceptorNotaCredito($cliente),
            'ventaTercero' => null,
            'cuerpoDocumento' => $cuerpoDocumento,
            'resumen' => [
                'totalNoSuj' => 0.0,
                'totalExenta' => 0.0,
                'totalGravada' => $totalGravada,
                'subTotalVentas' => $totalGravada,
                'totalDescu' => $totalDescu,
                'tributos' => $tributosResumen,
                'montoTotalOperacion' => $montoTotalOperacion,
                'ivaPerci' => $totalIvaPerci,
                'totalIva' => $totalIva,
                'ivaRete' => $totalIvaRete,
                'totalNoGravado' => 0.0,
                'totalPagar' => $totalPagar,
                'totalLetras' => $this->montoALetras->convertir($totalPagar),
                'condicionOperacion' => (int) ($opciones['condicionOperacion'] ?? 1),
                'observaciones' => $this->limpiarTexto($opciones['observaciones'] ?? null, 3000),
                'codigoRetencionMH' => $this->limpiarTexto($opciones['codigoRetencionMH'] ?? null, 2),
            ],
            'apendice' => $opciones['apendice'] ?? null,
        ];
    }

    /**
     * DTE-14: Factura de Sujeto Excluido (fe-fse-v2.json, versión 2).
     * Lee directamente compras_sujeto_excluido, detalle_compras_sujeto_excluido y sujetos_excluidos.
     *
     * @param  array<string, mixed>  $opciones
     * @return array<string, mixed>
     */
    public function buildFse(DteDocumento $dte, array $opciones = []): array
    {
        if (empty($dte->compra_fse_id)) {
            throw new InvalidArgumentException('Una FSE (14) requiere compra_fse_id.');
        }

        $compra = DB::table('compras_sujeto_excluido')->where('id', $dte->compra_fse_id)->first();
        if (! $compra) {
            throw new RuntimeException("No se encontró compras_sujeto_excluido id={$dte->compra_fse_id}.");
        }

        $sujeto = DB::table('sujetos_excluidos')->where('id', $compra->sujeto_excluido_id)->first();
        if (! $sujeto) {
            throw new RuntimeException("No se encontró sujetos_excluidos id={$compra->sujeto_excluido_id}.");
        }

        $detalles = DB::table('detalle_compras_sujeto_excluido')
            ->where('compra_fse_id', $compra->id)
            ->orderBy('num_item')
            ->get();

        if ($detalles->isEmpty()) {
            throw new RuntimeException("La compra FSE id={$compra->id} no tiene líneas de detalle.");
        }

        $cuerpoDocumento = [];
        $totalCompra = 0.0;
        $descuItems = 0.0;

        foreach ($detalles as $index => $detalle) {
            $cantidad = (float) $detalle->cantidad;
            $precioUni = $this->roundPrecio((float) $detalle->precio_unitario);
            $montoDescu = $this->roundMonto((float) $detalle->monto_descuento);
            $lineaCompra = $this->roundMonto((float) $detalle->compra);

            $totalCompra = $this->roundMonto($totalCompra + $lineaCompra);
            $descuItems = $this->roundMonto($descuItems + $montoDescu);

            $cuerpoDocumento[] = [
                'numItem' => (int) ($detalle->num_item ?: ($index + 1)),
                'tipoItem' => (int) $detalle->tipo_item,
                'cantidad' => $cantidad,
                'codigo' => $this->limpiarTexto($detalle->codigo, 25),
                'uniMedida' => (int) $detalle->unidad_medida_codigo,
                'descripcion' => $this->limpiarTexto($detalle->descripcion, 1000) ?? 'SERVICIO',
                'precioUni' => $precioUni,
                'montoDescu' => $montoDescu,
                'compra' => $lineaCompra,
            ];
        }

        $descuGlobal = $this->roundMonto((float) $compra->descuento);
        $totalDescu = $this->roundMonto($descuItems + $descuGlobal);
        $subTotal = $this->roundMonto($totalCompra - $descuGlobal);
        $reteRenta = $this->roundMonto((float) $compra->rete_renta);
        $totalPagar = $this->roundMonto($subTotal - $reteRenta);

        $condicionOperacion = (int) $compra->condicion_operacion;
        $formaPago = $this->limpiarTexto($compra->forma_pago_codigo, 2) ?? '01';
        $pagos = $this->construirPagos(
            formaPago: $formaPago,
            montoPago: $totalPagar,
            condicionOperacion: $condicionOperacion,
            referencia: $this->limpiarTexto($compra->referencia_pago, 50),
            plazo: $this->limpiarTexto($compra->plazo_codigo, 2),
            periodo: $compra->periodo !== null ? (int) $compra->periodo : null,
        );

        $tipoDocSujeto = str_pad(trim((string) $sujeto->tipo_documento), 2, '0', STR_PAD_LEFT);
        $numDocSujeto = $this->normalizarNumeroDocumento($tipoDocSujeto, (string) $sujeto->num_documento);
        if ($numDocSujeto === null) {
            throw new InvalidArgumentException("El sujeto excluido id={$sujeto->id} no tiene num_documento válido.");
        }

        $codActividad = $this->limpiarTexto($sujeto->cod_actividad, 6);
        $descActividad = $this->resolverDescActividad($codActividad, $sujeto->desc_actividad);

        return [
            'identificacion' => $this->construirIdentificacion($dte, '14'),
            'emisor' => $this->construirEmisor('14'),
            'receptor' => [
                'tipoDocumento' => $tipoDocSujeto,
                'numDocumento' => $numDocSujeto,
                'nombre' => $this->limpiarTexto($sujeto->nombre, 250) ?? 'SUJETO EXCLUIDO',
                'codActividad' => $codActividad,
                'descActividad' => $descActividad,
                'direccion' => [
                    'departamento' => str_pad(trim((string) $sujeto->departamento_codigo), 2, '0', STR_PAD_LEFT),
                    'municipio' => str_pad(trim((string) $sujeto->municipio_codigo), 2, '0', STR_PAD_LEFT),
                    'distrito' => str_pad(trim((string) $sujeto->distrito_codigo), 2, '0', STR_PAD_LEFT),
                    'complemento' => $this->limpiarTexto($sujeto->complemento_direccion, 200) ?? 'SIN DIRECCION',
                ],
                'telefono' => $this->limpiarTelefono($sujeto->telefono),
                'correo' => $this->limpiarCorreo($sujeto->correo),
            ],
            'cuerpoDocumento' => $cuerpoDocumento,
            'resumen' => [
                'totalCompra' => $totalCompra,
                'descu' => $descuGlobal,
                'totalDescu' => $totalDescu,
                'subTotal' => $subTotal,
                'reteRenta' => $reteRenta,
                'totalPagar' => $totalPagar,
                'totalLetras' => $this->montoALetras->convertir($totalPagar),
                'condicionOperacion' => $condicionOperacion,
                'pagos' => $pagos,
                'observaciones' => $this->limpiarTexto($opciones['observaciones'] ?? $compra->observaciones, 3000),
            ],
            'apendice' => $opciones['apendice'] ?? null,
        ];
    }

    /**
     * @return array{0: object, 1: object, 2: \Illuminate\Support\Collection<int, object>}
     */
    private function cargarDatosVenta(DteDocumento $dte): array
    {
        if (empty($dte->venta_id)) {
            throw new InvalidArgumentException("El DTE id={$dte->id} (tipo {$dte->tipo_dte}) requiere venta_id.");
        }

        $venta = DB::table('ventas')->where('id', $dte->venta_id)->first();
        if (! $venta) {
            throw new RuntimeException("No se encontró la venta id={$dte->venta_id}.");
        }

        $cliente = DB::table('clientes')->where('id', $venta->cliente_id)->first();
        if (! $cliente) {
            throw new RuntimeException("No se encontró el cliente id={$venta->cliente_id}.");
        }

        $detalles = DB::table('venta_detalles as vd')
            ->join('productos as p', 'p.id', '=', 'vd.producto_id')
            ->where('vd.venta_id', $venta->id)
            ->orderBy('vd.id')
            ->select([
                'vd.cantidad',
                'vd.precio_unitario_sin_iva',
                'vd.monto_iva_unitario',
                'vd.subtotal_linea',
                'p.codigo as producto_codigo',
                'p.nombre as producto_nombre',
                'p.es_servicio',
            ])
            ->get();

        if ($detalles->isEmpty()) {
            throw new RuntimeException("La venta id={$venta->id} no tiene líneas en venta_detalles.");
        }

        return [$venta, $cliente, $detalles];
    }

    /**
     * @return array<string, mixed>
     */
    private function construirIdentificacion(DteDocumento $dte, string $tipoDte, ?string $fusion = null): array
    {
        $version = (int) config("hacienda.schemas.{$tipoDte}.version", $dte->version_esquema);
        $ambiente = str_pad(trim((string) ($dte->ambiente ?: config('hacienda.ambiente', '00'))), 2, '0', STR_PAD_LEFT);
        $tipoContingencia = $dte->tipo_contingencia !== null ? (int) $dte->tipo_contingencia : null;

        $identificacion = [
            'version' => $version,
            'ambiente' => $ambiente,
            'tipoDte' => $tipoDte,
            'numeroControl' => trim((string) $dte->numero_control),
            'codigoGeneracion' => strtoupper(trim((string) $dte->codigo_generacion)),
            'tipoModelo' => (int) ($dte->modelo_facturacion ?: config('hacienda.tipo_modelo_default', 1)),
            'tipoOperacion' => (int) ($dte->tipo_transmision ?: config('hacienda.tipo_operacion_default', 1)),
            'tipoContingencia' => $tipoContingencia,
            'motivoContin' => $this->limpiarTexto($dte->motivo_contingencia, 500),
            'fecEmi' => $this->formatearFecha($dte->fecha_emision),
            'horEmi' => $this->formatearHora($dte->hora_emision),
            'tipoMoneda' => strtoupper(trim((string) config('hacienda.tipo_moneda', 'USD'))),
        ];

        if ($tipoDte === '05') {
            $identificacion['fusion'] = $this->limpiarTexto($fusion, 50);
        }

        return $identificacion;
    }

    /**
     * Emite únicamente las llaves que corresponden a cada esquema v2/v4.
     *
     * @return array<string, mixed>
     */
    private function construirEmisor(string $tipoDte): array
    {
        $cfg = config('hacienda.emisor', []);
        $schemaCfg = config("hacienda.schemas.{$tipoDte}", []);

        $codActividad = $this->limpiarTexto($cfg['cod_actividad'] ?? null, 6);
        $descActividad = $this->resolverDescActividad($codActividad, $cfg['desc_actividad'] ?? null);

        $emisor = [
            'nit' => $this->soloDigitos($cfg['nit'] ?? null) ?? '',
            'nrc' => $this->soloDigitos($cfg['nrc'] ?? null) ?? '',
            'nombre' => $this->limpiarTexto($cfg['nombre'] ?? null, 250) ?? '',
            'codActividad' => $codActividad ?? '',
            'descActividad' => $descActividad ?? '',
        ];

        // FSE (14) NO lleva nombreComercial (controlado desde config/hacienda.php).
        if (($schemaCfg['usa_nombre_comercial'] ?? ($tipoDte !== '14')) === true) {
            $emisor['nombreComercial'] = $this->limpiarTexto($cfg['nombre_comercial'] ?? null, 150);
        }

        $emisor['direccion'] = [
            'departamento' => str_pad(trim((string) ($cfg['direccion']['departamento'] ?? '')), 2, '0', STR_PAD_LEFT),
            'municipio' => str_pad(trim((string) ($cfg['direccion']['municipio'] ?? '')), 2, '0', STR_PAD_LEFT),
            'distrito' => str_pad(trim((string) ($cfg['direccion']['distrito'] ?? '')), 2, '0', STR_PAD_LEFT),
            'complemento' => $this->limpiarTexto($cfg['direccion']['complemento'] ?? null, 200) ?? '',
        ];

        $emisor['telefono'] = $this->limpiarTelefono($cfg['telefono'] ?? null) ?? '';
        $emisor['correo'] = $this->limpiarCorreo($cfg['correo'] ?? null) ?? '';

        // NC (05) NO lleva codEstable ni codPuntoVenta (controlado desde config/hacienda.php).
        if (($schemaCfg['usa_codigos_emisor'] ?? ($tipoDte !== '05')) === true) {
            $emisor['codEstable'] = $this->limpiarTexto($cfg['cod_estable'] ?? null, 4);
            $emisor['codPuntoVenta'] = $this->limpiarTexto($cfg['cod_punto_venta'] ?? null, 4);
        }


        return $emisor;
    }

    /**
     * @return array<string, mixed>
     */
    private function construirReceptorFactura(object $cliente): array
    {
        [$tipoDoc, $numDoc] = $this->extraerDocumentoCliente($cliente);
        $esConsumidorGenerico = $numDoc === null;

        if ($esConsumidorGenerico) {
            return [
                'tipoDocumento' => null,
                'numDocumento' => null,
                'nrc' => null,
                'nombre' => $this->limpiarTexto($cliente->nombre, 250) ?? 'CONSUMIDOR FINAL',
                'codActividad' => null,
                'descActividad' => null,
                'direccion' => null,
                'telefono' => $this->limpiarTelefono($cliente->telefono),
                'correo' => $this->limpiarCorreo($cliente->email),
            ];
        }

        $codActividad = $this->limpiarTexto($cliente->cod_actividad, 6);
        $descActividad = $this->resolverDescActividad($codActividad, $cliente->actividad_economica);

        return [
            'tipoDocumento' => $tipoDoc,
            'numDocumento' => $numDoc,
            'nrc' => $this->soloDigitos($cliente->nrc),
            'nombre' => $this->limpiarTexto($cliente->nombre, 250) ?? 'CONSUMIDOR FINAL',
            'codActividad' => $codActividad,
            'descActividad' => $descActividad,
            'direccion' => $this->construirDireccionCliente($cliente),
            'telefono' => $this->limpiarTelefono($cliente->telefono),
            'correo' => $this->limpiarCorreo($cliente->email),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function construirReceptorCcf(object $cliente): array
    {
        $nit = $this->soloDigitos($cliente->nit);
        $nrc = $this->soloDigitos($cliente->nrc);
        $codActividad = $this->limpiarTexto($cliente->cod_actividad, 6);
        $descActividad = $this->resolverDescActividad($codActividad, $cliente->actividad_economica);
        $direccion = $this->construirDireccionCliente($cliente);

        $faltantes = [];
        if ($nit === null) {
            $faltantes[] = 'nit';
        }
        if ($nrc === null) {
            $faltantes[] = 'nrc';
        }
        if ($codActividad === null || $descActividad === null) {
            $faltantes[] = 'cod_actividad/actividad_economica';
        }
        if ($direccion === null) {
            $faltantes[] = 'departamento_codigo/municipio_codigo/distrito_codigo/direccion';
        }
        if ($faltantes !== []) {
            throw new InvalidArgumentException(
                "El cliente id={$cliente->id} no tiene completos los campos obligatorios para CCF (03): "
                . implode(', ', $faltantes)
            );
        }

        return [
            'nit' => $nit,
            'nrc' => $nrc,
            'nombre' => $this->limpiarTexto($cliente->nombre, 250) ?? '',
            'codActividad' => $codActividad,
            'descActividad' => $descActividad,
            'nombreComercial' => $this->limpiarTexto($cliente->nombre_comercial, 150),
            'direccion' => $direccion,
            'telefono' => $this->limpiarTelefono($cliente->telefono),
            'correo' => $this->limpiarCorreo($cliente->email),
        ];
    }

    /**
     * En fe-nc-v4.json el receptor usa tipoDocumento + numDocumento (no nit).
     *
     * @return array<string, mixed>
     */
    private function construirReceptorNotaCredito(object $cliente): array
    {
        [$tipoDoc, $numDoc] = $this->extraerDocumentoCliente($cliente, preferirNit: true);
        $direccion = $this->construirDireccionCliente($cliente);
        $codActividad = $this->limpiarTexto($cliente->cod_actividad, 6);
        $descActividad = $this->resolverDescActividad($codActividad, $cliente->actividad_economica);

        if ($tipoDoc === null || $numDoc === null || $direccion === null) {
            throw new InvalidArgumentException(
                "El cliente id={$cliente->id} debe tener documento de identificación y dirección completa para Nota de Crédito (05)."
            );
        }

        return [
            'tipoDocumento' => $tipoDoc,
            'numDocumento' => $numDoc,
            'nrc' => $this->soloDigitos($cliente->nrc),
            'nombre' => $this->limpiarTexto($cliente->nombre, 250) ?? '',
            'codActividad' => $codActividad,
            'descActividad' => $descActividad,
            'nombreComercial' => $this->limpiarTexto($cliente->nombre_comercial, 150),
            'direccion' => $direccion,
            'telefono' => $this->limpiarTelefono($cliente->telefono),
            'correo' => $this->limpiarCorreo($cliente->email),
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extraerDocumentoCliente(object $cliente, bool $preferirNit = false): array
    {
        $nit = $this->soloDigitos($cliente->nit);
        $dui = $this->normalizarNumeroDocumento('13', $cliente->dui);
        $tipoOtro = $this->limpiarTexto($cliente->tipo_documento, 2);
        $numOtro = $this->limpiarTexto($cliente->num_documento_otro, 20);

        if ($preferirNit && $nit !== null) {
            return ['36', $nit];
        }

        if ($dui !== null) {
            return ['13', $dui];
        }

        if ($nit !== null) {
            return ['36', $nit];
        }

        if ($tipoOtro !== null && $numOtro !== null) {
            $tipoNormalizado = str_pad($tipoOtro, 2, '0', STR_PAD_LEFT);
            return [$tipoNormalizado, $this->normalizarNumeroDocumento($tipoNormalizado, $numOtro)];
        }

        return [null, null];
    }

    /**
     * @return array{departamento: string, municipio: string, distrito: string, complemento: string}|null
     */
    private function construirDireccionCliente(object $cliente): ?array
    {
        $depto = $this->limpiarTexto($cliente->departamento_codigo, 2);
        $muni = $this->limpiarTexto($cliente->municipio_codigo, 2);
        $distrito = $this->limpiarTexto($cliente->distrito_codigo, 2);
        $complemento = $this->limpiarTexto($cliente->direccion, 200);

        if ($depto === null || $muni === null || $distrito === null || $complemento === null) {
            return null;
        }

        return [
            'departamento' => str_pad($depto, 2, '0', STR_PAD_LEFT),
            'municipio' => str_pad($muni, 2, '0', STR_PAD_LEFT),
            'distrito' => str_pad($distrito, 2, '0', STR_PAD_LEFT),
            'complemento' => $complemento,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function construirPagos(
        string $formaPago,
        float $montoPago,
        int $condicionOperacion,
        ?string $referencia = null,
        ?string $plazo = null,
        ?int $periodo = null,
    ): array {
        return [[
            'codigo' => $formaPago,
            'montoPago' => $montoPago,
            'referencia' => $referencia,
            'plazo' => $condicionOperacion === 2 ? $plazo : null,
            'periodo' => $condicionOperacion === 2 ? $periodo : null,
        ]];
    }

    private function resolverFormaPago(?string $metodoPago): string
    {
        $mapa = config('hacienda.map_metodos_pago', []);
        $clave = mb_strtolower(trim((string) $metodoPago), 'UTF-8');

        return $mapa[$clave] ?? '01';
    }

    private function resolverDescActividad(?string $codActividad, ?string $fallback): ?string
    {
        $limpio = $this->limpiarTexto($fallback, 150);
        if ($limpio !== null) {
            return $limpio;
        }

        if ($codActividad === null) {
            return null;
        }

        $desc = DB::table('mh_actividades_economicas')
            ->where('codigo', $codActividad)
            ->value('descripcion');

        return $this->limpiarTexto(is_string($desc) ? $desc : null, 150);
    }

    private function resolverDescTributo(string $codigo): string
    {
        $desc = DB::table('mh_tributos')
            ->where('codigo', $codigo)
            ->value('descripcion');

        return $this->limpiarTexto(is_string($desc) ? $desc : null, 300)
            ?? 'Impuesto al Valor Agregado 13%';
    }

    private function normalizarNumeroDocumento(?string $tipoDoc, ?string $valor): ?string
    {
        $limpio = $this->limpiarTexto($valor, 20);
        if ($limpio === null) {
            return null;
        }

        // DUI (13): formato XXXXXXXX-X
        if ($tipoDoc === '13') {
            $digitos = $this->soloDigitos($limpio);
            if ($digitos !== null && strlen($digitos) === 9) {
                return substr($digitos, 0, 8) . '-' . substr($digitos, 8, 1);
            }
            return $limpio;
        }

        // NIT (36): solo dígitos (9 o 14 dígitos, sin guiones)
        if ($tipoDoc === '36') {
            return $this->soloDigitos($limpio);
        }

        return $limpio;
    }

    private function soloDigitos(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', $valor);
        return ($digitos !== null && $digitos !== '') ? $digitos : null;
    }

    private function limpiarTelefono(?string $valor): ?string
    {
        $digitos = $this->soloDigitos($valor);
        if ($digitos === null || strlen($digitos) < 8) {
            return null;
        }

        return substr($digitos, 0, 30);
    }

    private function limpiarCorreo(?string $valor): ?string
    {
        $correo = $this->limpiarTexto($valor, 100);
        if ($correo === null || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return mb_strtolower($correo, 'UTF-8');
    }

    private function limpiarTexto(?string $valor, int $maxLength = 200): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) preg_replace('/\s+/u', ' ', $valor));
        if ($texto === '') {
            return null;
        }

        return mb_substr($texto, 0, $maxLength, 'UTF-8');
    }

    private function formatearFecha(mixed $valor): string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        return substr(trim((string) $valor), 0, 10);
    }

    private function formatearHora(mixed $valor): string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('H:i:s');
        }

        return substr(trim((string) $valor), 0, 8);
    }

    private function roundMonto(int|float|string $valor): float
    {
        $r = round((float) $valor, 2, PHP_ROUND_HALF_UP);
        return $r == 0.0 ? 0.0 : $r;
    }

    private function roundPrecio(int|float|string $valor): float
    {
        $r = round((float) $valor, 6, PHP_ROUND_HALF_UP);
        return $r == 0.0 ? 0.0 : $r;
    }
}
