<?php

/**
 * Genera el PDF del acta con la biblioteca TCPDF que ya incluye GLPI (sin dependencias nuevas).
 * El PDF lleva texto real (no imagen), la huella SHA-256 y un código QR de verificación.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use Dropdown;
use TCPDF;

final class PdfRenderer
{
    private const TITULOS = [
        ActaBuilder::TIPO_ENTREGA    => 'ACTA DE ENTREGA DE ACTIVOS TECNOLÓGICOS',
        ActaBuilder::TIPO_DEVOLUCION => 'ACTA DE DEVOLUCIÓN DE ACTIVOS TECNOLÓGICOS',
        ActaBuilder::TIPO_TRASLADO   => 'ACTA DE TRASLADO DE ACTIVOS TECNOLÓGICOS',
    ];

    private const DECLARACIONES = [
        ActaBuilder::TIPO_ENTREGA    => 'Quien recibe declara que recibe los activos relacionados en el estado indicado y que asume su custodia y buen uso conforme a las políticas de la organización.',
        ActaBuilder::TIPO_DEVOLUCION => 'Quien entrega declara que devuelve los activos relacionados en el estado indicado; quien recibe verifica su estado y los reintegra al inventario.',
        ActaBuilder::TIPO_TRASLADO   => 'Los activos relacionados pasan de la custodia de quien entrega a la de quien recibe, en el estado indicado.',
    ];

    /** Especificaciones técnicas por fila en el bloque de cada activo. */
    private const BLOQUES_POR_FILA = 3;

    /**
     * @param array|null $diseno diseño a aplicar (ver Diseno::actual()); null = el configurado en GLPI
     * @param array $opciones
     *   - marca: texto de la marca de agua (borrador o acta sin validez); vacío en el acta firmada
     *   - firmas: ['entrega' => [imagen (JPEG en base64), fecha], 'recibe' => [...]] firmas dibujadas para estampar
     *   - anexo: evidencia de cada firma, lista de [titulo, filas (etiqueta => valor), imagen]
     */
    public static function render(array $d, string $huella, string $url_verificacion, ?array $diseno = null, array $opciones = []): string
    {
        $diseno ??= Diseno::actual();
        $pdf = self::nuevoPdf($d['numero'] . '   ·   SHA-256 ' . substr($huella, 0, 16) . '…', self::pie($diseno, (int) ($d['entidad'] ?? 0)));
        $pdf->marca = (string) ($opciones['marca'] ?? '');
        $firmas = (array) ($opciones['firmas'] ?? []);
        $pdf->SetCreator('GLPI · Actas de entrega');
        $pdf->SetAuthor((string) ($d['entrega']['nombre'] ?? ''));
        $pdf->SetTitle(self::TITULOS[$d['tipo']] . ' ' . $d['numero']);
        $pdf->SetSubject('SHA-256 ' . $huella);
        $pdf->AddPage();
        $pdf->SetFont('dejavusans', '', 10);

        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $entidad = self::organizacion($diseno, (int) $d['entidad']);
        $principal  = $diseno['color_principal'] ?? Diseno::DEFECTOS['color_principal'];
        $encabezado = $diseno['color_encabezado'] ?? Diseno::DEFECTOS['color_encabezado'];

        $th = 'style="background-color:' . $encabezado . ';font-weight:bold;"';
        $sec = fn ($n, $t) => '<p style="font-size:9.5pt;color:' . $principal . ';"><b>' . $n . '. ' . $e($t) . '</b></p>';

        // 1. Personas: nombre, cargo, dependencia y ubicación tal como estaban en GLPI al generar
        $p = fn ($rol, $c) => $e($d[$rol][$c] ?? '') ?: '—';
        $personas = <<<HTML
<table border="0.5" cellpadding="3" style="font-size:8.5pt;">
  <tr {$th}><td width="20%"></td><td width="40%">Entrega</td><td width="40%">Recibe</td></tr>
  <tr><td><b>Nombre</b></td><td>{$p('entrega', 'nombre')}</td><td>{$p('recibe', 'nombre')}</td></tr>
  <tr><td><b>Cargo</b></td><td>{$p('entrega', 'cargo')}</td><td>{$p('recibe', 'cargo')}</td></tr>
  <tr><td><b>Dependencia</b></td><td>{$p('entrega', 'dependencia')}</td><td>{$p('recibe', 'dependencia')}</td></tr>
  <tr><td><b>Ubicación</b></td><td>{$p('entrega', 'ubicacion')}</td><td>{$p('recibe', 'ubicacion')}</td></tr>
</table>
HTML;

        // 2. Activos: una tabla por activo con su identificación y, debajo, otra con sus especificaciones.
        // Sin tablas anidadas: TCPDF 7 (GLPI 12) no respeta el ancho de una tabla dentro de otra.
        $anchos = [5, 13, 17, 20, 16, 16, 13];
        $celda  = fn (int $i, string $v, string $extra = '') => '<td width="' . $anchos[$i] . '%"' . $extra . '>' . $v . '</td>';
        $activos_html = '<table border="0.5" cellpadding="3" style="font-size:8.5pt;"><tr ' . $th . '>'
            . $celda(0, '#', ' align="center"') . $celda(1, 'Tipo') . $celda(2, 'Nombre') . $celda(3, 'Fabricante / modelo')
            . $celda(4, 'N.º de serie') . $celda(5, 'N.º inventario') . $celda(6, 'Estado') . '</tr></table>';
        foreach (array_values($d['activos']) as $i => $a) {
            $modelo = trim(($a['fabricante'] ?? '') . ' ' . ($a['modelo'] ?? ''));
            $activos_html .= '<table border="0.5" cellpadding="3" style="font-size:8.5pt;" nobr="true"><tr>'
                . $celda(0, (string) ($i + 1), ' align="center"')
                . $celda(1, $e($a['tipo_activo'] ?? $a['itemtype']))
                . $celda(2, $e($a['nombre']))
                . $celda(3, $e($modelo))
                . $celda(4, $e($a['serial']))
                . $celda(5, $e($a['otherserial']))
                . $celda(6, $e($a['estado_fisico']))
                . '</tr></table>';
            $det = (array) ActaBuilder::detalle($a['detalle'] ?? []);
            if ($det !== []) {
                $activos_html .= self::bloquesDetalle($det, $principal);
            }
        }

        $acc = trim((string) ($d['accesorios'] ?? '')) !== ''
            ? '<p style="font-size:8.5pt;"><b>Accesorios entregados:</b> ' . nl2br($e($d['accesorios'])) . '</p>' : '';
        $obs = trim((string) $d['observaciones']) !== ''
            ? '<p style="font-size:8.5pt;"><b>Observaciones:</b> ' . nl2br($e($d['observaciones'])) . '</p>' : '';

        // 3. Declaración y, en entregas y traslados, responsabilidades de quien recibe
        $resp = '';
        if ($d['tipo'] !== ActaBuilder::TIPO_DEVOLUCION) {
            $resp = '<p style="font-size:8pt;">Quien recibe se compromete a usar los activos solo para las funciones de su cargo, '
                . 'a conservarlos y restituirlos en buen estado salvo el deterioro natural (Código Sustantivo del Trabajo, art. 58, num. 3) '
                . 'y a informar de inmediato cualquier daño, pérdida o hurto. Un cobro por daño causado con dolo o culpa debe comprobarse '
                . 'escuchando al trabajador, y cualquier descuento de salario requiere su autorización escrita para ese caso o una orden '
                . 'judicial (arts. 59 y 149). Los datos personales se tratan conforme a la Ley 1581 de 2012.</p>';
        }

        $s1 = $sec(1, 'Personas');
        $s2 = $sec(2, 'Activos (datos de GLPI al momento del acta)');
        $s3 = $sec(3, 'Declaración');
        $cabecera = self::cabecera(
            $diseno,
            $entidad,
            '<b style="font-size:12pt;">' . $e(self::TITULOS[$d['tipo']]) . '</b>',
            '<b style="font-size:12pt;">' . $e($d['numero']) . '</b><br/><span style="font-size:9pt;">Fecha: ' . $e($d['fecha']) . '</span>'
        );
        $sin_validez = str_contains($pdf->marca, 'SIN VALIDEZ');
        $aviso = $pdf->marca !== ''
            ? '<p style="font-size:8.5pt;color:#B42318;background-color:#FEF3F2;"><b>' . $e($pdf->marca) . '.</b> '
                . ($sin_validez
                    ? 'Esta acta no tiene validez y no puede firmarse. Si corresponde, TI debe generar una nueva.'
                    : 'Documento para revisión: el acta solo tiene validez cuando la firman electrónicamente las dos partes.')
                . '</p>'
            : '';
        $firma_de = fn (string $parte) => self::celdaFirma($parte, $d[$parte] ?? [], $firmas[$parte] ?? null);
        $html = <<<HTML
{$cabecera}
{$aviso}
{$s1}
{$personas}
{$s2}
{$activos_html}
{$acc}
{$obs}
{$s3}
<p style="font-size:8.5pt;">{$e(self::DECLARACIONES[$d['tipo']])}</p>
{$resp}
<p></p>
<table cellpadding="1" style="font-size:8.5pt;"><tr>
  <td width="45%" align="center">{$firma_de('entrega')}</td>
  <td width="10%"></td>
  <td width="45%" align="center">{$firma_de('recibe')}</td>
</tr></table>
HTML;
        $pdf->writeHTML($html, true, false, true, false, '');

        // Bloque de integridad con QR
        // Solo pasa a otra hoja si el recuadro (34 mm) no cabe antes del margen inferior
        $pdf->Ln(4);
        if ($pdf->GetY() + 36 > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
            $pdf->AddPage();
        }
        $y = $pdf->GetY();
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->RoundedRect(18, $y, $pdf->getPageWidth() - 36, 34, 2);
        $pdf->write2DBarcode($url_verificacion, 'QRCODE,M', 21, $y + 2, 30, 30, ['border' => false, 'padding' => 0], 'N');
        $pdf->SetXY(55, $y + 3);
        $pdf->SetFont('dejavusans', 'B', 8.5);
        $pdf->Cell(0, 4, 'Verificación de integridad', 0, 1);
        $pdf->SetX(55);
        $pdf->SetFont('dejavusansmono', '', 7.5);
        $pdf->MultiCell($pdf->getPageWidth() - 76, 4, 'SHA-256: ' . $huella, 0, 'L');
        $pdf->SetX(55);
        $pdf->SetFont('dejavusans', '', 7.5);
        $pdf->MultiCell(
            $pdf->getPageWidth() - 76,
            4,
            'Escanee el código o consulte el número del acta en GLPI para comprobar que este documento no fue alterado. '
            . 'La huella prueba la integridad del contenido; no reemplaza una firma digital certificada (Ley 527 de 1999).',
            0,
            'L'
        );

        // Anexo: evidencia de cada firma electrónica (reemplaza las constancias separadas)
        $anexo = (array) ($opciones['anexo'] ?? []);
        if ($anexo !== []) {
            $pdf->AddPage();
            $fondo = 'style="background-color:' . ($diseno['color_encabezado'] ?? Diseno::DEFECTOS['color_encabezado']) . ';"';
            $html = '<p style="font-size:11pt;color:' . $principal . ';"><b>Anexo · Evidencia de las firmas electrónicas</b></p>'
                . '<p style="font-size:8pt;">Cada persona revisó el acta ' . $e($d['numero']) . ' en GLPI con su cuenta autenticada, leyó el texto de '
                . 'aceptación y firmó dibujando su firma. La evidencia de cada firma quedó sellada con SHA-256 y se relaciona con el acta por su huella. '
                . 'Es una firma electrónica (Ley 527 de 1999 y Decreto 2364 de 2012); no es una firma digital con certificado.</p>';
            foreach ($anexo as $bloque) {
                $filas = '';
                foreach ((array) $bloque['filas'] as $k => $v) {
                    $filas .= '<tr><td width="30%" ' . $fondo . '><b>' . $e($k) . '</b></td><td width="70%">' . $e($v) . '</td></tr>';
                }
                $html .= '<p style="font-size:9.5pt;color:' . $principal . ';"><b>' . $e($bloque['titulo']) . '</b></p>'
                    . '<table border="0.5" cellpadding="3" style="font-size:7.5pt;" nobr="true">' . $filas . '</table>';
            }
            $pdf->writeHTML($html, true, false, true, false, '');
        }

        return $pdf->Output('', 'S');
    }

    /** Alto del espacio de la firma dibujada, igual en las dos columnas para que las líneas queden alineadas. */
    private const ALTO_FIRMA = 16.0;
    /** PNG blanco de 1 × 1 px para reservar espacio. */
    private const PNG_VACIO = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4XmP4//8/AAX+Av70KtMJAAAAAElFTkSuQmCC';

    /** Celda de firma: firma dibujada (si la hay) sobre la línea, parte, nombre, cargo y fecha de la firma. */
    private static function celdaFirma(string $parte, array $persona, ?array $firma): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $espacio = fn (float $alto) => $alto > 0.5
            ? sprintf('<img src="@%s" width="1mm" height="%smm"/>', self::PNG_VACIO, number_format($alto, 1, '.', '')) : '';
        $img = '';
        $bin = $firma !== null ? (string) base64_decode((string) ($firma['imagen'] ?? ''), true) : '';
        if ($bin !== '' && ($dim = @getimagesizefromstring($bin)) !== false) {
            // Máximo 55 mm de ancho y ALTO_FIRMA de alto, conservando la proporción
            $alto  = self::ALTO_FIRMA;
            $ancho = $alto * $dim[0] / max(1, $dim[1]);
            if ($ancho > 55) {
                $ancho = 55.0;
                $alto  = $ancho * $dim[1] / max(1, $dim[0]);
            }
            // Si la firma queda más baja, se completa el alto para que la línea no se desplace
            $img = $espacio(self::ALTO_FIRMA - $alto)
                . sprintf('<img src="@%s" width="%smm" height="%smm"/>', base64_encode($bin), number_format($ancho, 1, '.', ''), number_format($alto, 1, '.', ''));
        } else {
            $img = $espacio(self::ALTO_FIRMA);
        }
        $fecha = $firma !== null && ($firma['fecha'] ?? '') !== ''
            ? '<br/><span style="font-size:7pt;color:#2F7D32;">Firmado electrónicamente el ' . $e($firma['fecha']) . '</span>' : '';
        return $img . '<br/>______________________________<br/><b>' . ($parte === 'entrega' ? 'Entrega' : 'Recibe') . '</b><br/>'
            . ($e($persona['nombre'] ?? '') ?: '—') . '<br/><span style="color:#555555;">' . $e($persona['cargo'] ?? '') . '</span>' . $fecha;
    }

    /** PDF carta con márgenes, pie de control y, si se configuró, el texto del pie de la organización. */
    public static function nuevoPdf(string $control, string $pie_org = ''): TCPDF
    {
        $pdf = new class ('P', 'mm', 'LETTER', true, 'UTF-8') extends TCPDF {
            public string $pie = '';
            public string $pie_org = '';
            public string $marca = '';
            public function Header(): void
            {
                // Marca de agua diagonal (borrador o acta sin validez), debajo del contenido
                if ($this->marca === '') {
                    return;
                }
                // «BORRADOR · PENDIENTE DE FIRMA» → palabra grande y el resto debajo, más pequeño
                [$grande, $resto] = array_pad(array_map('trim', explode('·', $this->marca, 2)), 2, '');
                $cx = $this->getPageWidth() / 2;
                $cy = $this->getPageHeight() / 2;
                $this->SetTextColor(225, 80, 80);
                $this->SetAlpha(0.14);
                $this->StartTransform();
                $this->Rotate(35, $cx, $cy);
                $this->SetFont('dejavusans', 'B', 64);
                $this->SetXY(0, $cy - 16);
                $this->Cell($this->getPageWidth(), 22, $grande, 0, 0, 'C', false, '', 0, false, 'T', 'M');
                if ($resto !== '') {
                    $this->SetFont('dejavusans', 'B', 22);
                    $this->SetXY(0, $cy + 7);
                    $this->Cell($this->getPageWidth(), 10, $resto, 0, 0, 'C', false, '', 0, false, 'T', 'M');
                }
                $this->StopTransform();
                $this->SetAlpha(1);
                $this->SetTextColor(0, 0, 0);
            }
            public function Footer(): void
            {
                $this->SetTextColor(110, 110, 110);
                if ($this->pie_org !== '') {
                    $this->SetY(-16);
                    $this->SetFont('dejavusans', '', 7);
                    $this->Cell(0, 4, $this->pie_org, 0, 0, 'C');
                }
                $this->SetY(-12);
                $this->SetFont('dejavusans', '', 7);
                $this->Cell(0, 5, $this->pie . '   ·   Página ' . $this->getAliasNumPage() . ' de ' . $this->getAliasNbPages(), 0, 0, 'C');
            }
        };
        $pdf->pie     = $control;
        $pdf->pie_org = $pie_org;
        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, $pie_org !== '' ? 22 : 18);
        return $pdf;
    }

    /** Texto del pie configurado o, si está vacío, la identificación de la entidad (NIT, dirección y teléfono). */
    public static function pie(array $diseno, int $entidad): string
    {
        $pie = trim((string) ($diseno['pie'] ?? ''));
        if ($pie !== '' || !class_exists(\Entity::class)) {
            return $pie;
        }
        return Acta::pieEntidad($entidad);
    }

    /**
     * Nombre de la organización para el encabezado: el configurado; si está vacío, el de Microsoft 365
     * (con Entra ID activo); si no, el de la entidad de GLPI.
     */
    public static function organizacion(array $diseno, int $entidad): string
    {
        $org = trim((string) ($diseno['organizacion'] ?? ''));
        if ($org !== '' || !class_exists(Dropdown::class)) {
            return $org;
        }
        $org = Entra::organizacion();
        if ($org !== '') {
            return $org;
        }
        return (string) Dropdown::getDropdownName('glpi_entities', $entidad);
    }

    /**
     * Encabezado del documento: logo (si hay), organización y título a la izquierda,
     * datos de control a la derecha y una línea del color principal debajo.
     */
    public static function cabecera(array $diseno, string $organizacion, string $titulo_html, string $derecha_html): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $principal = $diseno['color_principal'] ?? Diseno::DEFECTOS['color_principal'];
        $logo = (string) ($diseno['logo'] ?? '');
        $org = $organizacion !== '' ? '<span style="font-size:9pt;color:#555555;">' . $e($organizacion) . '</span><br/>' : '';

        $celda_logo = '';
        $ancho_titulo = 65;
        if ($logo !== '' && is_file($logo) && ($dim = @getimagesize($logo)) !== false) {
            // Máximo 16 mm de alto y 45 mm de ancho, conservando la proporción
            $alto  = 16.0;
            $ancho = $alto * $dim[0] / max(1, $dim[1]);
            if ($ancho > 45) {
                $ancho = 45.0;
                $alto  = $ancho * $dim[1] / max(1, $dim[0]);
            }
            $pct = (int) ceil(($ancho + 4) / 179.9 * 100);
            // Imagen en línea (@ + base64): TCPDF 7 (GLPI 12) solo lee archivos de carpetas permitidas
            $celda_logo = sprintf(
                '<td width="%d%%"><img src="@%s" width="%smm" height="%smm"/></td>',
                $pct,
                base64_encode((string) file_get_contents($logo)),
                number_format($ancho, 1, '.', ''),
                number_format($alto, 1, '.', '')
            );
            $ancho_titulo -= $pct;
        }

        return '<table cellpadding="2"><tr>' . $celda_logo
            . '<td width="' . $ancho_titulo . '%">' . $org . $titulo_html . '</td>'
            . '<td width="35%" align="right">' . $derecha_html . '</td>'
            . '</tr></table>'
            . '<table cellpadding="0"><tr><td style="border-bottom:1.2px solid ' . $principal . ';font-size:2pt;">&nbsp;</td></tr></table>';
    }

    /**
     * Especificaciones técnicas en bloques uniformes: cada dato con su título arriba y su valor
     * debajo, en una cuadrícula de BLOQUES_POR_FILA columnas.
     */
    public static function bloquesDetalle(array $det, string $principal): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $ancho = number_format(95 / self::BLOQUES_POR_FILA, 2, '.', '');
        $celdas = [];
        foreach ($det as $clave => $valor) {
            $celdas[] = '<td width="' . $ancho . '%" style="border:0.3px solid #CCCCCC;">'
                . '<span style="font-size:6.5pt;color:' . $principal . ';"><b>' . $e(ActaBuilder::DETALLE[$clave] ?? $clave) . '</b></span><br/>'
                . '<span style="font-size:7.5pt;color:#222222;">' . $e($valor) . '</span></td>';
        }
        while (count($celdas) % self::BLOQUES_POR_FILA !== 0) {
            $celdas[] = '<td width="' . $ancho . '%"></td>';
        }
        $filas = '';
        foreach (array_chunk($celdas, self::BLOQUES_POR_FILA) as $fila) {
            // Primera columna vacía: sangría bajo la columna «#» de la tabla de activos
            $filas .= '<tr nobr="true"><td width="5%"></td>' . implode('', $fila) . '</tr>';
        }
        return '<table cellpadding="2.5" cellspacing="1.5">' . $filas . '</table>';
    }
}
