<?php

/**
 * Pruebas de la firma dibujada: validación de la imagen y del trazo, y su sello en la evidencia.
 */

namespace GlpiPlugin\Actasentrega\Tests;

use GlpiPlugin\Actasentrega\Firma;
use GlpiPlugin\Actasentrega\FirmaDibujada;
use PHPUnit\Framework\TestCase;

final class FirmaDibujadaTest extends TestCase
{
    private function jpeg(int $w = 600, int $h = 200): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imageline($im, 20, 150, 580, 40, imagecolorallocate($im, 10, 30, 60));
        ob_start();
        imagejpeg($im, null, 90);
        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function trazo(int $n = 30): string
    {
        $t = [];
        for ($i = 0; $i < $n; $i++) {
            $t[] = [10 + $i * 5.123, 100 - $i, $i * 16];
        }
        return json_encode([$t]);
    }

    public function testAceptaFirmaValida(): void
    {
        $r = FirmaDibujada::validar($this->jpeg(), $this->trazo());
        $this->assertIsArray($r);
        $this->assertSame(30, $r['puntos']);
        $this->assertSame(1, $r['trazos']);
        $this->assertStringStartsWith('/9j/', $r['imagen']);
    }

    public function testRechazaFirmaVacia(): void
    {
        $this->assertIsString(FirmaDibujada::validar('', ''));
        $this->assertIsString(FirmaDibujada::validar($this->jpeg(), '[]'));
    }

    public function testRechazaFirmaDemasiadoCorta(): void
    {
        $this->assertStringContainsString('corta', (string) FirmaDibujada::validar($this->jpeg(), $this->trazo(5)));
    }

    public function testRechazaPngOImagenFalsa(): void
    {
        $this->assertIsString(FirmaDibujada::validar('data:image/png;base64,' . base64_encode('x'), $this->trazo()));
        $this->assertIsString(FirmaDibujada::validar('data:image/jpeg;base64,' . base64_encode(str_repeat('A', 500)), $this->trazo()));
    }

    public function testRechazaTrazoMalFormado(): void
    {
        $this->assertIsString(FirmaDibujada::validar($this->jpeg(), json_encode([[[1, 2]]])));
        $this->assertIsString(FirmaDibujada::validar($this->jpeg(), json_encode([[['a', 2, 3]]])));
    }

    private function firmaConDibujo(): array
    {
        $d = FirmaDibujada::validar($this->jpeg(), $this->trazo());
        $texto = 'texto';
        $ev = ['decision' => 'aceptada', 'usuario_id' => 12, 'ip' => '10.0.0.5', 'huella_acta' => str_repeat('a', 64),
            'firma_imagen_sha256' => hash('sha256', base64_decode($d['imagen'])), 'firma_trazo_sha256' => hash('sha256', $d['trazo'])];
        return [
            'users_id' => 12, 'decision' => 'aceptada', 'ip' => '10.0.0.5', 'huella_acta' => str_repeat('a', 64),
            'texto_aceptado' => $texto, 'texto_sha256' => hash('sha256', $texto),
            'evidencia' => Firma::json($ev), 'evidencia_sha256' => hash('sha256', Firma::json($ev)),
            'firma_imagen' => $d['imagen'], 'firma_trazo' => $d['trazo'],
        ];
    }

    public function testDibujoSelladoEsIntegro(): void
    {
        $this->assertTrue(Firma::evidenciaIntegra($this->firmaConDibujo()));
    }

    public function testDetectaImagenDeFirmaReemplazada(): void
    {
        $f = $this->firmaConDibujo();
        $f['firma_imagen'] = substr($this->jpeg(400, 150), strlen('data:image/jpeg;base64,'));
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }

    public function testDetectaTrazoAlterado(): void
    {
        $f = $this->firmaConDibujo();
        $f['firma_trazo'] = $this->trazo(31);
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }

    public function testDetectaDibujoAgregadoAUnaFirmaSinDibujo(): void
    {
        $f = $this->firmaConDibujo();
        $ev = json_decode($f['evidencia'], true);
        unset($ev['firma_imagen_sha256'], $ev['firma_trazo_sha256']);
        $f['evidencia'] = Firma::json($ev);
        $f['evidencia_sha256'] = hash('sha256', $f['evidencia']);
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }
}
