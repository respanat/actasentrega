<?php

/**
 * Pruebas del diseño configurable: validación de los valores, del logo y bloques de especificaciones.
 */

namespace GlpiPlugin\Actasentrega\Tests;

use GlpiPlugin\Actasentrega\Diseno;
use GlpiPlugin\Actasentrega\PdfRenderer;
use PHPUnit\Framework\TestCase;

final class DisenoTest extends TestCase
{
    public function testAceptaValoresValidosYNormalizaColores(): void
    {
        $r = Diseno::normalizar([
            'organizacion'     => '  Mi   empresa S.A.S. ',
            'color_principal'  => '#c8102e',
            'color_encabezado' => '#F6E3E6',
            'pie'              => "NIT 900\n123",
        ]);
        $this->assertSame([], $r['errores']);
        $this->assertSame('Mi empresa S.A.S.', $r['valores']['organizacion']);
        $this->assertSame('#C8102E', $r['valores']['color_principal']);
        $this->assertSame('NIT 900 123', $r['valores']['pie']);
    }

    public function testRechazaColorInvalidoYUsaElDeFabrica(): void
    {
        $r = Diseno::normalizar(['color_principal' => 'red', 'color_encabezado' => '#E8EEF5']);
        $this->assertSame(1, count($r['errores']));
        $this->assertSame(Diseno::DEFECTOS['color_principal'], $r['valores']['color_principal']);
    }

    public function testRechazaTextosDemasiadoLargos(): void
    {
        $r = Diseno::normalizar([
            'organizacion'     => str_repeat('a', Diseno::MAX_ORGANIZACION + 1),
            'pie'              => str_repeat('b', Diseno::MAX_PIE + 1),
            'color_principal'  => '#000000',
            'color_encabezado' => '#FFFFFF',
        ]);
        $this->assertSame(2, count($r['errores']));
        $this->assertSame(Diseno::MAX_ORGANIZACION, mb_strlen($r['valores']['organizacion']));
    }

    public function testRgb(): void
    {
        $this->assertSame([31, 78, 121], Diseno::rgb('#1F4E79'));
    }

    public function testLogoSoloPngOJpg(): void
    {
        $dir = sys_get_temp_dir();
        $png = $dir . '/actas-logo-prueba.png';
        $im = imagecreatetruecolor(120, 40);
        imagepng($im, $png);
        $this->assertSame(IMAGETYPE_PNG, Diseno::tipoImagen($png, filesize($png)));

        $gif = $dir . '/actas-logo-prueba.gif';
        imagegif($im, $gif);
        $this->assertIsString(Diseno::tipoImagen($gif, filesize($gif)));

        $txt = $dir . '/actas-logo-prueba.txt';
        file_put_contents($txt, '<?php echo 1;');
        $this->assertIsString(Diseno::tipoImagen($txt, filesize($txt)));

        $this->assertIsString(Diseno::tipoImagen($png, Diseno::MAX_BYTES_LOGO + 1));
        @unlink($png);
        @unlink($gif);
        @unlink($txt);
    }

    public function testEspecificacionesEnBloquesUniformes(): void
    {
        $html = PdfRenderer::bloquesDetalle([
            'procesador' => 'Intel <i3>',
            'memoria'    => '4 GB',
            'pantalla'   => '14"',
            'tipo_equipo' => 'Portátil',
        ], '#123456');
        // 4 datos en filas de 3: dos filas (cada una con la columna de sangría), la segunda completada con celdas vacías
        $this->assertSame(2, substr_count($html, '<tr'));
        $this->assertSame(8, substr_count($html, '<td'));
        // Tabla propia, sin anidar (TCPDF 7 no respeta el ancho de tablas anidadas)
        $this->assertSame(1, substr_count($html, '<table'));
        $this->assertStringContainsString('Memoria RAM', $html);
        $this->assertStringContainsString('Intel &lt;i3&gt;', $html);
        $this->assertStringContainsString('color:#123456', $html);
    }
}
