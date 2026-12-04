<?php

/**
 * Acta de entrega, devolución o traslado de activos.
 * La lógica está en Base/ActaBase.php; aquí solo se declaran las propiedades
 * que GLPI 12 tipa (ver Compat.php).
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use GlpiPlugin\Actasentrega\Base\ActaBase;

if (Compat::typedCoreProperties()) {
    class Acta extends ActaBase
    {
        public static string $rightname = 'plugin_actasentrega_acta';
        public bool $dohistory = true;
    }
} else {
    class Acta extends ActaBase
    {
        public static $rightname = 'plugin_actasentrega_acta';
        public $dohistory = true;
    }
}
