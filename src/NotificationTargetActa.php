<?php

/**
 * Destinatarios y etiquetas de los correos de actas (Configuración › Notificaciones).
 * GLPI la encuentra por convención de nombre: NotificationTarget + nombre de la clase del elemento.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use Notification;
use NotificationTarget;
use User;

class NotificationTargetActa extends NotificationTarget
{
    /** Destinatarios propios del plugin (tipo Notification::USER_TYPE). */
    public const FIRMANTE = 7301;
    public const TECNICO  = 7302;

    public const EV_POR_FIRMAR   = 'por_firmar';
    public const EV_RECORDATORIO = 'recordatorio';
    public const EV_FIRMADA      = 'firmada';
    public const EV_RECHAZADA    = 'rechazada';

    public function getEvents()
    {
        return [
            self::EV_POR_FIRMAR   => __('Acta pendiente de firma (enlace al usuario)', 'actasentrega'),
            self::EV_RECORDATORIO => __('Recordatorio de acta pendiente de firma', 'actasentrega'),
            self::EV_FIRMADA      => __('Acta firmada electrónicamente', 'actasentrega'),
            self::EV_RECHAZADA    => __('Acta rechazada por un firmante', 'actasentrega'),
        ];
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::FIRMANTE, __('Persona que firma el acta (a quien le toca; con el acta firmada, las dos)', 'actasentrega'));
        $this->addTarget(self::TECNICO, __('Técnico que generó el acta', 'actasentrega'));
    }

    public function addSpecificTargets($data, $options)
    {
        if ((int) $data['type'] !== Notification::USER_TYPE || !$this->obj instanceof Acta) {
            return;
        }
        $ids = match ((int) $data['items_id']) {
            self::FIRMANTE => self::firmantes($this->obj->fields),
            self::TECNICO  => [(int) $this->obj->fields['users_id_tecnico']],
            default        => [],
        };
        foreach ($ids as $users_id) {
            $this->agregarUsuario($users_id);
        }
    }

    /**
     * Destinatarios «Persona que firma»: a quien le toca firmar si el acta está pendiente;
     * si ya está firmada, las dos personas que firmaron; si fue rechazada, quien la rechazó.
     *
     * @return int[]
     */
    public static function firmantes(array $f): array
    {
        $firmas = Firma::firmas((int) $f['id']);
        foreach ($firmas as $firma) {
            if ($firma['decision'] === Firma::RECHAZADA) {
                return [(int) $firma['users_id']];
            }
        }
        $pendiente = Firma::rolPendiente($f, $firmas);
        if ($pendiente !== null) {
            return [Firma::idDeRol($f, $pendiente)];
        }
        $ids = array_map(fn ($x) => (int) $x['users_id'], array_values($firmas));
        return $ids !== [] ? $ids : [Firma::firmanteId($f)];
    }

    /**
     * Agrega al usuario sin exigir que tenga perfil en la entidad del acta: quien firma puede ser un
     * usuario de autoservicio creado por SSO en otra entidad. Se comprueba que esté activo y tenga correo.
     */
    private function agregarUsuario(int $users_id): void
    {
        $user = new User();
        if ($users_id <= 0 || !$user->getFromDB($users_id) || $user->isDeleted() || !$user->fields['is_active']) {
            return;
        }
        $email = (string) $user->getDefaultEmail();
        if ($email === '') {
            return;
        }
        $this->addToRecipientsList([
            'name'     => $user->getFriendlyName(),
            'email'    => $email,
            'language' => (string) ($user->fields['language'] ?? ''),
        ]);
    }

    public function addDataForTemplate($event, $options = [])
    {
        /** @var \DBmysql $DB */
        global $DB;

        $f     = $this->obj->fields;
        $tipos = Acta::getTipos();

        $this->data['##acta.numero##']        = (string) $f['numero'];
        $this->data['##acta.tipo##']          = (string) ($tipos[$f['tipo']] ?? $f['tipo']);
        $this->data['##acta.tipo_minuscula##'] = mb_strtolower((string) ($tipos[$f['tipo']] ?? $f['tipo']));
        $this->data['##acta.fecha##']         = \Html::convDateTime((string) $f['fecha_generacion']);
        $this->data['##acta.estado##']        = (string) (Acta::getEstados()[$f['estado']] ?? $f['estado']);
        // Según el momento: a quien le toca firmar, quien rechazó, o las dos personas que firmaron
        $this->data['##acta.firmante##']      = implode(' y ', array_map(fn ($id) => Acta::nombreUsuario($id), self::firmantes($f)));
        $this->data['##acta.tecnico##']       = Acta::nombreUsuario((int) $f['users_id_tecnico']);
        $this->data['##acta.entrega##']       = Acta::nombreUsuario((int) $f['users_id_entrega']);
        $this->data['##acta.recibe##']        = Acta::nombreUsuario((int) $f['users_id_recibe']);
        $this->data['##acta.huella##']        = (string) $f['huella_sha256'];
        $this->data['##acta.url_firma##']     = Firma::urlFirma((int) $f['id']);
        $this->data['##acta.url_ficha##']     = rtrim((string) $GLOBALS['CFG_GLPI']['url_base'], '/')
            . '/plugins/actasentrega/front/acta.form.php?id=' . (int) $f['id'];
        $this->data['##acta.dias##']          = (string) max(0, (int) floor((time() - strtotime((string) $f['fecha_generacion'])) / 86400));

        $firma = Firma::deActa((int) $f['id']);
        $fechas = array_map(fn ($x) => (string) $x['fecha'], Firma::firmas((int) $f['id']));
        $ultima = $firma && $firma['decision'] === Firma::RECHAZADA ? (string) $firma['fecha'] : ($fechas !== [] ? max($fechas) : '');
        $this->data['##acta.fecha_firma##']    = $ultima !== '' ? \Html::convDateTime($ultima) : '';
        $this->data['##acta.motivo_rechazo##'] = $firma && $firma['decision'] === Firma::RECHAZADA ? (string) $firma['motivo'] : '';

        $this->data['activos'] = [];
        foreach ($DB->request(['FROM' => ActaItem::getTable(), 'WHERE' => ['plugin_actasentrega_actas_id' => (int) $f['id']]]) as $i) {
            $this->data['activos'][] = [
                '##activo.nombre##'     => (string) $i['nombre'],
                '##activo.modelo##'     => trim($i['fabricante'] . ' ' . $i['modelo']),
                '##activo.serial##'     => (string) $i['serial'],
                '##activo.inventario##' => (string) $i['otherserial'],
                '##activo.estado##'     => (string) $i['estado_fisico'],
            ];
        }
        $this->data['##acta.cantidad_activos##'] = (string) count($this->data['activos']);

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public function getTags()
    {
        $tags = [
            'acta.numero'           => __('Número', 'actasentrega'),
            'acta.tipo'             => __('Tipo', 'actasentrega'),
            'acta.tipo_minuscula'   => __('Tipo (minúscula)', 'actasentrega'),
            'acta.fecha'            => __('Fecha', 'actasentrega'),
            'acta.estado'           => __('Estado', 'actasentrega'),
            'acta.firmante'         => __('Persona que firma (a quien le toca, quien rechazó o quienes firmaron)', 'actasentrega'),
            'acta.tecnico'          => __('Técnico que generó', 'actasentrega'),
            'acta.entrega'          => __('Entrega', 'actasentrega'),
            'acta.recibe'           => __('Recibe', 'actasentrega'),
            'acta.huella'           => __('Huella SHA-256', 'actasentrega'),
            'acta.url_firma'        => __('Enlace para revisar y firmar', 'actasentrega'),
            'acta.url_ficha'        => __('Enlace a la ficha del acta', 'actasentrega'),
            'acta.dias'             => __('Días desde la generación', 'actasentrega'),
            'acta.fecha_firma'      => __('Fecha de firma o rechazo', 'actasentrega'),
            'acta.motivo_rechazo'   => __('Motivo del rechazo', 'actasentrega'),
            'acta.cantidad_activos' => __('Cantidad de activos', 'actasentrega'),
            'activo.nombre'         => __('Activo: nombre', 'actasentrega'),
            'activo.modelo'         => __('Activo: fabricante y modelo', 'actasentrega'),
            'activo.serial'         => __('Activo: número de serie', 'actasentrega'),
            'activo.inventario'     => __('Activo: número de inventario', 'actasentrega'),
            'activo.estado'         => __('Activo: estado físico', 'actasentrega'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList([
            'tag'     => 'activos',
            'label'   => __('Activos del acta', 'actasentrega'),
            'value'   => false,
            'foreach' => true,
        ]);
        asort($this->tag_descriptions);
    }
}
