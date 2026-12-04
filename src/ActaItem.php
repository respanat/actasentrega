<?php

/**
 * Activo incluido en un acta (copia de sus datos) e historial en la ficha del activo.
 * La lógica está en Base/ActaItemBase.php; aquí solo se declaran las propiedades
 * que GLPI 12 tipa (ver Compat.php).
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use GlpiPlugin\Actasentrega\Base\ActaItemBase;

if (Compat::typedCoreProperties()) {
    class ActaItem extends ActaItemBase
    {
        public static string $rightname = 'plugin_actasentrega_acta';

    }
} else {
    class ActaItem extends ActaItemBase
    {
        public static $rightname = 'plugin_actasentrega_acta';

    }
}
