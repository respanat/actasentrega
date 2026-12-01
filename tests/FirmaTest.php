<?php

/**
 * Pruebas de la firma electrónica que no requieren GLPI: quién firma, texto legal y sello de la evidencia.
 */

namespace GlpiPlugin\Actasentrega\Tests;

use GlpiPlugin\Actasentrega\Firma;
use GlpiPlugin\Actasentrega\TextoLegal;
use PHPUnit\Framework\TestCase;

final class FirmaTest extends TestCase
{
    public function testFirmaQuienRecibeEnEntregaYTraslado(): void
    {
        $f = ['users_id_entrega' => 3, 'users_id_recibe' => 12];
        $this->assertSame(12, Firma::firmanteId($f + ['tipo' => 'entrega']));
        $this->assertSame(12, Firma::firmanteId($f + ['tipo' => 'traslado']));
    }

    public function testFirmaQuienDevuelveEnDevolucion(): void
    {
        $this->assertSame(12, Firma::firmanteId(['tipo' => 'devolucion', 'users_id_entrega' => 12, 'users_id_recibe' => 3]));
    }

    public function testTextoLegalCitaNormasYProtegeElSalario(): void
    {
        $plano = TextoLegal::textoPlano(TextoLegal::para('entrega'));
        $this->assertStringContainsString('Ley 527 de 1999', $plano);
        $this->assertStringContainsString('Decreto 2364 de 2012', $plano);
        $this->assertStringContainsString('art. 58, num. 3', $plano);
        $this->assertStringContainsString('arts. 59 y 149', $plano);
        $this->assertStringContainsString('Ley 1581 de 2012', $plano);
        $this->assertStringContainsString('Versión ' . TextoLegal::VERSION, $plano);
    }

    public function testTextoDeDevolucionNoAsumeCustodia(): void
    {
        $plano = TextoLegal::textoPlano(TextoLegal::para('devolucion'));
        $this->assertStringContainsString('devolvió', $plano);
        $this->assertFalse(str_contains($plano, 'Asume su custodia'));
    }

    public function testTrasladoNombraAlCustodioAnterior(): void
    {
        $this->assertStringContainsString('custodia de Ana Pérez', TextoLegal::textoPlano(TextoLegal::para('traslado', 'Ana Pérez')));
    }

    public function testJsonCanonicoNoDependeDelOrden(): void
    {
        $this->assertSame(Firma::json(['b' => 1, 'a' => 'ñ']), Firma::json(['a' => 'ñ', 'b' => 1]));
        $this->assertSame('{"a":"ñ","b":1}', Firma::json(['b' => 1, 'a' => 'ñ']));
    }

    private function firma(): array
    {
        $texto = TextoLegal::textoPlano(TextoLegal::para('entrega'));
        $ev = ['acta' => 'AE-2026-000001', 'decision' => 'aceptada', 'usuario_id' => 12, 'ip' => '10.0.0.5',
            'huella_acta' => str_repeat('a', 64), 'texto_sha256' => hash('sha256', $texto)];
        return [
            'users_id' => 12, 'decision' => 'aceptada', 'ip' => '10.0.0.5', 'huella_acta' => str_repeat('a', 64),
            'texto_aceptado' => $texto, 'texto_sha256' => hash('sha256', $texto),
            'evidencia' => Firma::json($ev), 'evidencia_sha256' => hash('sha256', Firma::json($ev)),
        ];
    }

    public function testEvidenciaIntegraSeVerifica(): void
    {
        $this->assertTrue(Firma::evidenciaIntegra($this->firma()));
    }

    public function testDetectaIpAlteradaEnLaTabla(): void
    {
        $f = $this->firma();
        $f['ip'] = '200.1.1.1';
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }

    public function testDetectaTextoAceptadoAlterado(): void
    {
        $f = $this->firma();
        $f['texto_aceptado'] .= ' (cláusula agregada después)';
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }

    public function testDetectaEvidenciaReescrita(): void
    {
        $f = $this->firma();
        $f['evidencia'] = str_replace('10.0.0.5', '10.0.0.9', $f['evidencia']);
        $this->assertFalse(Firma::evidenciaIntegra($f));
    }
}
