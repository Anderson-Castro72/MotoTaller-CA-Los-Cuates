<?php

declare(strict_types=1);

namespace App\Services\Dte;

use InvalidArgumentException;

class MontoALetrasService
{
    private const UNIDADES = [
        '', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE',
    ];

    private const ESPECIALES = [
        10 => 'DIEZ',
        11 => 'ONCE',
        12 => 'DOCE',
        13 => 'TRECE',
        14 => 'CATORCE',
        15 => 'QUINCE',
        16 => 'DIECISÉIS',
        17 => 'DIECISIETE',
        18 => 'DIECIOCHO',
        19 => 'DIECINUEVE',
        20 => 'VEINTE',
        21 => 'VEINTIÚN',
        22 => 'VEINTIDÓS',
        23 => 'VEINTITRÉS',
        24 => 'VEINTICUATRO',
        25 => 'VEINTICINCO',
        26 => 'VEINTISÉIS',
        27 => 'VEINTISIETE',
        28 => 'VEINTIOCHO',
        29 => 'VEINTINUEVE',
    ];

    private const DECENAS = [
        '', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA',
        'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA',
    ];

    private const CENTENAS = [
        '', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS',
        'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS',
    ];

    /**
     * Convierte un monto en USD a formato legible para resumen.totalLetras.
     * Ejemplo: 125.50 -> "CIENTO VEINTICINCO 50/100 USD"
     */
    public function convertir(int|float|string $monto, string $moneda = 'USD'): string
    {
        if (! is_numeric($monto)) {
            throw new InvalidArgumentException('El monto debe ser un valor numérico válido.');
        }

        $valor = (float) $monto;

        if ($valor < 0) {
            throw new InvalidArgumentException('El monto para totalLetras no puede ser negativo.');
        }

        $totalCentavos = (int) round($valor * 100, 0, PHP_ROUND_HALF_UP);
        $entero = intdiv($totalCentavos, 100);
        $centavos = $totalCentavos % 100;

        if ($entero >= 1_000_000_000) {
            throw new InvalidArgumentException('El monto excede el límite soportado (999,999,999.99).');
        }

        $letras = $this->convertirEntero($entero);
        $centavosStr = str_pad((string) $centavos, 2, '0', STR_PAD_LEFT);
        $sufijo = trim(mb_strtoupper($moneda, 'UTF-8'));

        $resultado = $sufijo !== ''
            ? "{$letras} {$centavosStr}/100 {$sufijo}"
            : "{$letras} {$centavosStr}/100";

        return mb_substr($resultado, 0, 200, 'UTF-8');
    }

    private function convertirEntero(int $numero): string
    {
        if ($numero === 0) {
            return 'CERO';
        }

        $partes = [];

        $millones = intdiv($numero, 1_000_000);
        $resto = $numero % 1_000_000;

        if ($millones > 0) {
            $partes[] = $millones === 1
                ? 'UN MILLÓN'
                : $this->convertirMenorAMil($millones) . ' MILLONES';
        }

        $miles = intdiv($resto, 1_000);
        $unidades = $resto % 1_000;

        if ($miles > 0) {
            $partes[] = $miles === 1
                ? 'MIL'
                : $this->convertirMenorAMil($miles) . ' MIL';
        }

        if ($unidades > 0) {
            $partes[] = $this->convertirMenorAMil($unidades);
        }

        return implode(' ', $partes);
    }

    private function convertirMenorAMil(int $numero): string
    {
        if ($numero === 100) {
            return 'CIEN';
        }

        $partes = [];
        $centena = intdiv($numero, 100);
        $resto = $numero % 100;

        if ($centena > 0) {
            $partes[] = self::CENTENAS[$centena];
        }

        if ($resto > 0) {
            if ($resto < 10) {
                $partes[] = self::UNIDADES[$resto];
            } elseif ($resto < 30) {
                $partes[] = self::ESPECIALES[$resto];
            } else {
                $decena = intdiv($resto, 10);
                $unidad = $resto % 10;
                $partes[] = $unidad > 0
                    ? self::DECENAS[$decena] . ' Y ' . self::UNIDADES[$unidad]
                    : self::DECENAS[$decena];
            }
        }

        return implode(' ', $partes);
    }
}
