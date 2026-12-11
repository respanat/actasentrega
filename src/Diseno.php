<?php

/**
 * Diseño configurable del acta y de la constancia de firma: logo, colores, nombre de la
 * organización y texto del pie. Se guarda en la configuración de GLPI (contexto
 * «plugin:actasentrega»); el logo, en la carpeta de documentos del plugin.
 *
 * El diseño solo se aplica a los PDF que se generen después de cambiarlo: las actas ya
 * generadas conservan su PDF y su huella (inmutabilidad).
 *
 * La validación (normalizar, colorValido, rgb) no depende de GLPI para poder probarla aislada.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class Diseno
{
    public const CONTEXTO = 'plugin:actasentrega';

    /** Diseño neutro con que se instala el plugin. */
    public const DEFECTOS = [
        'organizacion'     => '',
        'color_principal'  => '#1F4E79',
        'color_encabezado' => '#E8EEF5',
        'pie'              => '',
    ];

    public const MAX_ORGANIZACION = 120;
    public const MAX_PIE          = 200;
    public const MAX_BYTES_LOGO   = 1024 * 1024;
    private const TIPOS_LOGO      = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg'];

    /**
     * Valida y normaliza los valores enviados por el formulario.
     *
     * @return array{valores: array<string, string>, errores: string[]}
     */
    public static function normalizar(array $entrada): array
    {
        $valores = [];
        $errores = [];

        $org = self::texto($entrada['organizacion'] ?? '');
        if (mb_strlen($org) > self::MAX_ORGANIZACION) {
            $errores[] = sprintf('El nombre de la organización admite máximo %d caracteres.', self::MAX_ORGANIZACION);
        }
        $valores['organizacion'] = mb_substr($org, 0, self::MAX_ORGANIZACION);

        $pie = self::texto($entrada['pie'] ?? '');
        if (mb_strlen($pie) > self::MAX_PIE) {
            $errores[] = sprintf('El texto del pie admite máximo %d caracteres.', self::MAX_PIE);
        }
        $valores['pie'] = mb_substr($pie, 0, self::MAX_PIE);

        foreach (['color_principal' => 'principal', 'color_encabezado' => 'de los encabezados'] as $campo => $nombre) {
            $color = strtoupper(trim((string) ($entrada[$campo] ?? '')));
            if (!self::colorValido($color)) {
                $errores[] = sprintf('El color %s no es válido (use el formato #RRGGBB).', $nombre);
                $color = self::DEFECTOS[$campo];
            }
            $valores[$campo] = $color;
        }

        return ['valores' => $valores, 'errores' => $errores];
    }

    public static function colorValido(string $color): bool
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1;
    }

    /** @return int[] [r, g, b] */
    public static function rgb(string $color): array
    {
        $color = self::colorValido($color) ? $color : self::DEFECTOS['color_principal'];
        return [hexdec(substr($color, 1, 2)), hexdec(substr($color, 3, 2)), hexdec(substr($color, 5, 2))];
    }

    /** Una sola línea, sin caracteres de control ni espacios repetidos. */
    private static function texto(mixed $s): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $s) ?? '';
        return trim(preg_replace('/\s{2,}/u', ' ', $s) ?? '');
    }

    /**
     * Diseño vigente: valores guardados (o los de fábrica) y la ruta del logo, si hay.
     *
     * @return array{organizacion: string, color_principal: string, color_encabezado: string, pie: string, logo: ?string}
     */
    public static function actual(): array
    {
        $guardados = class_exists(\Config::class)
            ? (array) \Config::getConfigurationValues(self::CONTEXTO, array_keys(self::DEFECTOS))
            : [];
        $d = self::normalizar(array_merge(self::DEFECTOS, array_filter($guardados, fn ($v) => $v !== null)))['valores'];
        $d['logo'] = self::rutaLogo();
        return $d;
    }

    /** @return string[] errores (vacío si se guardó) */
    public static function guardar(array $entrada): array
    {
        $r = self::normalizar($entrada);
        if ($r['errores'] === []) {
            \Config::setConfigurationValues(self::CONTEXTO, $r['valores']);
        }
        return $r['errores'];
    }

    public static function desinstalar(): void
    {
        \Config::deleteConfigurationValues(self::CONTEXTO, array_merge(array_keys(self::DEFECTOS), Entra::CAMPOS));
        self::quitarLogo();
    }

    // ---------------------------------------------------------------- logo

    private static function carpeta(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/actasentrega';
    }

    public static function rutaLogo(): ?string
    {
        if (!defined('GLPI_PLUGIN_DOC_DIR')) {
            return null;
        }
        foreach (self::TIPOS_LOGO as $ext) {
            $ruta = self::carpeta() . '/logo.' . $ext;
            if (is_file($ruta) && is_readable($ruta)) {
                return $ruta;
            }
        }
        return null;
    }

    /**
     * Valida y guarda el logo subido (PNG o JPG, máximo 1 MB). Reemplaza el anterior.
     *
     * @param array $archivo entrada de $_FILES
     * @return true|string true o el mensaje de error
     */
    public static function guardarLogo(array $archivo): bool|string
    {
        if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $archivo['tmp_name'])) {
            return 'No se pudo recibir el archivo del logo.';
        }
        $tipo = self::tipoImagen((string) $archivo['tmp_name'], (int) $archivo['size']);
        if (is_string($tipo)) {
            return $tipo;
        }
        if (!is_dir(self::carpeta()) && !mkdir(self::carpeta(), 0755, true)) {
            return 'No se pudo crear la carpeta del logo en los archivos de GLPI.';
        }
        self::quitarLogo();
        $destino = self::carpeta() . '/logo.' . self::TIPOS_LOGO[$tipo];
        if (!move_uploaded_file((string) $archivo['tmp_name'], $destino)) {
            return 'No se pudo guardar el logo.';
        }
        @chmod($destino, 0644);
        return true;
    }

    /**
     * Comprueba que el archivo sea de verdad una imagen PNG o JPG de tamaño razonable.
     *
     * @return int|string tipo IMAGETYPE_* o el mensaje de error
     */
    public static function tipoImagen(string $ruta, int $bytes): int|string
    {
        if ($bytes <= 0 || $bytes > self::MAX_BYTES_LOGO) {
            return 'El logo debe pesar máximo 1 MB.';
        }
        $info = @getimagesize($ruta);
        if ($info === false || !isset(self::TIPOS_LOGO[$info[2]])) {
            return 'El logo debe ser una imagen PNG o JPG.';
        }
        if ($info[0] < 16 || $info[1] < 16 || $info[0] > 4000 || $info[1] > 4000) {
            return 'El logo debe medir entre 16 y 4000 píxeles por lado.';
        }
        return $info[2];
    }

    public static function quitarLogo(): void
    {
        if (!defined('GLPI_PLUGIN_DOC_DIR')) {
            return;
        }
        foreach (self::TIPOS_LOGO as $ext) {
            $ruta = self::carpeta() . '/logo.' . $ext;
            if (is_file($ruta)) {
                @unlink($ruta);
            }
        }
    }

    /** Logo como data URL para la vista previa del formulario. */
    public static function logoDataUrl(): string
    {
        $ruta = self::rutaLogo();
        if ($ruta === null) {
            return '';
        }
        $mime = str_ends_with($ruta, '.png') ? 'image/png' : 'image/jpeg';
        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($ruta));
    }
}
