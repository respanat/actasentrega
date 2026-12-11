<?php

/**
 * Revisión y firma electrónica del acta por el usuario (destino del enlace del correo).
 * Requiere sesión: GLPI pide iniciar sesión (SSO) y vuelve aquí.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Actasentrega\Acta;
use GlpiPlugin\Actasentrega\ActaBuilder;
use GlpiPlugin\Actasentrega\ActaItem;
use GlpiPlugin\Actasentrega\Firma;
use GlpiPlugin\Actasentrega\TextoLegal;

/** @var array $CFG_GLPI */
/** @var \DBmysql $DB */
global $CFG_GLPI, $DB;

Session::checkLoginUser();

$id   = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$acta = new Acta();
if (!$acta->getFromDB($id) || !$acta->puedeVerPropia()) {
    throw new AccessDeniedHttpException();
}
$canal = (($_GET['origen'] ?? $_POST['canal'] ?? '') === Firma::CANAL_QR) ? Firma::CANAL_QR : Firma::CANAL_ENLACE;
$url = $CFG_GLPI['root_doc'] . '/plugins/actasentrega/front/firmar.php?id=' . $id . ($canal === Firma::CANAL_QR ? '&origen=qr' : '');

if (isset($_POST['confirmar_firma']) || isset($_POST['rechazar'])) {
    $resultado = isset($_POST['confirmar_firma'])
        ? (empty($_POST['acepto'])
            ? __('Debe marcar la casilla de aceptación para firmar.', 'actasentrega')
            : Firma::aceptar(
                $acta,
                (string) ($_POST['huella'] ?? ''),
                (string) ($_POST['texto_version'] ?? ''),
                (string) ($_POST['firma_imagen'] ?? ''),
                (string) ($_POST['firma_trazo'] ?? ''),
                $canal
            ))
        : Firma::rechazar($acta, (string) ($_POST['huella'] ?? ''), (string) ($_POST['motivo'] ?? ''), $canal);

    if ($resultado === true) {
        Session::addMessageAfterRedirect(isset($_POST['confirmar_firma'])
            ? __('Acta firmada. Puede descargar el acta y su constancia de firma cuando quiera desde «Mis actas».', 'actasentrega')
            : __('Registramos que no está de acuerdo. TI revisará el inventario y le enviará una nueva acta.', 'actasentrega'));
    } else {
        Session::addMessageAfterRedirect(htmlspecialchars($resultado), false, ERROR);
    }
    Html::redirect($url);
}

$items = iterator_to_array($DB->request([
    'FROM'  => ActaItem::getTable(),
    'WHERE' => ['plugin_actasentrega_actas_id' => $id],
]), false);
foreach ($items as &$it) {
    $it['detalle'] = (array) ActaBuilder::detalle($it['detalle'] ?? '');
}
unset($it);

// Firma propia del usuario de la sesión (si ya firmó o rechazó) y el rol con que le toca firmar
$yo    = (int) Session::getLoginUserID();
$firma = null;
foreach (Firma::firmas($id) as $f) {
    if ((int) $f['users_id'] === $yo) {
        $firma = $f;
    }
}
$rol_sesion = Firma::rolDeSesion($acta);
$pendiente  = Firma::firmantePendienteId($acta->fields);
$titulo = sprintf(__('Acta %s', 'actasentrega'), $acta->fields['numero']);
$helpdesk = Session::getCurrentInterface() === 'helpdesk';
$helpdesk ? Html::helpHeader($titulo) : Html::header($titulo, '', 'tools', Acta::class);

TemplateRenderer::getInstance()->display('@actasentrega/firmar.html.twig', [
    'acta'          => $acta->fields,
    'items'         => $items,
    'etiquetas'     => ActaBuilder::DETALLE,
    'tipos'         => Acta::getTipos(),
    'estados'       => Acta::getEstados(),
    'personas'      => Acta::personasFirmadas($acta->fields),
    'tecnico'       => Acta::nombreUsuario((int) $acta->fields['users_id_tecnico']),
    'firmante'      => Acta::nombreUsuario($pendiente ?: Firma::firmanteId($acta->fields)),
    'es_firmante'   => in_array($yo, [Firma::firmanteId($acta->fields), Firma::contraparteId($acta->fields)], true),
    'puede_firmar'  => $rol_sesion !== null,
    'firmas'        => Firma::resumen($acta->fields),
    'integridad'    => $acta->verificarIntegridad(),
    'texto'         => Firma::textoLegal($acta, $rol_sesion ?? Firma::ROL_USUARIO),
    'texto_version' => TextoLegal::VERSION,
    'canal'         => $canal,
    'firma'         => $firma,
    'form_url'      => $url,
    'pdf_url'       => $CFG_GLPI['root_doc'] . '/plugins/actasentrega/front/descargar.php?vista=1&id=' . $id,
    'constancia_url' => $firma && (int) ($firma['documents_id'] ?? 0) > 0
        ? $CFG_GLPI['root_doc'] . '/plugins/actasentrega/front/descargar.php?constancia=1&id=' . $id . '&rol=' . ($firma['rol'] ?? Firma::ROL_USUARIO) : '',
    'mis_actas_url' => $CFG_GLPI['root_doc'] . '/plugins/actasentrega/front/mis_actas.php',
]);

$helpdesk ? Html::helpFooter() : Html::footer();
