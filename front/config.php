<?php

/**
 * Configuración del plugin: diseño del acta y de la constancia de firma
 * (logo, colores, nombre de la organización y texto del pie), con vista previa en PDF.
 * Se abre desde Configuración › Complementos (icono de engranaje). Requiere el derecho
 * de actualizar la configuración general de GLPI.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Actasentrega\ActaBuilder;
use GlpiPlugin\Actasentrega\Acta;
use GlpiPlugin\Actasentrega\Diseno;
use GlpiPlugin\Actasentrega\Entra;
use GlpiPlugin\Actasentrega\PdfRenderer;

/** @var array $CFG_GLPI */
global $CFG_GLPI;

Session::checkRight('config', UPDATE);

$url = $CFG_GLPI['root_doc'] . '/plugins/actasentrega/front/config.php';
$url_complementos = $CFG_GLPI['root_doc'] . '/front/plugin.php';

// Vista previa: acta de ejemplo (no se guarda) con el diseño vigente
if (isset($_GET['vista_previa'])) {
    $ejemplo = [
        'tipo'          => ActaBuilder::TIPO_ENTREGA,
        'numero'        => 'AE-0000-000000',
        'fecha'         => date('Y-m-d H:i:s'),
        'entidad'       => (int) ($_SESSION['glpiactive_entity'] ?? 0),
        'entrega'       => ['nombre' => 'Persona que entrega', 'cargo' => 'Técnico de soporte', 'dependencia' => 'Sistemas', 'ubicacion' => 'Oficina principal'],
        'recibe'        => ['nombre' => 'Persona que recibe', 'cargo' => 'Cargo de ejemplo', 'dependencia' => 'Dependencia de ejemplo', 'ubicacion' => 'Sede de ejemplo'],
        'observaciones' => '',
        'accesorios'    => 'Cargador, mouse inalámbrico',
        'activos'       => [[
            'itemtype'      => 'Computer',
            'tipo_activo'   => 'Computadora',
            'nombre'        => 'EQUIPO-EJEMPLO',
            'fabricante'    => 'Fabricante',
            'modelo'        => 'Modelo de ejemplo',
            'serial'        => 'SERIE-0001',
            'otherserial'   => 'INV-0001',
            'estado_fisico' => 'Bueno',
            'detalle'       => [
                'tipo_equipo'       => 'Portátil',
                'procesador'        => 'Procesador de ejemplo · 2,1 GHz',
                'memoria'           => '8 GB DDR4',
                'almacenamiento'    => '256 GB SSD',
                'sistema_operativo' => 'Windows 11 Pro (64-bit)',
                'direccion_ip'      => '192.0.2.10',
            ],
        ]],
    ];
    $pdf = PdfRenderer::render($ejemplo, str_repeat('0', 64), $CFG_GLPI['url_base'] ?? '');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="vista-previa-acta.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    return;
}

// Probar la conexión con Entra ID con el usuario de la sesión
if (isset($_POST['probar_entra'])) {
    $yo = new User();
    $yo->getFromDB((int) Session::getLoginUserID());
    $clave = str_contains((string) $yo->fields['name'], '@') ? (string) $yo->fields['name'] : (string) $yo->getDefaultEmail();
    $r = Entra::probar($clave);
    Session::addMessageAfterRedirect(htmlspecialchars($r), false, str_starts_with($r, 'Conexión correcta') ? INFO : ERROR);
    Html::redirect($url);
}

if (isset($_POST['guardar'])) {
    $errores = array_merge(Diseno::guardar($_POST), Entra::guardar($_POST));

    if (!empty($_POST['quitar_logo'])) {
        Diseno::quitarLogo();
    } elseif (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $r = Diseno::guardarLogo($_FILES['logo']);
        if ($r !== true) {
            $errores[] = $r;
        }
    }

    if ($errores === []) {
        Session::addMessageAfterRedirect(__('Diseño del acta guardado. Se aplica a las actas y constancias que se generen desde ahora.', 'actasentrega'));
        // «Guardar y volver» regresa a la lista de complementos; «Guardar» se queda para revisar la vista previa
        Html::redirect(isset($_POST['volver']) ? $url_complementos : $url);
    }
    foreach ($errores as $error) {
        Session::addMessageAfterRedirect(htmlspecialchars($error), false, ERROR);
    }
    Html::redirect($url);
}

Html::header(__('Actas de entrega', 'actasentrega'), '', 'config', 'plugin');

$diseno  = Diseno::actual();
$entidad = (int) ($_SESSION['glpiactive_entity'] ?? 0);
$entra   = Entra::config();
TemplateRenderer::getInstance()->display('@actasentrega/config.html.twig', [
    'diseno'           => $diseno,
    'defectos'         => Diseno::DEFECTOS,
    'logo'             => Diseno::logoDataUrl(),
    'entidad'          => PdfRenderer::organizacion(['organizacion' => ''], (int) ($_SESSION['glpiactive_entity'] ?? 0)),
    'org_entra'        => Entra::organizacion(),
    'form_url'         => $url,
    'complementos_url' => $url_complementos,
    'vista_previa_url' => $url . '?vista_previa=1',
    'max_org'          => Diseno::MAX_ORGANIZACION,
    'max_pie'          => Diseno::MAX_PIE,
    'entra'            => ['activo' => $entra['entra_activo'] === '1', 'tenant' => $entra['entra_tenant'], 'cliente' => $entra['entra_cliente'], 'con_secreto' => $entra['entra_secreto'] !== ''],
    'direccion_entidad' => Acta::direccionEntidad($entidad),
    'pie_entidad'      => Acta::pieEntidad($entidad),
    'entidad_url'      => Entity::getFormURLWithID($entidad),
]);

Html::footer();
