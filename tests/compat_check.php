<?php

/**
 * Prueba de herencia sin GLPI: simula las declaraciones del núcleo (GLPI 11 sin tipos,
 * GLPI 12 con tipos) y carga las clases del plugin. Si una declaración no es compatible,
 * PHP lanza un error fatal al cargar la clase.
 * Uso: php tests/compat_check.php 11   |   php tests/compat_check.php 12
 */

$typed = ($argv[1] ?? '') === '12';
define('GLPI_VERSION', $typed ? '12.0.1' : '11.0.13');
$t = $typed ? ['static string ', 'bool '] : ['static ', ''];
eval('abstract class CommonGLPI { public ' . $t[0] . '$rightname = "";
    public function __construct() {}
    public static function getTypeName($nb = 0) { return ""; }
    public static function canView(): bool { return true; }
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) { return ""; }
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) { return true; }
    public static function createTabEntry($text, $nb = 0, ?string $form_itemtype = null, string $icon = "", ?int $total_nb = null) { return $text; } }
class CommonDBTM extends CommonGLPI { public ' . $t[1] . '$dohistory = false; public $fields = []; public $input = []; public $updates = [];
    public static function getTable($classname = null) { return "glpi_plugin_actasentrega_" . strtolower((new ReflectionClass(static::class))->getShortName()) . "s"; }
    public function showForm($ID, array $options = []) {} public function rawSearchOptions() { return []; }
    public static function getIcon() { return ""; } public static function getNameField() { return "name"; }
    public function getRights($interface = "central") { return []; }
    public static function getSpecificValueToDisplay($field, $values, array $options = []) { return ""; }
    public static function getSpecificValueToSelect($field, $name = "", $values = "", array $options = []) { return ""; }
    public function prepareInputForAdd($input) { return $input; } public function prepareInputForUpdate($input) { return $input; }
    public function post_updateItem($history = true) {} public function pre_deleteItem() { return true; } }
class NotificationTarget extends CommonDBTM { public $obj = null; public array $tag_descriptions = [];
    public function getEvents() { return []; } public function addAdditionalTargets($event = "") {}
    public function addSpecificTargets($data, $options) {} public function addDataForTemplate($event, $options = []) {}
    public function getTags() {} }');

spl_autoload_register(function ($c) {
    $p = 'GlpiPlugin\\Actasentrega\\';
    if (str_starts_with($c, $p)) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php';
    }
});

use GlpiPlugin\Actasentrega as P;

foreach (['Acta', 'ActaItem', 'Profile', 'NotificationTargetActa', 'Firma', 'Notificaciones', 'TextoLegal', 'Qr', 'FirmaDibujada', 'Diseno', 'PdfRenderer', 'Entra'] as $c) {
    if (!class_exists("GlpiPlugin\\Actasentrega\\$c")) {
        echo "FALTA $c\n";
        exit(1);
    }
}
printf("GLPI %s | tipos nativos=%s\n", GLPI_VERSION, var_export(P\Compat::typedCoreProperties(), true));
printf("  Acta::\$rightname=%s  ActaItem::\$rightname=%s  Profile::\$rightname=%s\n", P\Acta::$rightname, P\ActaItem::$rightname, P\Profile::$rightname);
printf("  CommonGLPI::\$rightname intacto: '%s'\n", CommonGLPI::$rightname);
printf("  dohistory Acta=%s ActaItem=%s\n", var_export((new P\Acta())->dohistory, true), var_export((new P\ActaItem())->dohistory, true));
printf("  tabla Acta=%s\n", P\Acta::getTable());
$ok = P\Acta::$rightname === 'plugin_actasentrega_acta' && P\Profile::$rightname === 'profile'
    && CommonGLPI::$rightname === '' && (new P\Acta())->dohistory === true && P\Acta::getTable() === 'glpi_plugin_actasentrega_actas';
echo $ok ? "  OK\n" : "  FALLA\n";
exit($ok ? 0 : 1);
