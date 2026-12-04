<?php

/**
 * Capa de compatibilidad GLPI 11 / 12.
 *
 * GLPI 12 declara con tipo nativo algunas propiedades de las clases base
 * (verificado en el código fuente de 11.0.13 y 12.0.1):
 *   CommonGLPI::$rightname  -> public static string
 *   CommonDBTM::$dohistory  -> public bool
 *
 * PHP exige que la clase hija repita la misma declaración, así que un único archivo
 * no sirve para ambas versiones. La lógica vive en src/Base/*Base.php (sin esas
 * propiedades) y cada clase final (src/Acta.php, ActaItem.php, Profile.php) se declara
 * en dos variantes según typedCoreProperties(). Se detecta por característica, no por
 * número de versión.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class Compat
{
    private static ?bool $typed = null;

    /** true si el núcleo declara tipos nativos en sus propiedades (GLPI 12+). */
    public static function typedCoreProperties(): bool
    {
        if (self::$typed === null) {
            self::$typed = (new \ReflectionProperty(\CommonGLPI::class, 'rightname'))->hasType();
        }
        return self::$typed;
    }
}
