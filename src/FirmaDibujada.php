<?php

/**
 * Firma dibujada en pantalla (dedo o mouse): valida la imagen y el trazo que envía el navegador.
 *
 * - Imagen: JPEG en data URL (fondo blanco, sin transparencia, para que TCPDF la incruste sin extensiones).
 * - Trazo: lista de trazos, cada uno con puntos [x, y, t] (t en ms desde el primer toque). Es más difícil de
 *   falsificar que la imagen y queda sellado en la evidencia junto con ella.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class FirmaDibujada
{
    public const MAX_BYTES_IMAGEN = 300 * 1024;
    public const MAX_BYTES_TRAZO  = 400 * 1024;
    public const MIN_PUNTOS       = 15;

    /**
     * @return array{imagen: string, trazo: string, puntos: int, trazos: int}|string datos normalizados o el error
     */
    public static function validar(string $data_url, string $trazo_json): array|string
    {
        $prefijo = 'data:image/jpeg;base64,';
        if (!str_starts_with($data_url, $prefijo)) {
            return 'Dibuje su firma en el recuadro.';
        }
        $binario = base64_decode(substr($data_url, strlen($prefijo)), true);
        if ($binario === false || strlen($binario) < 200 || strlen($binario) > self::MAX_BYTES_IMAGEN) {
            return 'La imagen de la firma no es válida.';
        }
        if (!str_starts_with($binario, "\xFF\xD8\xFF")) {
            return 'La imagen de la firma no es válida.';
        }
        $dim = @getimagesizefromstring($binario);
        if ($dim === false || $dim[0] < 100 || $dim[1] < 50 || $dim[0] > 3000 || $dim[1] > 2000) {
            return 'La imagen de la firma no es válida.';
        }

        if (strlen($trazo_json) > self::MAX_BYTES_TRAZO) {
            return 'El trazo de la firma es demasiado grande.';
        }
        $trazos = json_decode($trazo_json, true);
        if (!is_array($trazos) || $trazos === []) {
            return 'Dibuje su firma en el recuadro.';
        }
        $limpio = [];
        $puntos = 0;
        foreach ($trazos as $trazo) {
            if (!is_array($trazo)) {
                return 'El trazo de la firma no es válido.';
            }
            $t = [];
            foreach ($trazo as $p) {
                if (!is_array($p) || count($p) !== 3 || !is_numeric($p[0]) || !is_numeric($p[1]) || !is_numeric($p[2])) {
                    return 'El trazo de la firma no es válido.';
                }
                $t[] = [round((float) $p[0], 1), round((float) $p[1], 1), (int) $p[2]];
            }
            if ($t !== []) {
                $limpio[] = $t;
                $puntos  += count($t);
            }
        }
        if ($puntos < self::MIN_PUNTOS) {
            return 'La firma es demasiado corta. Dibújela completa en el recuadro.';
        }

        return [
            'imagen' => base64_encode($binario),
            'trazo'  => json_encode($limpio),
            'puntos' => $puntos,
            'trazos' => count($limpio),
        ];
    }
}
