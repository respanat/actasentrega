<?php

/**
 * Instalación y desinstalación del plugin (guía oficial de Teclib').
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

use GlpiPlugin\Actasentrega\Acta;
use GlpiPlugin\Actasentrega\Diseno;
use GlpiPlugin\Actasentrega\Notificaciones;

function plugin_actasentrega_install(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();
    $migration = new Migration(PLUGIN_ACTASENTREGA_VERSION);

    // Actas: cabecera. El contenido canónico es exactamente lo que se firmó con la huella.
    $table = 'glpi_plugin_actasentrega_actas';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$sign} NOT NULL DEFAULT '0',
            `numero` varchar(20) NOT NULL,
            `anio` smallint NOT NULL,
            `consecutivo` int NOT NULL,
            `tipo` varchar(20) NOT NULL,
            `estado` varchar(20) NOT NULL DEFAULT 'generada',
            `users_id_entrega` int {$sign} NOT NULL DEFAULT '0',
            `users_id_recibe` int {$sign} NOT NULL DEFAULT '0',
            `users_id_tecnico` int {$sign} NOT NULL DEFAULT '0',
            `fecha_generacion` timestamp NULL DEFAULT NULL,
            `observaciones` text,
            `accesorios` text,
            `contenido_canonico` longtext,
            `huella_sha256` char(64) DEFAULT NULL,
            `huella_pdf` char(64) DEFAULT NULL,
            `documents_id` int {$sign} NOT NULL DEFAULT '0',
            `motivo_anulacion` text,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `numero` (`numero`),
            UNIQUE KEY `tipo_anio_consecutivo` (`tipo`, `anio`, `consecutivo`),
            KEY `entities_id` (`entities_id`),
            KEY `users_id_entrega` (`users_id_entrega`),
            KEY `users_id_recibe` (`users_id_recibe`),
            KEY `users_id_tecnico` (`users_id_tecnico`),
            KEY `documents_id` (`documents_id`),
            KEY `estado` (`estado`),
            CONSTRAINT `chk_actas_tipo` CHECK (`tipo` IN ('entrega', 'devolucion', 'traslado')),
            CONSTRAINT `chk_actas_estado` CHECK (`estado` IN ('generada', 'firmada', 'rechazada', 'anulada')),
            CONSTRAINT `chk_actas_consecutivo` CHECK (`consecutivo` > 0 AND `anio` >= 2000)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Ítems: copia (snapshot) de los datos del activo en el momento del acta.
    $table = 'glpi_plugin_actasentrega_actas_items';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_actasentrega_actas_id` int {$sign} NOT NULL DEFAULT '0',
            `itemtype` varchar(100) NOT NULL,
            `items_id` int {$sign} NOT NULL DEFAULT '0',
            `nombre` varchar(255) NOT NULL DEFAULT '',
            `serial` varchar(255) NOT NULL DEFAULT '',
            `otherserial` varchar(255) NOT NULL DEFAULT '',
            `fabricante` varchar(255) NOT NULL DEFAULT '',
            `modelo` varchar(255) NOT NULL DEFAULT '',
            `estado_fisico` varchar(100) NOT NULL DEFAULT '',
            `detalle` text,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_actasentrega_actas_id`, `itemtype`, `items_id`),
            KEY `item` (`itemtype`, `items_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Eventos: bitácora de generación, descarga, verificación y anulación.
    $table = 'glpi_plugin_actasentrega_eventos';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_actasentrega_actas_id` int {$sign} NOT NULL DEFAULT '0',
            `users_id` int {$sign} NOT NULL DEFAULT '0',
            `accion` varchar(30) NOT NULL,
            `detalle` varchar(255) DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_actasentrega_actas_id` (`plugin_actasentrega_actas_id`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Firmas electrónicas (v1.1.0): una decisión por acta y rol (v1.2.0: usuario y contraparte) con su evidencia sellada.
    $table = 'glpi_plugin_actasentrega_firmas';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_actasentrega_actas_id` int {$sign} NOT NULL DEFAULT '0',
            `rol` varchar(20) NOT NULL DEFAULT 'usuario',
            `decision` varchar(20) NOT NULL,
            `users_id` int {$sign} NOT NULL DEFAULT '0',
            `fecha` timestamp NULL DEFAULT NULL,
            `ip` varchar(45) NOT NULL DEFAULT '',
            `ip_reenviada` varchar(255) NOT NULL DEFAULT '',
            `user_agent` varchar(500) NOT NULL DEFAULT '',
            `metodo_autenticacion` varchar(100) NOT NULL DEFAULT '',
            `huella_acta` char(64) NOT NULL,
            `huella_pdf` char(64) DEFAULT NULL,
            `texto_version` varchar(20) NOT NULL,
            `texto_aceptado` text,
            `texto_sha256` char(64) NOT NULL,
            `motivo` text,
            `evidencia` text,
            `evidencia_sha256` char(64) NOT NULL,
            `documents_id` int {$sign} NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `acta_rol` (`plugin_actasentrega_actas_id`, `rol`),
            KEY `users_id` (`users_id`),
            KEY `documents_id` (`documents_id`),
            CONSTRAINT `chk_firmas_decision` CHECK (`decision` IN ('aceptada', 'rechazada'))
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // v1.2.0: firma dibujada (imagen JPEG en base64 y trazo) y canal por el que se firmó
    foreach ([
        'canal'        => "varchar(20) NOT NULL DEFAULT 'enlace' AFTER `evidencia_sha256`",
        'firma_imagen' => 'mediumtext AFTER `canal`',
        'firma_trazo'  => 'mediumtext AFTER `firma_imagen`',
    ] as $campo => $definicion) {
        if (!$DB->fieldExists($table, $campo)) {
            $DB->doQuery("ALTER TABLE `$table` ADD `$campo` $definicion");
        }
    }

    // v1.2.0: doble firma. Cada acta admite una firma por rol (usuario y contraparte).
    // Las firmas anteriores quedan como rol «usuario».
    if (!$DB->fieldExists($table, 'rol')) {
        $DB->doQuery("ALTER TABLE `$table` ADD `rol` varchar(20) NOT NULL DEFAULT 'usuario' AFTER `plugin_actasentrega_actas_id`");
    }
    $indices = [];
    foreach (
        $DB->request([
            'SELECT' => ['INDEX_NAME'],
            'FROM'   => 'information_schema.STATISTICS',
            'WHERE'  => ['TABLE_SCHEMA' => $DB->dbdefault, 'TABLE_NAME' => $table],
        ]) as $fila
    ) {
        $indices[$fila['INDEX_NAME']] = true;
    }
    if (!isset($indices['acta_rol'])) {
        $DB->doQuery("ALTER TABLE `$table` ADD UNIQUE KEY `acta_rol` (`plugin_actasentrega_actas_id`, `rol`)");
    }
    if (isset($indices['plugin_actasentrega_actas_id'])) {
        $DB->doQuery("ALTER TABLE `$table` DROP INDEX `plugin_actasentrega_actas_id`");
    }

    // Actualización desde 0.1.0: especificaciones técnicas por activo y accesorios del acta.
    // Las actas antiguas quedan con estos campos vacíos y se siguen verificando con el formato v1.
    $migration->addField('glpi_plugin_actasentrega_actas', 'accesorios', 'text', ['after' => 'observaciones']);
    $migration->addField('glpi_plugin_actasentrega_actas_items', 'detalle', 'text', ['after' => 'estado_fisico']);

    // Derecho del plugin; se concede completo a los perfiles que administran la configuración.
    $migration->addRight(Acta::$rightname, ALLSTANDARDRIGHT, ['config' => UPDATE]);

    $migration->executeMigration();

    // Restricciones CHECK (v0.2.1): la base de datos también rechaza tipos, estados y consecutivos
    // inválidos, además de la validación del modelo. Se agregan si faltan (instalaciones anteriores).
    $existentes = [];
    foreach (
        $DB->request([
            'SELECT' => ['CONSTRAINT_NAME'],
            'FROM'   => 'information_schema.TABLE_CONSTRAINTS',
            'WHERE'  => [
                'TABLE_SCHEMA'    => $DB->dbdefault,
                'TABLE_NAME'      => 'glpi_plugin_actasentrega_actas',
                'CONSTRAINT_TYPE' => 'CHECK',
            ],
        ]) as $r
    ) {
        $existentes[] = $r['CONSTRAINT_NAME'];
    }
    // v1.1.0: el estado «rechazada» se agrega a la restricción de estados (se recrea).
    if (in_array('chk_actas_estado', $existentes, true)) {
        $DB->doQuery('ALTER TABLE `glpi_plugin_actasentrega_actas` DROP CONSTRAINT `chk_actas_estado`');
        $existentes = array_diff($existentes, ['chk_actas_estado']);
    }
    $checks = [
        'chk_actas_tipo'        => "`tipo` IN ('entrega', 'devolucion', 'traslado')",
        'chk_actas_estado'      => "`estado` IN ('generada', 'firmada', 'rechazada', 'anulada')",
        'chk_actas_consecutivo' => '`consecutivo` > 0 AND `anio` >= 2000',
    ];
    foreach ($checks as $nombre => $regla) {
        if (!in_array($nombre, $existentes, true)) {
            $DB->doQuery("ALTER TABLE `glpi_plugin_actasentrega_actas` ADD CONSTRAINT `$nombre` CHECK ($regla)");
        }
    }

    // Correos (enlace de firma, recordatorio, firmada, rechazada) y tarea de recordatorios
    Notificaciones::instalar();
    CronTask::register(Acta::class, 'recordatorios', DAY_TIMESTAMP, [
        'param'   => Notificaciones::DIAS_ENTRE_RECORDATORIOS,
        'state'   => CronTask::STATE_WAITING,
        'hourmin' => 7,
        'hourmax' => 18,
        'comment' => 'Actas de entrega: recordatorios de firma',
    ]);
    return true;
}

function plugin_actasentrega_uninstall(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    // Nota: los PDF generados quedan en Documentos de GLPI; no se borran al desinstalar.
    foreach (
        [
            'glpi_plugin_actasentrega_actas',
            'glpi_plugin_actasentrega_actas_items',
            'glpi_plugin_actasentrega_eventos',
            'glpi_plugin_actasentrega_firmas',
        ] as $table
    ) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `$table`");
        }
    }

    Notificaciones::desinstalar();
    Diseno::desinstalar();
    CronTask::unregister('actasentrega');
    ProfileRight::deleteProfileRights([Acta::$rightname]);
    return true;
}
