<?php

/**
 * Texto de aceptación que el usuario ve antes de confirmar la firma electrónica.
 *
 * El texto lleva versión: la firma guarda la versión, el texto completo y su SHA-256,
 * así que siempre se puede demostrar qué aceptó cada persona aunque el texto cambie después.
 * Al modificar cualquier frase, suba VERSION.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class TextoLegal
{
    public const VERSION = '2026-12-04';

    /**
     * @return array{titulo: string, intro: string, puntos: string[], cierre: string}
     */
    public static function para(string $tipo, string $anterior = ''): array
    {
        $firma = 'Firma electrónicamente esta acta con su cuenta corporativa, autenticada en GLPI, y con la firma que dibuja en pantalla. Es una firma electrónica '
            . '(no una firma digital con certificado) y tiene la misma validez y efectos jurídicos que su firma manuscrita '
            . '(Ley 527 de 1999, art. 7, y Decreto 2364 de 2012, compilado en el Decreto 1074 de 2015).';

        $evidencia = 'Acepta que se registren como evidencia de esta firma la fecha y hora, la dirección IP, el navegador, '
            . 'el método de autenticación, su firma dibujada con su trazo y la huella SHA-256 del acta. Estos datos se tratan conforme a la Ley 1581 de 2012 '
            . 'y solo para acreditar la firma.';

        $desacuerdo = 'Si algo no coincide con lo que recibió o entregó (un activo, un número de serie, un accesorio o el estado), '
            . 'no firme: pulse «No estoy de acuerdo» e indique el motivo. TI revisará y generará una nueva acta.';

        if ($tipo === ActaBuilder::TIPO_DEVOLUCION) {
            $puntos = [
                $firma,
                'Declara que leyó el acta completa y que devolvió a TI los activos relacionados, con los accesorios indicados '
                    . 'y en el estado físico descrito, que es el que TI constató al recibirlos.',
                'Entiende que, con esta devolución, deja de tener bajo su custodia los activos relacionados desde la fecha del acta.',
                $evidencia,
                $desacuerdo,
            ];
        } else {
            $origen = $tipo === ActaBuilder::TIPO_TRASLADO && $anterior !== ''
                ? sprintf(' que estaban bajo la custodia de %s', $anterior) : '';
            $puntos = [
                $firma,
                'Declara que leyó el acta completa y que recibió los activos relacionados' . $origen
                    . ', con los accesorios indicados y en el estado físico descrito.',
                'Asume su custodia desde este momento: los usará solo para las funciones de su cargo y conforme a las políticas '
                    . 'de la organización, los conservará y restituirá en buen estado salvo el deterioro natural (Código Sustantivo '
                    . 'del Trabajo, art. 58, num. 3) e informará de inmediato a TI cualquier daño, pérdida o hurto.',
                'Entiende que la responsabilidad por un daño o una pérdida causados con dolo o culpa solo se establece después de '
                    . 'escucharlo, y que ningún descuento de su salario procede sin su autorización escrita para ese caso o una orden '
                    . 'judicial (Código Sustantivo del Trabajo, arts. 59 y 149). Firmar esta acta no es esa autorización.',
                $evidencia,
                $desacuerdo,
            ];
        }

        return [
            'titulo' => 'Antes de firmar, lea con atención',
            'intro'  => 'Al pulsar «Confirmar firma» usted:',
            'puntos' => $puntos,
            'cierre' => 'He leído y entiendo lo anterior, y firmo el acta.',
        ];
    }

    /** Texto plano exacto que se guarda con la firma y del que se calcula la huella. */
    public static function textoPlano(array $t): string
    {
        $lineas = [$t['titulo'], $t['intro']];
        foreach ($t['puntos'] as $i => $p) {
            $lineas[] = ($i + 1) . '. ' . $p;
        }
        $lineas[] = $t['cierre'];
        return 'Versión ' . self::VERSION . "\n" . implode("\n", $lineas);
    }
}
