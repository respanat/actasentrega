<?php

/**
 * Código QR en SVG con la librería que ya trae GLPI:
 * - GLPI 12: tc-lib-barcode (Com\Tecnick\Barcode)
 * - GLPI 11: TCPDF2DBarcode de TCPDF 6
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class Qr
{
    /** SVG del QR, o cadena vacía si no hay librería disponible. */
    public static function svg(string $datos, int $modulo = 6): string
    {
        try {
            if (class_exists(\Com\Tecnick\Barcode\Barcode::class)) {
                $obj = (new \Com\Tecnick\Barcode\Barcode())
                    ->getBarcodeObj('QRCODE,M', $datos, -$modulo, -$modulo, 'black', [-2, -2, -2, -2]);
                return self::limpiar($obj->getSvgCode());
            }
            if (!class_exists('TCPDF2DBarcode', false) && defined('GLPI_ROOT') && is_file(GLPI_ROOT . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_2d.php')) {
                require_once GLPI_ROOT . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
            }
            if (class_exists('TCPDF2DBarcode')) {
                return self::limpiar((new \TCPDF2DBarcode($datos, 'QRCODE,M'))->getBarcodeSVGcode($modulo, $modulo, 'black'));
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /** Quita la declaración XML y el DOCTYPE para incrustar el SVG en HTML, y lo hace escalable. */
    private static function limpiar(string $svg): string
    {
        $svg = preg_replace('/<\?xml.*?\?>|<!DOCTYPE[^>]*>/s', '', $svg) ?? '';
        if (preg_match('/<svg[^>]*\bwidth="([\d.]+)"[^>]*\bheight="([\d.]+)"/', $svg, $m) && !str_contains($svg, 'viewBox')) {
            $svg = preg_replace('/<svg\b/', '<svg viewBox="0 0 ' . $m[1] . ' ' . $m[2] . '"', $svg, 1);
        }
        $svg = preg_replace('/(<svg[^>]*?)\s(width|height)="[^"]*"/', '$1', $svg) ?? $svg;
        $svg = preg_replace('/(<svg[^>]*?)\s(width|height)="[^"]*"/', '$1', $svg) ?? $svg;
        return trim(preg_replace('/<svg\b/', '<svg role="img" aria-label="QR" style="width:100%;height:auto;display:block;background:#fff"', $svg, 1) ?? $svg);
    }
}
