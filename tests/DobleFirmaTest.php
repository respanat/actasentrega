<?php

/**
 * Pruebas de la doble firma (v1.2.0): quién firma en segundo lugar, en qué orden y cuándo queda completa.
 */

namespace GlpiPlugin\Actasentrega\Tests;

use GlpiPlugin\Actasentrega\Firma;
use GlpiPlugin\Actasentrega\TextoLegal;
use PHPUnit\Framework\TestCase;

final class DobleFirmaTest extends TestCase
{
    private const ENTREGA = ['tipo' => 'entrega', 'estado' => 'generada', 'users_id_entrega' => 3, 'users_id_recibe' => 12];

    public function testContraparteEsQuienEntregaEnEntregaYTraslado(): void
    {
        $this->assertSame(3, Firma::contraparteId(self::ENTREGA));
        $this->assertSame(3, Firma::contraparteId(['tipo' => 'traslado'] + self::ENTREGA));
    }

    public function testContraparteEsTiQueRecibeEnDevolucion(): void
    {
        $this->assertSame(3, Firma::contraparteId(['tipo' => 'devolucion', 'users_id_entrega' => 12, 'users_id_recibe' => 3]));
    }

    public function testSinContraparteBastaUnaFirma(): void
    {
        $this->assertSame(0, Firma::contraparteId(['users_id_entrega' => 0] + self::ENTREGA));
        $this->assertSame(0, Firma::contraparteId(['users_id_entrega' => 12] + self::ENTREGA));
        $this->assertSame([Firma::ROL_USUARIO], Firma::rolesRequeridos(['users_id_entrega' => 12] + self::ENTREGA));
    }

    public function testOrdenPrimeroUsuarioLuegoContraparte(): void
    {
        $this->assertSame(Firma::ROL_USUARIO, Firma::rolPendiente(self::ENTREGA, []));
        $usuario = ['decision' => Firma::ACEPTADA, 'users_id' => 12];
        $this->assertSame(Firma::ROL_CONTRAPARTE, Firma::rolPendiente(self::ENTREGA, [Firma::ROL_USUARIO => $usuario]));
        $this->assertNull(Firma::rolPendiente(self::ENTREGA, [
            Firma::ROL_USUARIO     => $usuario,
            Firma::ROL_CONTRAPARTE => ['decision' => Firma::ACEPTADA, 'users_id' => 3],
        ]));
    }

    public function testUnRechazoCierraLaFirma(): void
    {
        $this->assertNull(Firma::rolPendiente(self::ENTREGA, [Firma::ROL_USUARIO => ['decision' => Firma::RECHAZADA]]));
        $this->assertNull(Firma::rolPendiente(self::ENTREGA, [
            Firma::ROL_USUARIO     => ['decision' => Firma::ACEPTADA],
            Firma::ROL_CONTRAPARTE => ['decision' => Firma::RECHAZADA],
        ]));
    }

    public function testActaNoPendienteNoEsperaFirmas(): void
    {
        $this->assertNull(Firma::rolPendiente(['estado' => 'firmada'] + self::ENTREGA, []));
        $this->assertNull(Firma::rolPendiente(['estado' => 'anulada'] + self::ENTREGA, []));
    }

    public function testParteQueFirmaCadaRol(): void
    {
        $this->assertSame('recibe', Firma::parteDeRol('entrega', Firma::ROL_USUARIO));
        $this->assertSame('entrega', Firma::parteDeRol('entrega', Firma::ROL_CONTRAPARTE));
        $this->assertSame('recibe', Firma::parteDeRol('traslado', Firma::ROL_USUARIO));
        $this->assertSame('entrega', Firma::parteDeRol('devolucion', Firma::ROL_USUARIO));
        $this->assertSame('recibe', Firma::parteDeRol('devolucion', Firma::ROL_CONTRAPARTE));
    }

    public function testTextoDeLaContraparte(): void
    {
        $entrega = TextoLegal::textoPlano(TextoLegal::paraContraparte('entrega', 'Ana Pérez'));
        $this->assertStringContainsString('entregó a Ana Pérez', $entrega);
        $this->assertStringContainsString('Ley 527 de 1999', $entrega);
        $this->assertFalse(str_contains($entrega, 'Asume su custodia'));

        $dev = TextoLegal::textoPlano(TextoLegal::paraContraparte('devolucion', 'Ana Pérez'));
        $this->assertStringContainsString('recibió de Ana Pérez', $dev);
        $this->assertStringContainsString('reintegran al inventario', $dev);
    }
}
