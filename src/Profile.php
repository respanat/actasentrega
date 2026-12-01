<?php

/**
 * Pestaña de derechos del plugin en la ficha del perfil.
 * La lógica está en Base/ProfileBase.php; aquí solo se declaran las propiedades
 * que GLPI 12 tipa (ver Compat.php).
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use GlpiPlugin\Actasentrega\Base\ProfileBase;

if (Compat::typedCoreProperties()) {
    class Profile extends ProfileBase
    {
        public static string $rightname = 'profile';

    }
} else {
    class Profile extends ProfileBase
    {
        public static $rightname = 'profile';

    }
}
