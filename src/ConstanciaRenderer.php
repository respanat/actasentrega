<?php

/**
 * Constancia de firma electrónica: PDF de una página con la evidencia de la firma
 * (quién, cuándo, desde dónde, cómo y qué aceptó), al estilo del «registro de auditoría»
 * de los servicios de firma comerciales. El PDF original del acta no se modifica: su huella
 * sigue siendo la misma y la constancia la cita.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use TCPDF;

final class ConstanciaRenderer
{
    public static function render(Acta $acta, array $firma, ?array $diseno = null): string
    {
        $ev = json_decode((string) $firma['evidencia'], true) ?: [];

        $diseno ??= Diseno::actual();
        $numero = (string) $acta->fields['numero'];
        $pdf = PdfRenderer::nuevoPdf(
            'Constancia de firma · ' . $numero . '   ·   Sello ' . substr((string) $firma['evidencia_sha256'], 0, 16) . '…',
            (string) ($diseno['pie'] ?? '')
        );
        $pdf->SetCreator('GLPI · Actas de entrega');
        $pdf->SetTitle('Constancia de firma electrónica ' . $numero);
        $pdf->SetSubject('Sello SHA-256 ' . $firma['evidencia_sha256']);
        $pdf->AddPage();
        $pdf->SetFont('dejavusans', '', 9);

        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $mono = fn ($s) => '<span style="font-family:dejavusansmono;font-size:7.5pt;">' . $e($s) . '</span>';
        $tipos = Acta::getTipos();
        $entidad = PdfRenderer::organizacion($diseno, (int) $acta->fields['entities_id']);
        $principal = $diseno['color_principal'] ?? Diseno::DEFECTOS['color_principal'];
        $fondo = 'style="background-color:' . ($diseno['color_encabezado'] ?? Diseno::DEFECTOS['color_encabezado']) . ';"';

        $filas = [
            'Acta'                    => $numero . ' — ' . ($tipos[$acta->fields['tipo']] ?? $acta->fields['tipo']),
            'Generada el'             => (string) $acta->fields['fecha_generacion'],
            'Firmante'                => ($ev['usuario_nombre'] ?? '') . ' (' . ($ev['usuario_login'] ?? '') . ')',
            'Firma como'              => self::parte((string) $acta->fields['tipo'], (string) ($firma['rol'] ?? Firma::ROL_USUARIO)),
            'Correo'                  => $ev['usuario_correo'] ?? '',
            'Fecha y hora de la firma' => ($ev['fecha_local'] ?? '') . '   ·   ' . ($ev['fecha_iso'] ?? ''),
            'Método de autenticación' => $ev['metodo_autenticacion'] ?? '',
            'Dirección IP'            => trim(($ev['ip'] ?? '') . (($ev['ip_reenviada'] ?? '') !== '' ? '   ·   reenviada por proxy: ' . $ev['ip_reenviada'] : '')),
            'Navegador'               => $ev['navegador'] ?? '',
            'Cómo se firmó'           => ($ev['canal'] ?? '') === Firma::CANAL_QR
                ? 'En persona: el firmante escaneó el código QR con su teléfono'
                : 'Enlace recibido por correo o desde «Mis actas»',
        ];
        if (isset($ev['firma_puntos'])) {
            $filas['Firma dibujada'] = sprintf('%d trazos, %d puntos registrados', $ev['firma_trazos'] ?? 0, $ev['firma_puntos']);
        }
        $tabla = '';
        foreach ($filas as $k => $v) {
            $tabla .= '<tr><td width="30%" ' . $fondo . '><b>' . $e($k) . '</b></td><td width="70%">' . $e($v) . '</td></tr>';
        }
        $huellas = '<tr><td width="30%" ' . $fondo . '><b>Huella del acta (SHA-256)</b></td><td width="70%">' . $mono($firma['huella_acta']) . '</td></tr>'
            . '<tr><td width="30%" ' . $fondo . '><b>Huella del PDF del acta</b></td><td width="70%">' . $mono($firma['huella_pdf']) . '</td></tr>'
            . '<tr><td width="30%" ' . $fondo . '><b>Texto aceptado</b></td><td width="70%">Versión ' . $e($firma['texto_version']) . '<br/>' . $mono($firma['texto_sha256']) . '</td></tr>'
            . (isset($ev['firma_imagen_sha256'])
                ? '<tr><td width="30%" ' . $fondo . '><b>Firma dibujada (imagen y trazo)</b></td><td width="70%">'
                    . $mono($ev['firma_imagen_sha256']) . '<br/>' . $mono($ev['firma_trazo_sha256'] ?? '') . '</td></tr>'
                : '')
            . '<tr><td width="30%" ' . $fondo . '><b>Sello de la evidencia</b></td><td width="70%">' . $mono($firma['evidencia_sha256']) . '</td></tr>';

        $texto = nl2br($e($firma['texto_aceptado']));

        $cabecera = PdfRenderer::cabecera(
            $diseno,
            $entidad,
            '<b style="font-size:12pt;">CONSTANCIA DE FIRMA ELECTRÓNICA</b>',
            '<b style="font-size:12pt;">' . $e($numero) . '</b><br/><span style="font-size:9pt;color:#2fb344;"><b>FIRMADA</b></span>'
        );
        $html = <<<HTML
{$cabecera}
<p style="font-size:8.5pt;">El usuario identificado abajo revisó el acta {$e($numero)} en GLPI con su cuenta autenticada, leyó el texto de aceptación
y confirmó su firma. Esta constancia complementa el PDF del acta, que no se modifica: ambos se relacionan por la huella SHA-256.</p>
<p style="font-size:9.5pt;color:{$principal};"><b>1. Firma</b></p>
<table border="0.5" cellpadding="3" style="font-size:8.5pt;">{$tabla}</table>
<!--FIRMA-->
<p style="font-size:9.5pt;color:{$principal};"><b>2. Integridad</b></p>
<table border="0.5" cellpadding="3" style="font-size:8.5pt;">{$huellas}</table>
<p style="font-size:9.5pt;color:{$principal};"><b>3. Texto aceptado por el firmante</b></p>
<p style="font-size:8pt;color:#333333;">{$texto}</p>
HTML;
        [$parte1, $parte2] = explode('<!--FIRMA-->', $html, 2);
        $pdf->writeHTML($parte1, true, false, true, false, '');

        // Firma dibujada por el usuario
        $imagen = (string) ($firma['firma_imagen'] ?? '');
        if ($imagen !== '') {
            $bin = (string) base64_decode($imagen);
            $dim = @getimagesizefromstring($bin);
            if ($dim !== false) {
                $ancho = 70;
                $alto  = min(35, $ancho * $dim[1] / max(1, $dim[0]));
                if ($pdf->GetY() + $alto + 12 > $pdf->getPageHeight() - 18) {
                    $pdf->AddPage();
                }
                $y = $pdf->GetY() + 2;
                $pdf->Image('@' . $bin, 18, $y, $ancho, $alto, 'JPG');
                $pdf->SetDrawColor(120, 120, 120);
                $pdf->Line(18, $y + $alto + 1, 18 + $ancho, $y + $alto + 1);
                $pdf->SetXY(18, $y + $alto + 2);
                $pdf->SetFont('dejavusans', '', 7.5);
                $pdf->Cell($ancho, 4, (string) ($ev['usuario_nombre'] ?? ''), 0, 1, 'C');
                $pdf->Ln(2);
            }
        }

        $pdf->writeHTML($parte2, true, false, true, false, '');

        $pdf->Ln(4);
        if ($pdf->GetY() > $pdf->getPageHeight() - 50) {
            $pdf->AddPage();
        }
        $y = $pdf->GetY();
        $url = Acta::urlVerificacion($numero, (string) $acta->fields['huella_sha256']);
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->RoundedRect(18, $y, $pdf->getPageWidth() - 36, 30, 2);
        $pdf->write2DBarcode($url, 'QRCODE,M', 21, $y + 2, 26, 26, ['border' => false, 'padding' => 0], 'N');
        $pdf->SetXY(51, $y + 3);
        $pdf->SetFont('dejavusans', 'B', 8.5);
        $pdf->Cell(0, 4, 'Verificación', 0, 1);
        $pdf->SetX(51);
        $pdf->SetFont('dejavusans', '', 7.5);
        $pdf->MultiCell(
            $pdf->getPageWidth() - 72,
            4,
            'El código abre la página pública de verificación del acta, que muestra si está íntegra y cuándo se firmó. '
            . 'Esta es una firma electrónica (Ley 527 de 1999 y Decreto 2364 de 2012); no es una firma digital con certificado.',
            0,
            'L'
        );

        return $pdf->Output('', 'S');
    }

    /** Parte del acta que firma: «Recibe» o «Entrega», con el orden de la firma. */
    public static function parte(string $tipo, string $rol): string
    {
        $usuario = $rol !== Firma::ROL_CONTRAPARTE;
        $recibe  = $usuario !== ($tipo === ActaBuilder::TIPO_DEVOLUCION);
        return ($recibe ? 'Recibe' : 'Entrega') . ($usuario ? ' (primera firma)' : ' (segunda firma)');
    }
}
