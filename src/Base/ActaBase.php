<?php

/**
 * Acta de entrega, devolución o traslado de activos.
 *
 * Reglas que diferencian este plugin:
 *  1. Antes de generar, valida que el inventario de GLPI sea consistente con el acta.
 *  2. Cada acta lleva una huella SHA-256 de su contenido canónico, impresa en el PDF con un QR.
 *  3. Una vez generada, el acta no se modifica ni se borra: solo se marca firmada o se anula con motivo.
 *  4. Todo queda en una bitácora de eventos.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega\Base;

use GlpiPlugin\Actasentrega\ActaItem;
use GlpiPlugin\Actasentrega\Entra;
use GlpiPlugin\Actasentrega\Firma;
use GlpiPlugin\Actasentrega\Notificaciones;
use GlpiPlugin\Actasentrega\Qr;
use GlpiPlugin\Actasentrega\ActaBuilder;
use GlpiPlugin\Actasentrega\PdfRenderer;

use CommonDBTM;
use CommonGLPI;
use Document;
use Document_Item;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use Session;
use Throwable;
use User;

abstract class ActaBase extends CommonDBTM
{


    public const ESTADO_GENERADA = 'generada';
    public const ESTADO_FIRMADA  = 'firmada';
    public const ESTADO_ANULADA  = 'anulada';
    /** El usuario no estuvo de acuerdo al revisar el acta; solo puede anularse y generarse una nueva. */
    public const ESTADO_RECHAZADA = 'rechazada';

    /** Campos que nunca cambian después de generar el acta. */
    private const INMUTABLES = [
        'entities_id', 'numero', 'anio', 'consecutivo', 'tipo', 'users_id_entrega', 'users_id_recibe',
        'users_id_tecnico', 'fecha_generacion', 'observaciones', 'accesorios', 'contenido_canonico', 'huella_sha256',
        'huella_pdf', 'documents_id', 'date_creation',
    ];

    /** Transiciones de estado permitidas. */
    private const TRANSICIONES = [
        self::ESTADO_GENERADA  => [self::ESTADO_FIRMADA, self::ESTADO_RECHAZADA, self::ESTADO_ANULADA],
        self::ESTADO_FIRMADA   => [self::ESTADO_ANULADA],
        self::ESTADO_RECHAZADA => [self::ESTADO_ANULADA],
        self::ESTADO_ANULADA   => [],
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('Acta de entrega', 'Actas de entrega', $nb, 'actasentrega');
    }

    public static function getIcon()
    {
        return 'ti ti-file-certificate';
    }

    /** El número del acta hace las veces de nombre en GLPI (títulos, enlaces, búsquedas). */
    public static function getNameField()
    {
        return 'numero';
    }

    public static function getTipos(): array
    {
        return [
            ActaBuilder::TIPO_ENTREGA    => __('Entrega', 'actasentrega'),
            ActaBuilder::TIPO_DEVOLUCION => __('Devolución', 'actasentrega'),
            ActaBuilder::TIPO_TRASLADO   => __('Traslado', 'actasentrega'),
        ];
    }

    public static function getEstados(): array
    {
        return [
            self::ESTADO_GENERADA => __('Generada', 'actasentrega'),
            self::ESTADO_FIRMADA  => __('Firmada', 'actasentrega'),
            self::ESTADO_RECHAZADA => __('Rechazada por un firmante', 'actasentrega'),
            self::ESTADO_ANULADA  => __('Anulada', 'actasentrega'),
        ];
    }

    /** Derechos: leer, generar (CREATE) y firmar/anular (UPDATE). No hay borrado. */
    public function getRights($interface = 'central')
    {
        return [
            READ   => __('Read'),
            CREATE => __('Generar', 'actasentrega'),
            UPDATE => __('Firmar / anular', 'actasentrega'),
        ];
    }

    // ------------------------------------------------------------------
    // Inmutabilidad
    // ------------------------------------------------------------------

    public function prepareInputForAdd($input)
    {
        // Solo se crean actas a través de generar(), que valida y calcula la huella.
        if (empty($input['_desde_generar'])) {
            Session::addMessageAfterRedirect(__('Las actas solo se crean desde la pestaña «Actas» del usuario.', 'actasentrega'), false, ERROR);
            return false;
        }
        unset($input['_desde_generar']);
        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        foreach (self::INMUTABLES as $campo) {
            if (array_key_exists($campo, $input) && (string) $input[$campo] !== (string) ($this->fields[$campo] ?? '')) {
                Session::addMessageAfterRedirect(__('Acta generada: su contenido no puede modificarse.', 'actasentrega'), false, ERROR);
                return false;
            }
        }

        $actual = $this->fields['estado'];
        if (isset($input['estado']) && $input['estado'] !== $actual) {
            if (!in_array($input['estado'], self::TRANSICIONES[$actual] ?? [], true)) {
                Session::addMessageAfterRedirect(__('Cambio de estado no permitido.', 'actasentrega'), false, ERROR);
                return false;
            }
            // v2.0.0: el acta solo queda firmada con las firmas electrónicas (ya no se marca «firmada en papel»)
            if ($input['estado'] === self::ESTADO_FIRMADA && empty($input['_desde_firma'])) {
                Session::addMessageAfterRedirect(__('El acta queda firmada solo cuando la firman electrónicamente las dos partes.', 'actasentrega'), false, ERROR);
                return false;
            }
            // Rechazar solo lo puede hacer quien firma, desde la página de firma (Firma::rechazar)
            if ($input['estado'] === self::ESTADO_RECHAZADA && empty($input['_desde_firma'])) {
                Session::addMessageAfterRedirect(__('Solo el usuario puede rechazar el acta desde el enlace de firma.', 'actasentrega'), false, ERROR);
                return false;
            }
            if ($input['estado'] === self::ESTADO_ANULADA && trim((string) ($input['motivo_anulacion'] ?? '')) === '') {
                Session::addMessageAfterRedirect(__('Para anular un acta debe indicar el motivo.', 'actasentrega'), false, ERROR);
                return false;
            }
        } elseif (array_key_exists('motivo_anulacion', $input)) {
            // El motivo solo se escribe en el momento de anular
            unset($input['motivo_anulacion']);
        }
        return $input;
    }

    public function post_updateItem($history = true)
    {
        if (in_array('estado', $this->updates, true)) {
            $detalle = match (true) {
                $this->fields['estado'] === self::ESTADO_ANULADA => (string) $this->fields['motivo_anulacion'],
                !empty($this->input['_desde_firma'])             => (string) ($this->input['_detalle_firma'] ?? ''),
                default                                          => null,
            };
            self::registrarEvento($this->getID(), $this->fields['estado'], $detalle);
        }
        parent::post_updateItem($history);
    }

    public function pre_deleteItem()
    {
        Session::addMessageAfterRedirect(__('Las actas no se eliminan; puede anularlas indicando el motivo.', 'actasentrega'), false, ERROR);
        return false;
    }

    // ------------------------------------------------------------------
    // Generación
    // ------------------------------------------------------------------

    /**
     * Genera el acta a partir de lo enviado por el formulario de la pestaña del usuario.
     *
     * @return int|false id del acta generada
     */
    public function generar(array $post): int|false
    {
        /** @var \DBmysql $DB */
        global $DB;

        $tipo     = (string) ($post['tipo'] ?? '');
        $users_id = (int) ($post['users_id'] ?? 0);   // usuario de la ficha
        $tecnico  = (int) Session::getLoginUserID();

        [$entrega, $recibe] = match ($tipo) {
            ActaBuilder::TIPO_ENTREGA    => [$tecnico, $users_id],
            ActaBuilder::TIPO_DEVOLUCION => [$users_id, $tecnico],
            ActaBuilder::TIPO_TRASLADO   => [(int) ($post['users_id_anterior'] ?? 0), $users_id],
            default                      => [0, 0],
        };

        // Activos seleccionados, leídos de GLPI en este instante (no del formulario)
        $activos = [];
        foreach ((array) ($post['activos'] ?? []) as $clave) {
            [$itemtype, $id] = array_pad(explode('#', (string) $clave, 2), 2, '');
            $fila = self::leerActivo($itemtype, (int) $id);
            if ($fila === null) {
                Session::addMessageAfterRedirect(sprintf(__('El activo %s no existe o no tiene permiso para verlo.', 'actasentrega'), htmlspecialchars($clave)), false, ERROR);
                return false;
            }
            $fila['estado_fisico'] = trim((string) ($post['estado_fisico'][$clave] ?? ''));
            $activos[] = $fila;
        }

        $anio = (int) date('Y');
        $datos = [
            'tipo'          => $tipo,
            'fecha'         => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'entidad'       => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'entrega'       => self::datosPersona($entrega, (int) ($_SESSION['glpiactive_entity'] ?? 0)),
            'recibe'        => self::datosPersona($recibe, (int) ($_SESSION['glpiactive_entity'] ?? 0)),
            'observaciones' => (string) ($post['observaciones'] ?? ''),
            'accesorios'    => mb_substr(trim((string) ($post['accesorios'] ?? '')), 0, 500),
            'activos'       => $activos,
            'version'       => ActaBuilder::VERSION_ACTUAL,
        ];

        $errores = ActaBuilder::validar($datos);
        if ($errores !== []) {
            Session::addMessageAfterRedirect(
                __('No se generó el acta porque el inventario no es consistente:', 'actasentrega')
                . '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $errores)) . '</li></ul>',
                false,
                ERROR
            );
            return false;
        }

        $DB->beginTransaction();
        try {
            // Consecutivo por tipo y año; la clave única protege ante generaciones simultáneas
            $max = $DB->request([
                'SELECT' => ['MAX' => 'consecutivo AS m'],
                'FROM'   => self::getTable(),
                'WHERE'  => ['tipo' => $tipo, 'anio' => $anio],
            ])->current();
            $consecutivo     = (int) ($max['m'] ?? 0) + 1;
            $datos['numero'] = ActaBuilder::numero($tipo, $anio, $consecutivo);

            $canonico = ActaBuilder::canonico($datos);
            $huella   = hash('sha256', $canonico);

            // v2.0.0: el PDF no se genera aquí. Mientras el acta está pendiente se revisa un borrador
            // con marca de agua (no se guarda); el PDF definitivo se genera al completar las firmas.

            $acta_id = $this->add([
                '_desde_generar'     => true,
                'entities_id'        => $datos['entidad'],
                'numero'             => $datos['numero'],
                'anio'               => $anio,
                'consecutivo'        => $consecutivo,
                'tipo'               => $tipo,
                'estado'             => self::ESTADO_GENERADA,
                'users_id_entrega'   => $entrega,
                'users_id_recibe'    => $recibe,
                'users_id_tecnico'   => $tecnico,
                'fecha_generacion'   => $datos['fecha'],
                'observaciones'      => $datos['observaciones'],
                'accesorios'         => $datos['accesorios'],
                'contenido_canonico' => $canonico,
                'huella_sha256'      => $huella,
            ]);
            if (!$acta_id) {
                throw new \RuntimeException('No se pudo registrar el acta.');
            }

            foreach ($activos as $a) {
                $DB->insert(ActaItem::getTable(), [
                    'plugin_actasentrega_actas_id' => $acta_id,
                    'itemtype'      => $a['itemtype'],
                    'items_id'      => $a['items_id'],
                    'nombre'        => $a['nombre'],
                    'serial'        => $a['serial'],
                    'otherserial'   => $a['otherserial'],
                    'fabricante'    => $a['fabricante'],
                    'modelo'        => $a['modelo'],
                    'estado_fisico' => $a['estado_fisico'],
                    'detalle'       => json_encode(ActaBuilder::detalle($a['detalle']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }

            self::registrarEvento($acta_id, 'generada', sprintf('%d activo(s); completitud %s %%', count($activos), ActaBuilder::completitud($datos)));
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            Session::addMessageAfterRedirect(__('No se generó el acta: ', 'actasentrega') . htmlspecialchars($e->getMessage()), false, ERROR);
            return false;
        }

        Session::addMessageAfterRedirect(sprintf(__('Acta %s generada.', 'actasentrega'), $datos['numero']));

        // Aviso al usuario con el enlace para revisar y firmar
        $acta = new \GlpiPlugin\Actasentrega\Acta();
        if ($acta->getFromDB($acta_id)) {
            Notificaciones::avisarPorFirmar($acta, true);
        }
        return $acta_id;
    }

    /**
     * Guarda un PDF en Gestión › Documentos sin mostrar los mensajes técnicos de Document::add().
     *
     * @return int id del documento
     * @throws \RuntimeException si no se pudo guardar
     */
    public static function guardarPdf(string $pdf, string $archivo, string $titulo, int $entidad, string $comentario): int
    {
        $prefix  = uniqid('', true);
        $tmpfile = GLPI_TMP_DIR . '/' . $prefix . $archivo;
        file_put_contents($tmpfile, $pdf);

        $mensajes_previos = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        $doc = new Document();
        $documents_id = $doc->add([
            'name'             => $titulo,
            'entities_id'      => $entidad,
            'is_recursive'     => 0,
            'comment'          => $comentario,
            '_filename'        => [$prefix . $archivo],
            '_prefix_filename' => [$prefix],
            '_no_message'      => true,
        ]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = $mensajes_previos;
        if (is_file($tmpfile)) {
            @unlink($tmpfile);
        }
        if (!$documents_id) {
            throw new \RuntimeException('No se pudo guardar el PDF en Documentos.');
        }
        return (int) $documents_id;
    }

    /** Vincula un documento a varios elementos: [[itemtype, items_id], ...]. */
    public static function vincularDocumento(int $documents_id, array $vinculos): void
    {
        $docitem = new Document_Item();
        foreach ($vinculos as [$itemtype, $items_id]) {
            if ((int) $items_id <= 0) {
                continue;
            }
            $docitem->add([
                'documents_id' => $documents_id,
                'itemtype'     => $itemtype,
                'items_id'     => (int) $items_id,
                '_no_message'  => true,
            ], [], false);
        }
    }

    /**
     * Lee el activo directamente de GLPI. Devuelve null si no existe o el usuario no puede verlo.
     */
    public static function leerActivo(string $itemtype, int $id): ?array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (!in_array($itemtype, $CFG_GLPI['assignable_types'] ?? [], true) || $id <= 0) {
            return null;
        }
        $item = getItemForItemtype($itemtype);
        if (!$item || !$item->getFromDB($id) || !$item->can($id, READ)) {
            return null;
        }

        $modelo = '';
        foreach ($item->fields as $campo => $valor) {
            if (str_ends_with($campo, 'models_id') && (int) $valor > 0) {
                $modelo = Dropdown::getDropdownName(getTableNameForForeignKeyField($campo), (int) $valor);
                break;
            }
        }
        $fabricante = (int) ($item->fields['manufacturers_id'] ?? 0) > 0
            ? Dropdown::getDropdownName('glpi_manufacturers', (int) $item->fields['manufacturers_id'])
            : '';

        return [
            'itemtype'          => $itemtype,
            'items_id'          => $id,
            'tipo_activo'       => $item::getTypeName(1),
            'nombre'            => (string) ($item->fields['name'] ?? ''),
            'serial'            => (string) ($item->fields['serial'] ?? ''),
            'otherserial'       => (string) ($item->fields['otherserial'] ?? ''),
            'fabricante'        => $fabricante,
            'modelo'            => $modelo,
            'detalle'           => self::leerDetalle($itemtype, $id, $item->fields),
            'users_id_asignado' => (int) ($item->fields['users_id'] ?? 0),
        ];
    }

    /**
     * Especificaciones técnicas del activo, tomadas de sus componentes en GLPI
     * (procesador, memoria, discos), del sistema operativo, de las direcciones IP y,
     * para monitores, del tamaño de pantalla. Lo que no esté registrado en GLPI se omite.
     *
     * @return array<string,string>
     */
    public static function leerDetalle(string $itemtype, int $id, array $campos = []): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $propio = ['itemtype' => $itemtype, 'items_id' => $id, 'is_deleted' => 0];
        $d = [];

        // Tipo dentro de la clase de activo (p. ej. «Portátil» o «PC de escritorio» para computadores)
        $campo_tipo = strtolower($itemtype) . 'types_id';
        if ((int) ($campos[$campo_tipo] ?? 0) > 0) {
            $d['tipo_equipo'] = Dropdown::getDropdownName(getTableForItemType($itemtype . 'Type'), (int) $campos[$campo_tipo]);
        }

        // Procesador(es): «Intel Core i5-1335U · 1,3 GHz»; si hay varios iguales, «2 × …»
        $cpus = [];
        foreach ($DB->request([
            'SELECT' => ['p.designation', 'i.frequency'],
            'FROM'   => 'glpi_items_deviceprocessors AS i',
            'LEFT JOIN' => ['glpi_deviceprocessors AS p' => ['ON' => ['i' => 'deviceprocessors_id', 'p' => 'id']]],
            'WHERE'  => self::prefijar('i', $propio),
        ]) as $r) {
            $txt = trim((string) $r['designation']);
            if ((int) $r['frequency'] > 0) {
                $txt .= ' · ' . str_replace('.', ',', (string) round($r['frequency'] / 1000, 1)) . ' GHz';
            }
            $cpus[$txt] = ($cpus[$txt] ?? 0) + 1;
        }
        $d['procesador'] = implode(' + ', array_map(fn ($t, $n) => $n > 1 ? "$n × $t" : $t, array_keys($cpus), $cpus));

        // Memoria: suma de módulos y tipo («16 GB DDR5»)
        $mb = 0;
        $tipos = [];
        foreach ($DB->request([
            'SELECT' => ['i.size', 't.name AS tipo'],
            'FROM'   => 'glpi_items_devicememories AS i',
            'LEFT JOIN' => [
                'glpi_devicememories AS m'     => ['ON' => ['i' => 'devicememories_id', 'm' => 'id']],
                'glpi_devicememorytypes AS t'  => ['ON' => ['m' => 'devicememorytypes_id', 't' => 'id']],
            ],
            'WHERE'  => self::prefijar('i', $propio),
        ]) as $r) {
            $mb += (int) $r['size'];
            if (trim((string) $r['tipo']) !== '') {
                $tipos[trim((string) $r['tipo'])] = true;
            }
        }
        $d['memoria'] = trim(ActaBuilder::tamano($mb) . ' ' . implode('/', array_keys($tipos)));

        // Discos: «512 GB SSD NVMe»; varios se unen con «+»
        $discos = [];
        foreach ($DB->request([
            'SELECT' => ['i.capacity', 'ht.name AS tipo', 'it.name AS interfaz'],
            'FROM'   => 'glpi_items_deviceharddrives AS i',
            'LEFT JOIN' => [
                'glpi_deviceharddrives AS h'      => ['ON' => ['i' => 'deviceharddrives_id', 'h' => 'id']],
                'glpi_deviceharddrivetypes AS ht' => ['ON' => ['h' => 'deviceharddrivetypes_id', 'ht' => 'id']],
                'glpi_interfacetypes AS it'       => ['ON' => ['h' => 'interfacetypes_id', 'it' => 'id']],
            ],
            'WHERE'  => self::prefijar('i', $propio),
        ]) as $r) {
            $discos[] = trim(ActaBuilder::tamano((int) $r['capacity']) . ' ' . trim($r['tipo'] . ' ' . $r['interfaz']));
        }
        $d['almacenamiento'] = implode(' + ', array_filter($discos));

        // Sistema operativo: «Windows 11 Pro 23H2 (64 bits)»
        $so = $DB->request([
            'SELECT' => ['o.name AS so', 'v.name AS version', 'e.name AS edicion', 'a.name AS arquitectura'],
            'FROM'   => 'glpi_items_operatingsystems AS i',
            'LEFT JOIN' => [
                'glpi_operatingsystems AS o'             => ['ON' => ['i' => 'operatingsystems_id', 'o' => 'id']],
                'glpi_operatingsystemversions AS v'      => ['ON' => ['i' => 'operatingsystemversions_id', 'v' => 'id']],
                'glpi_operatingsystemeditions AS e'      => ['ON' => ['i' => 'operatingsystemeditions_id', 'e' => 'id']],
                'glpi_operatingsystemarchitectures AS a' => ['ON' => ['i' => 'operatingsystemarchitectures_id', 'a' => 'id']],
            ],
            'WHERE'  => self::prefijar('i', $propio),
            'LIMIT'  => 1,
        ])->current();
        if ($so) {
            $txt = trim(implode(' ', array_filter([$so['so'], $so['edicion'], $so['version']])));
            if (trim((string) $so['arquitectura']) !== '') {
                $txt .= ' (' . $so['arquitectura'] . ')';
            }
            $d['sistema_operativo'] = trim($txt);
        }

        // Direcciones IPv4 del activo (de sus puertos de red)
        $ips = [];
        foreach ($DB->request([
            'SELECT' => ['name'],
            'FROM'   => 'glpi_ipaddresses',
            'WHERE'  => ['mainitemtype' => $itemtype, 'mainitems_id' => $id, 'is_deleted' => 0, 'version' => 4],
            'ORDER'  => 'id',
        ]) as $r) {
            $ips[(string) $r['name']] = true;
        }
        $d['direccion_ip'] = implode(', ', array_keys($ips));

        // Monitores: tamaño en pulgadas
        if ((float) ($campos['size'] ?? 0) > 0 && $itemtype === 'Monitor') {
            $d['pantalla'] = rtrim(rtrim(number_format((float) $campos['size'], 1, ',', ''), '0'), ',') . '"';
        }

        return array_filter($d, fn ($v) => $v !== '');
    }

    /** Antepone el alias de tabla a las claves de un criterio WHERE simple. */
    private static function prefijar(string $alias, array $where): array
    {
        $out = [];
        foreach ($where as $k => $v) {
            $out["$alias.$k"] = $v;
        }
        return $out;
    }

    /**
     * Nombre, cargo, dependencia (grupo por defecto o primer grupo) y ubicación de un usuario,
     * tal como están en GLPI al generar el acta.
     */
    /**
     * Datos de una persona tal como quedan en el acta (y en su huella):
     * - nombre: el de GLPI;
     * - cargo y dependencia: de Microsoft Entra ID (jobTitle y department) si está configurado; si no,
     *   o si Entra no responde, del Título y la Categoría del usuario en GLPI;
     * - ubicación: la dirección de la entidad del acta (la de la sede); si la entidad no tiene
     *   dirección, la localización del usuario en GLPI.
     */
    public static function datosPersona(int $id, int $entidad = 0): array
    {
        $p = ['id' => $id, 'nombre' => '', 'cargo' => '', 'dependencia' => '', 'ubicacion' => ''];
        $u = new User();
        if ($id <= 0 || !$u->getFromDB($id)) {
            return $p;
        }
        $p['nombre'] = $u->getFriendlyName();

        $entra = Entra::persona($u);
        if ($entra !== null) {
            $p['cargo']       = $entra['cargo'];
            $p['dependencia'] = $entra['dependencia'];
        }
        if ($p['cargo'] === '' && (int) $u->fields['usertitles_id'] > 0) {
            $p['cargo'] = Dropdown::getDropdownName('glpi_usertitles', (int) $u->fields['usertitles_id']);
        }
        if ($p['dependencia'] === '' && (int) ($u->fields['usercategories_id'] ?? 0) > 0) {
            $p['dependencia'] = Dropdown::getDropdownName('glpi_usercategories', (int) $u->fields['usercategories_id']);
        }

        $p['ubicacion'] = self::direccionEntidad($entidad);
        if ($p['ubicacion'] === '' && (int) $u->fields['locations_id'] > 0) {
            $p['ubicacion'] = Dropdown::getDropdownName('glpi_locations', (int) $u->fields['locations_id']);
        }
        // «&nbsp;» y similares que devuelve getDropdownName cuando no hay valor
        return array_map(fn ($v) => is_string($v) ? trim(html_entity_decode($v), " \u{00A0}") : $v, $p);
    }

    /**
     * Datos de identificación de la entidad (Administración › Entidades): los de la entidad del acta
     * o, si no los tiene, los de la entidad superior más cercana que sí los tenga.
     *
     * @return array{nombre: string, nit: string, direccion: string, ciudad: string, departamento: string, pais: string, telefono: string, correo: string, web: string}
     */
    public static function datosEntidad(int $entidad): array
    {
        $vacio = ['nombre' => '', 'nit' => '', 'direccion' => '', 'ciudad' => '', 'departamento' => '', 'pais' => '', 'telefono' => '', 'correo' => '', 'web' => ''];
        $ent = new \Entity();
        $id = $entidad;
        for ($n = 0; $n < 20 && $id >= 0 && $ent->getFromDB($id); $n++) {
            $f = $ent->fields;
            if (trim((string) ($f['address'] ?? '')) !== '' || trim((string) ($f['registration_number'] ?? '')) !== '') {
                return [
                    'nombre'       => trim((string) $f['name']),
                    'nit'          => trim((string) ($f['registration_number'] ?? '')),
                    'direccion'    => trim(preg_replace('/\s+/u', ' ', (string) ($f['address'] ?? '')) ?? ''),
                    'ciudad'       => trim((string) ($f['town'] ?? '')),
                    'departamento' => trim((string) ($f['state'] ?? '')),
                    'pais'         => trim((string) ($f['country'] ?? '')),
                    'telefono'     => trim((string) ($f['phonenumber'] ?? '')),
                    'correo'       => trim((string) ($f['email'] ?? '')),
                    'web'          => trim((string) ($f['website'] ?? '')),
                ];
            }
            if ($id === 0) {
                break;
            }
            $id = (int) $f['entities_id'];
        }
        return $vacio;
    }

    /** Dirección de la sede (entidad) en una línea: «dirección, ciudad». */
    public static function direccionEntidad(int $entidad): string
    {
        $d = self::datosEntidad($entidad);
        return implode(', ', array_filter([$d['direccion'], $d['ciudad']]));
    }

    /** Pie de página con la identificación de la entidad: «NIT … · dirección, ciudad · Tel. …». */
    public static function pieEntidad(int $entidad): string
    {
        $d = self::datosEntidad($entidad);
        return implode('   ·   ', array_filter([
            $d['nit'] !== '' ? 'NIT ' . $d['nit'] : '',
            implode(', ', array_filter([$d['direccion'], $d['ciudad'], $d['departamento']])),
            $d['telefono'] !== '' ? 'Tel. ' . $d['telefono'] : '',
        ]));
    }

    /** Activos asignados en GLPI a un usuario (todos los tipos asignables). */
    public static function activosAsignados(int $users_id): array
    {
        /** @var \DBmysql $DB */
        /** @var array $CFG_GLPI */
        global $DB, $CFG_GLPI;

        $activos = [];
        foreach ($CFG_GLPI['assignable_types'] ?? [] as $itemtype) {
            $item = getItemForItemtype($itemtype);
            if (!$item || !$item::canView() || !$DB->fieldExists($item::getTable(), 'users_id')) {
                continue;
            }
            $where = ['users_id' => $users_id];
            if ($item->maybeDeleted()) {
                $where['is_deleted'] = 0;
            }
            if ($item->maybeTemplate()) {
                $where['is_template'] = 0;
            }
            if ($item->isEntityAssign()) {
                $where += getEntitiesRestrictCriteria($item::getTable(), '', '', $item->maybeRecursive());
            }
            $orden = $DB->fieldExists($item::getTable(), 'name') ? 'name' : 'id';
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $item::getTable(), 'WHERE' => $where, 'ORDER' => $orden]) as $row) {
                $fila = self::leerActivo($itemtype, (int) $row['id']);
                if ($fila !== null) {
                    $fila['clave'] = $itemtype . '#' . $row['id'];
                    $fila['completo'] = trim($fila['serial']) !== '' && trim($fila['otherserial']) !== '';
                    $activos[] = $fila;
                }
            }
        }
        return $activos;
    }

    // ------------------------------------------------------------------
    // Verificación
    // ------------------------------------------------------------------

    /**
     * Verifica la integridad del acta guardada:
     *  - la huella corresponde al contenido canónico guardado;
     *  - el contenido canónico corresponde a la cabecera y a los ítems guardados.
     *
     * @return array{valida: bool, motivos: string[]}
     */
    public function verificarIntegridad(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $motivos  = [];
        $canonico = (string) $this->fields['contenido_canonico'];
        if (!hash_equals((string) $this->fields['huella_sha256'], hash('sha256', $canonico))) {
            $motivos[] = __('La huella no corresponde al contenido guardado.', 'actasentrega');
        }

        $doc = json_decode($canonico, true);
        if (!is_array($doc)) {
            $motivos[] = __('El contenido guardado está dañado.', 'actasentrega');
            return ['valida' => false, 'motivos' => $motivos];
        }

        $items = iterator_to_array($DB->request([
            'FROM'  => ActaItem::getTable(),
            'WHERE' => ['plugin_actasentrega_actas_id' => $this->getID()],
        ]), false);

        // Las personas se toman del contenido firmado (sus datos en GLPI pueden cambiar después);
        // los identificadores, la cabecera y los activos, de las tablas.
        $reconstruido = ActaBuilder::canonico([
            'version'       => (int) ($doc['version'] ?? 1),
            'numero'        => $this->fields['numero'],
            'tipo'          => $this->fields['tipo'],
            'fecha'         => $doc['fecha'] ?? '',
            'entidad'       => (int) $this->fields['entities_id'],
            'entrega'       => ['id' => (int) $this->fields['users_id_entrega']] + ($doc['entrega'] ?? []),
            'recibe'        => ['id' => (int) $this->fields['users_id_recibe']] + ($doc['recibe'] ?? []),
            'observaciones' => (string) $this->fields['observaciones'],
            'accesorios'    => (string) ($this->fields['accesorios'] ?? ''),
            'activos'       => $items,
        ]);
        if (!hash_equals($canonico, $reconstruido)) {
            $motivos[] = __('Los datos del acta o de sus activos fueron modificados en la base de datos.', 'actasentrega');
        }
        return ['valida' => $motivos === [], 'motivos' => $motivos];
    }

    /** Datos de las personas tal como quedaron en el contenido firmado del acta. */
    public static function personasFirmadas(array $fields): array
    {
        $doc = json_decode((string) ($fields['contenido_canonico'] ?? ''), true) ?: [];
        return ['entrega' => $doc['entrega'] ?? [], 'recibe' => $doc['recibe'] ?? []];
    }

    public static function urlVerificacion(string $numero, string $huella): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        return rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/actasentrega/front/verificar.php?'
            . http_build_query(['n' => $numero, 'h' => $huella]);
    }

    public static function registrarEvento(int $actas_id, string $accion, ?string $detalle = null): void
    {
        /** @var \DBmysql $DB */
        global $DB;
        $DB->insert('glpi_plugin_actasentrega_eventos', [
            'plugin_actasentrega_actas_id' => $actas_id,
            'users_id'      => (int) Session::getLoginUserID(),
            'accion'        => $accion,
            'detalle'       => $detalle !== null ? mb_substr($detalle, 0, 255) : null,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    public static function nombreUsuario(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $u = new User();
        return $u->getFromDB($id) ? $u->getFriendlyName() : '';
    }

    // ------------------------------------------------------------------
    // Interfaz
    // ------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof User && self::canView()) {
            $nb = 0;
            if ($_SESSION['glpishow_count_on_tabs']) {
                $nb = countElementsInTable(self::getTable(), [
                    'OR' => ['users_id_recibe' => $item->getID(), 'users_id_entrega' => $item->getID()],
                ]);
            }
            return self::createTabEntry(__('Actas', 'actasentrega'), $nb, $item::class, self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof User) {
            self::mostrarParaUsuario($item);
        }
        return true;
    }

    public static function mostrarParaUsuario(User $user): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $actas = iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['OR' => ['users_id_recibe' => $user->getID(), 'users_id_entrega' => $user->getID()]],
            'ORDER' => 'id DESC',
        ]), false);

        TemplateRenderer::getInstance()->display('@actasentrega/user_tab.html.twig', [
            'user'          => $user,
            'activos'       => self::activosAsignados($user->getID()),
            'actas'         => $actas,
            'tipos'         => self::getTipos(),
            'estados'       => self::getEstados(),
            'puede_generar' => self::canCreate(),
            'form_url'      => self::getFormURL(),
            'dropdown_anterior' => User::dropdown([
                'name'    => 'users_id_anterior',
                'right'   => 'all',
                'used'    => [$user->getID()],
                'display' => false,
                'width'   => '100%',
            ]),
        ]);
    }

    public function showForm($ID, array $options = [])
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$this->getFromDB($ID)) {
            return false;
        }
        $this->check($ID, READ);

        $items = iterator_to_array($DB->request([
            'FROM'  => ActaItem::getTable(),
            'WHERE' => ['plugin_actasentrega_actas_id' => $ID],
        ]), false);
        foreach ($items as &$it) {
            $it['detalle'] = (array) ActaBuilder::detalle($it['detalle'] ?? '');
        }
        unset($it);
        $eventos = iterator_to_array($DB->request([
            'FROM'  => 'glpi_plugin_actasentrega_eventos',
            'WHERE' => ['plugin_actasentrega_actas_id' => $ID],
            'ORDER' => 'id ASC',
        ]), false);
        foreach ($eventos as &$ev) {
            $ev['usuario'] = $ev['users_id'] > 0 ? self::nombreUsuario((int) $ev['users_id'])
                : ($ev['accion'] === 'verificacion' ? __('Público (QR)', 'actasentrega') : __('Sistema', 'actasentrega'));
        }
        unset($ev);

        $firma  = Firma::deActa($ID);
        $firmas = Firma::resumen($this->fields);

        TemplateRenderer::getInstance()->display('@actasentrega/acta_form.html.twig', [
            'acta'         => $this->fields,
            'items'        => $items,
            'eventos'      => $eventos,
            'tipos'        => self::getTipos(),
            'estados'      => self::getEstados(),
            'entrega'      => self::nombreUsuario((int) $this->fields['users_id_entrega']),
            'recibe'       => self::nombreUsuario((int) $this->fields['users_id_recibe']),
            'personas'     => self::personasFirmadas($this->fields),
            'etiquetas'    => ActaBuilder::DETALLE,
            'tecnico'      => self::nombreUsuario((int) $this->fields['users_id_tecnico']),
            'integridad'   => $this->verificarIntegridad(),
            'firma'        => $firma,
            'firmas'       => $firmas,
            // Solo firmas aceptadas: un rechazo no cuenta como firma
            'num_firmas'   => count(array_filter($firmas, fn ($f) => ($f['firma']['decision'] ?? '') === Firma::ACEPTADA)),
            'firmante'     => self::nombreUsuario(Firma::firmantePendienteId($this->fields) ?: Firma::firmanteId($this->fields)),
            'url_firma'    => Firma::urlFirma($ID),
            'url_qr'       => Firma::urlFirma($ID) . '&origen=qr',
            'qr_svg'       => $this->fields['estado'] === self::ESTADO_GENERADA ? Qr::svg(Firma::urlFirma($ID) . '&origen=qr') : '',
            'estado_url'   => $GLOBALS['CFG_GLPI']['root_doc'] . '/plugins/actasentrega/front/estado.php?id=' . $ID,
            'puede_editar' => self::canUpdate(),
            'transiciones' => self::TRANSICIONES[$this->fields['estado']] ?? [],
            'form_url'     => self::getFormURL(),
            'url_verificacion' => self::urlVerificacion($this->fields['numero'], $this->fields['huella_sha256']),
            'doc_url'      => $this->fields['documents_id'] > 0
                ? Document::getFormURLWithID((int) $this->fields['documents_id']) : '',
            // Pendiente: borrador con marca de agua; firmada: el PDF definitivo
            'pdf_url'      => $GLOBALS['CFG_GLPI']['root_doc'] . '/plugins/actasentrega/front/descargar.php?id=' . $ID,
            'pdf_firmado'  => $this->fields['documents_id'] > 0 && !in_array($this->fields['estado'], [self::ESTADO_GENERADA, self::ESTADO_RECHAZADA], true),
        ]);
        return true;
    }

    // ------------------------------------------------------------------
    // Tarea automática (Configuración › Acciones automáticas › recordatorios)
    // ------------------------------------------------------------------

    public static function cronInfo($name)
    {
        return $name === 'recordatorios' ? Notificaciones::cronInfo() : [];
    }

    public static function cronRecordatorios(\CronTask $task)
    {
        return Notificaciones::cronRecordatorios($task);
    }

    // ------------------------------------------------------------------
    // Autogestión: cada usuario consulta y descarga sus propias actas
    // ------------------------------------------------------------------

    /** ¿Puede el usuario de la sesión ver esta acta? Gestores con derecho READ, o una de las partes del acta. */
    public function puedeVerPropia(): bool
    {
        $yo = (int) Session::getLoginUserID();
        if ($yo <= 0 || $this->isNewItem()) {
            return false;
        }
        if (self::canView() && Session::haveAccessToEntity((int) $this->fields['entities_id'])) {
            return true;
        }
        return in_array($yo, [(int) $this->fields['users_id_recibe'], (int) $this->fields['users_id_entrega']], true);
    }

    /** Actas en las que participa un usuario (recibe o entrega). */
    public static function actasDeUsuario(int $users_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $actas = iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['OR' => ['users_id_recibe' => $users_id, 'users_id_entrega' => $users_id]],
            'ORDER' => 'id DESC',
        ]), false);
        foreach ($actas as &$a) {
            $a['activos'] = iterator_to_array($DB->request([
                'FROM'  => ActaItem::getTable(),
                'WHERE' => ['plugin_actasentrega_actas_id' => $a['id']],
            ]), false);
            $a['rol'] = (int) $a['users_id_recibe'] === $users_id ? 'recibe' : 'entrega';
            $pendiente = Firma::firmantePendienteId($a);
            $a['me_toca_firmar'] = $pendiente === $users_id;
            $a['pendiente_de']   = $pendiente > 0 ? self::nombreUsuario($pendiente) : '';
            // La firma propia del usuario (si firmó), para el botón «Firmada»
            $a['firma'] = null;
            foreach (Firma::firmas((int) $a['id']) as $f) {
                if ((int) $f['users_id'] === $users_id) {
                    $a['firma'] = $f;
                }
            }
        }
        unset($a);
        return $actas;
    }

    /** Envía el PDF del acta tras comprobar el acceso; registra la descarga en la bitácora. */
    /**
     * Envía el PDF del acta tras comprobar el acceso; registra la descarga en la bitácora.
     *
     * - Acta firmada (o anulada después de firmarse): el PDF definitivo con las firmas y su anexo.
     * - Acta pendiente o rechazada (o anulada sin firmar): un borrador con marca de agua, generado
     *   al vuelo y sin guardar, para revisarlo antes de firmar.
     * - Constancia (&constancia=1): solo existen en actas firmadas antes de la v2.0.0.
     */
    public function enviarPdf(bool $constancia = false, bool $vista_firma = false, string $rol = Firma::ROL_USUARIO): void
    {
        $nombre = $this->fields['numero'];
        $estado = $this->fields['estado'];

        if (!$constancia && in_array($estado, [self::ESTADO_GENERADA, self::ESTADO_RECHAZADA], true)) {
            $this->enviarBorrador($vista_firma);
            return;
        }
        if (!$constancia && $estado === self::ESTADO_FIRMADA && (int) $this->fields['documents_id'] <= 0) {
            // El PDF firmado no se pudo generar al completar las firmas: se intenta de nuevo
            $this->generarPdfFirmado();
        }
        if (!$constancia && (int) $this->fields['documents_id'] <= 0) {
            $this->enviarBorrador($vista_firma);
            return;
        }

        $documents_id = (int) $this->fields['documents_id'];
        if ($constancia) {
            $rol = $rol === Firma::ROL_CONTRAPARTE ? Firma::ROL_CONTRAPARTE : Firma::ROL_USUARIO;
            $documents_id = (int) (Firma::deActa($this->getID(), $rol)['documents_id'] ?? 0);
            $nombre      .= $rol === Firma::ROL_CONTRAPARTE ? '-constancia-firma-2' : '-constancia-firma';
        }
        $doc = new Document();
        if ($documents_id <= 0 || !$doc->getFromDB($documents_id)) {
            throw new \Glpi\Exception\Http\NotFoundHttpException();
        }
        $ruta = GLPI_DOC_DIR . '/' . $doc->fields['filepath'];
        if (!is_file($ruta) || !is_readable($ruta)) {
            throw new \Glpi\Exception\Http\NotFoundHttpException();
        }
        self::registrarEvento($this->getID(), $constancia ? 'descarga_constancia' : ($vista_firma ? 'revision_usuario' : 'descarga'));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $nombre . '.pdf"');
        header('Content-Length: ' . filesize($ruta));
        header('X-Content-Type-Options: nosniff');
        readfile($ruta);
    }

    /** Borrador con marca de agua, generado al vuelo (no se guarda). */
    private function enviarBorrador(bool $vista_firma): void
    {
        $marca = match ($this->fields['estado']) {
            self::ESTADO_RECHAZADA => 'RECHAZADA · SIN VALIDEZ',
            self::ESTADO_ANULADA   => 'ANULADA · SIN VALIDEZ',
            default                => 'BORRADOR · PENDIENTE DE FIRMA',
        };
        $pdf = PdfRenderer::render(
            $this->datosPdf(),
            (string) $this->fields['huella_sha256'],
            self::urlVerificacion($this->fields['numero'], $this->fields['huella_sha256']),
            null,
            ['marca' => $marca, 'firmas' => $this->firmasParaPdf()]
        );
        self::registrarEvento($this->getID(), $vista_firma ? 'revision_usuario' : 'vista_borrador');
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $this->fields['numero'] . '-borrador.pdf"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
    }

    /**
     * Genera y guarda el PDF definitivo del acta firmada: firmas dibujadas sobre sus líneas y anexo con
     * la evidencia de cada firma. Lo vincula al acta, a las personas y a los activos.
     *
     * @return int id del documento, o 0 si no se pudo
     */
    public function generarPdfFirmado(): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($this->fields['estado'] !== self::ESTADO_FIRMADA) {
            return 0;
        }
        try {
            $pdf = PdfRenderer::render(
                $this->datosPdf(),
                (string) $this->fields['huella_sha256'],
                self::urlVerificacion($this->fields['numero'], $this->fields['huella_sha256']),
                null,
                ['firmas' => $this->firmasParaPdf(), 'anexo' => $this->anexoFirmas()]
            );
            $documents_id = self::guardarPdf(
                $pdf,
                $this->fields['numero'] . '.pdf',
                sprintf('%s %s (firmada)', self::getTipos()[$this->fields['tipo']] ?? '', $this->fields['numero']),
                (int) $this->fields['entities_id'],
                'SHA-256 del acta: ' . $this->fields['huella_sha256']
            );
            // documents_id y huella_pdf son inmutables para update(): solo se escriben aquí, una vez
            $DB->update(self::getTable(), ['documents_id' => $documents_id, 'huella_pdf' => hash('sha256', $pdf)], ['id' => $this->getID()]);

            $vinculos = [[\GlpiPlugin\Actasentrega\Acta::class, $this->getID()], [User::class, (int) $this->fields['users_id_entrega']], [User::class, (int) $this->fields['users_id_recibe']]];
            foreach ($DB->request(['FROM' => ActaItem::getTable(), 'WHERE' => ['plugin_actasentrega_actas_id' => $this->getID()]]) as $i) {
                $vinculos[] = [$i['itemtype'], (int) $i['items_id']];
            }
            self::vincularDocumento($documents_id, $vinculos);
            self::registrarEvento($this->getID(), 'pdf_firmado', 'documento ' . $documents_id);
            $this->getFromDB($this->getID());
            return $documents_id;
        } catch (Throwable $e) {
            self::registrarEvento($this->getID(), 'error', 'PDF firmado: ' . $e->getMessage());
            return 0;
        }
    }

    /** Datos del acta para el PDF, tal como quedaron al generarla (personas del contenido sellado). */
    public function datosPdf(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $activos = [];
        foreach ($DB->request(['FROM' => ActaItem::getTable(), 'WHERE' => ['plugin_actasentrega_actas_id' => $this->getID()], 'ORDER' => 'id ASC']) as $i) {
            $item = getItemForItemtype($i['itemtype']);
            $i['tipo_activo'] = $item ? $item::getTypeName(1) : $i['itemtype'];
            $i['detalle'] = ActaBuilder::detalle($i['detalle'] ?? '');
            $activos[] = $i;
        }
        $personas = self::personasFirmadas($this->fields);
        return [
            'tipo'          => $this->fields['tipo'],
            'numero'        => $this->fields['numero'],
            'fecha'         => $this->fields['fecha_generacion'],
            'entidad'       => (int) $this->fields['entities_id'],
            'entrega'       => $personas['entrega'],
            'recibe'        => $personas['recibe'],
            'observaciones' => (string) $this->fields['observaciones'],
            'accesorios'    => (string) ($this->fields['accesorios'] ?? ''),
            'activos'       => $activos,
        ];
    }

    /** Firmas aceptadas por parte del acta («entrega» / «recibe»), para estamparlas en el PDF. */
    private function firmasParaPdf(): array
    {
        $r = [];
        foreach (Firma::firmas($this->getID()) as $rol => $f) {
            if ($f['decision'] !== Firma::ACEPTADA) {
                continue;
            }
            $r[Firma::parteDeRol((string) $this->fields['tipo'], $rol)] = [
                'imagen' => (string) ($f['firma_imagen'] ?? ''),
                'fecha'  => (string) $f['fecha'],
            ];
        }
        return $r;
    }

    /** Evidencia de cada firma para el anexo del PDF firmado. */
    private function anexoFirmas(): array
    {
        $bloques = [];
        $n = 0;
        foreach (Firma::firmas($this->getID()) as $rol => $f) {
            if ($f['decision'] !== Firma::ACEPTADA) {
                continue;
            }
            $n++;
            $ev = json_decode((string) $f['evidencia'], true) ?: [];
            $filas = [
                'Firmante'              => trim(($ev['usuario_nombre'] ?? '') . ' (' . ($ev['usuario_login'] ?? '') . ')'),
                'Correo'                => $ev['usuario_correo'] ?? '',
                'Fecha y hora'          => trim(($ev['fecha_local'] ?? '') . '   ·   ' . ($ev['fecha_iso'] ?? ''), ' ·'),
                'Autenticación'         => $ev['metodo_autenticacion'] ?? '',
                'Dirección IP'          => trim(($ev['ip'] ?? '') . (($ev['ip_reenviada'] ?? '') !== '' ? '   ·   reenviada por proxy: ' . $ev['ip_reenviada'] : '')),
                'Navegador'             => $ev['navegador'] ?? '',
                'Cómo se firmó'         => ($ev['canal'] ?? '') === Firma::CANAL_QR
                    ? 'En persona: escaneó el código QR con su teléfono' : 'Enlace recibido por correo o desde «Mis actas»',
                'Texto aceptado'        => 'Versión ' . $f['texto_version'] . ' · SHA-256 ' . $f['texto_sha256'],
                'Firma dibujada'        => isset($ev['firma_puntos'])
                    ? sprintf('%d trazos, %d puntos · imagen SHA-256 %s', $ev['firma_trazos'] ?? 0, $ev['firma_puntos'], $ev['firma_imagen_sha256'] ?? '') : 'No',
                'Huella del acta'       => (string) $f['huella_acta'],
                'Sello de la evidencia' => (string) $f['evidencia_sha256'],
            ];
            $parte = Firma::parteDeRol((string) $this->fields['tipo'], $rol) === 'entrega' ? 'Entrega' : 'Recibe';
            $bloques[] = ['titulo' => sprintf('Firma %d · %s', $n, $parte), 'filas' => $filas];
        }
        return $bloques;
    }

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => 1,
            'table'         => self::getTable(),
            'field'         => 'numero',
            'name'          => __('Número', 'actasentrega'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 2,
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 3,
            'table'         => self::getTable(),
            'field'         => 'tipo',
            'name'          => __('Tipo', 'actasentrega'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 4,
            'table'         => self::getTable(),
            'field'         => 'estado',
            'name'          => __('Estado', 'actasentrega'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 5,
            'table'         => self::getTable(),
            'field'         => 'fecha_generacion',
            'name'          => __('Fecha', 'actasentrega'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 6,
            'table'         => 'glpi_users',
            'field'         => 'name',
            'linkfield'     => 'users_id_recibe',
            'name'          => __('Recibe', 'actasentrega'),
            'datatype'      => 'dropdown',
            'right'         => 'all',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 7,
            'table'         => 'glpi_users',
            'field'         => 'name',
            'linkfield'     => 'users_id_entrega',
            'name'          => __('Entrega', 'actasentrega'),
            'datatype'      => 'dropdown',
            'right'         => 'all',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 8,
            'table'         => self::getTable(),
            'field'         => 'huella_sha256',
            'name'          => __('Huella SHA-256', 'actasentrega'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => 80,
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => \Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];
        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        return match ($field) {
            'tipo'   => htmlspecialchars(self::getTipos()[$values[$field]] ?? $values[$field]),
            'estado' => htmlspecialchars(self::getEstados()[$values[$field]] ?? $values[$field]),
            default  => parent::getSpecificValueToDisplay($field, $values, $options),
        };
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;
        return match ($field) {
            'tipo'   => Dropdown::showFromArray($name, self::getTipos(), ['value' => $values[$field]] + $options),
            'estado' => Dropdown::showFromArray($name, self::getEstados(), ['value' => $values[$field]] + $options),
            default  => parent::getSpecificValueToSelect($field, $name, $values, $options),
        };
    }
}
