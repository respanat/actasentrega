<?php

/**
 * Correos del plugin, enviados con el sistema de notificaciones de GLPI (Configuración › Notificaciones):
 * enlace para firmar, recordatorios, firma y rechazo. Las plantillas se crean al instalar y se pueden
 * editar después desde GLPI como cualquier otra.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use CronTask;
use Notification;
use Notification_NotificationTemplate;
use NotificationEvent;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;
use Session;
use User;

final class Notificaciones
{
    /** Parámetros por defecto de la tarea de recordatorios. */
    public const DIAS_ENTRE_RECORDATORIOS = 2;
    public const MAX_RECORDATORIOS        = 5;

    /**
     * Envía (o reenvía) al usuario el enlace para revisar y firmar el acta.
     * Con $mensajes, informa al técnico si el correo no podrá llegar.
     */
    public static function avisarPorFirmar(Acta $acta, bool $mensajes = true): bool
    {
        $firmante = new User();
        $pendiente = Firma::firmantePendienteId($acta->fields);
        if ($pendiente <= 0 || !$firmante->getFromDB($pendiente)) {
            return false;
        }
        $correo = (string) $firmante->getDefaultEmail();
        if ($correo === '') {
            if ($mensajes) {
                Session::addMessageAfterRedirect(sprintf(
                    __('%s no tiene correo en GLPI: no se le pudo enviar el enlace de firma. Puede firmar desde «Mis actas» o con el enlace %s', 'actasentrega'),
                    htmlspecialchars($firmante->getFriendlyName()),
                    htmlspecialchars(Firma::urlFirma($acta->getID()))
                ), false, WARNING);
            }
            return false;
        }
        if (!self::correoActivo()) {
            if ($mensajes) {
                Session::addMessageAfterRedirect(
                    __('Las notificaciones por correo de GLPI están desactivadas: el usuario no recibirá el enlace de firma. Actívelas en Configuración › Notificaciones.', 'actasentrega'),
                    false,
                    WARNING
                );
            }
            return false;
        }
        self::avisar($acta, NotificationTargetActa::EV_POR_FIRMAR);
        Acta::registrarEvento($acta->getID(), 'aviso_firma', 'enlace enviado a ' . $correo);
        if ($mensajes) {
            Session::addMessageAfterRedirect(sprintf(
                __('Se envió a %s (%s) el enlace para revisar y firmar el acta.', 'actasentrega'),
                htmlspecialchars($firmante->getFriendlyName()),
                htmlspecialchars($correo)
            ));
        }
        return true;
    }

    public static function avisar(Acta $acta, string $evento): void
    {
        if (self::correoActivo()) {
            NotificationEvent::raiseEvent($evento, $acta);
        }
    }

    public static function correoActivo(): bool
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        return !empty($CFG_GLPI['use_notifications']) && !empty($CFG_GLPI['notifications_mailing']);
    }

    // ------------------------------------------------------------------
    // Tarea automática: recordatorios de actas pendientes de firma
    // ------------------------------------------------------------------

    public static function cronInfo(): array
    {
        return [
            'description' => __('Recordar por correo las actas pendientes de firma', 'actasentrega'),
            'parameter'   => __('Días entre recordatorios', 'actasentrega'),
        ];
    }

    /**
     * Envía recordatorio de cada acta generada y sin firmar cuyo último aviso tenga al menos N días
     * (N = parámetro de la tarea). Se detiene tras MAX_RECORDATORIOS recordatorios por acta.
     *
     * @return int 1 si hizo algo, 0 si no había nada
     */
    public static function cronRecordatorios(CronTask $task): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::correoActivo()) {
            $task->log(__('Notificaciones por correo desactivadas en GLPI.', 'actasentrega'));
            return 0;
        }
        $dias   = max(1, (int) ($task->fields['param'] ?? self::DIAS_ENTRE_RECORDATORIOS));
        $limite = date('Y-m-d H:i:s', time() - $dias * 86400);
        $hechos = 0;

        $pendientes = $DB->request([
            'FROM'  => Acta::getTable(),
            'WHERE' => ['estado' => Acta::ESTADO_GENERADA, 'fecha_generacion' => ['<=', $limite]],
        ]);
        foreach ($pendientes as $fila) {
            $avisos = iterator_to_array($DB->request([
                'SELECT' => ['accion', 'date_creation'],
                'FROM'   => 'glpi_plugin_actasentrega_eventos',
                'WHERE'  => ['plugin_actasentrega_actas_id' => $fila['id'], 'accion' => ['aviso_firma', 'recordatorio']],
                'ORDER'  => 'id DESC',
            ]), false);
            // Se cuentan los recordatorios desde el último aviso: con la firma parcial, la contraparte
            // recibe su propio aviso y vuelve a empezar la cuenta.
            $recordatorios = 0;
            foreach ($avisos as $a) {
                if ($a['accion'] === 'aviso_firma') {
                    break;
                }
                $recordatorios++;
            }
            $ultimo        = $avisos[0]['date_creation'] ?? $fila['fecha_generacion'];
            if ($recordatorios >= self::MAX_RECORDATORIOS || $ultimo > $limite) {
                continue;
            }
            $acta = new Acta();
            $firmante = new User();
            if (
                !$acta->getFromDB((int) $fila['id'])
                || !$firmante->getFromDB(Firma::firmantePendienteId($acta->fields))
                || (string) $firmante->getDefaultEmail() === ''
            ) {
                continue;
            }
            NotificationEvent::raiseEvent(NotificationTargetActa::EV_RECORDATORIO, $acta);
            Acta::registrarEvento($acta->getID(), 'recordatorio', sprintf('recordatorio %d de %d', $recordatorios + 1, self::MAX_RECORDATORIOS));
            $task->addVolume(1);
            $hechos++;
        }
        $task->log(sprintf(__('%d recordatorio(s) enviado(s).', 'actasentrega'), $hechos));
        return $hechos > 0 ? 1 : 0;
    }

    // ------------------------------------------------------------------
    // Instalación de plantillas y notificaciones
    // ------------------------------------------------------------------

    /** Crea las plantillas y notificaciones que falten (no toca las que el administrador ya editó). */
    public static function instalar(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $destinos = [
            NotificationTargetActa::EV_POR_FIRMAR   => [NotificationTargetActa::FIRMANTE],
            NotificationTargetActa::EV_RECORDATORIO => [NotificationTargetActa::FIRMANTE],
            NotificationTargetActa::EV_FIRMADA      => [NotificationTargetActa::FIRMANTE, NotificationTargetActa::TECNICO],
            NotificationTargetActa::EV_RECHAZADA    => [NotificationTargetActa::TECNICO],
        ];

        foreach (self::plantillas() as $evento => $p) {
            $existe = $DB->request([
                'FROM'  => Notification::getTable(),
                'WHERE' => ['itemtype' => Acta::class, 'event' => $evento],
                'LIMIT' => 1,
            ])->current();
            if ($existe) {
                continue;
            }

            $template = new NotificationTemplate();
            $templates_id = $template->add([
                'name'     => $p['nombre'],
                'itemtype' => Acta::class,
                'comment'  => 'Plugin Actas de entrega',
            ]);
            if (!$templates_id) {
                continue;
            }
            (new NotificationTemplateTranslation())->add([
                'notificationtemplates_id' => $templates_id,
                'language'                 => '',
                'subject'                  => $p['asunto'],
                'content_text'             => $p['texto'],
                'content_html'             => $p['html'],
            ]);

            $notification = new Notification();
            $notifications_id = $notification->add([
                'name'         => $p['nombre'],
                'entities_id'  => 0,
                'is_recursive' => 1,
                'is_active'    => 1,
                'itemtype'     => Acta::class,
                'event'        => $evento,
                'comment'      => 'Plugin Actas de entrega',
            ]);
            if (!$notifications_id) {
                continue;
            }
            (new Notification_NotificationTemplate())->add([
                'notifications_id'         => $notifications_id,
                'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                'notificationtemplates_id' => $templates_id,
            ]);
            foreach ($destinos[$evento] as $destino) {
                (new NotificationTarget())->add([
                    'notifications_id' => $notifications_id,
                    'type'             => Notification::USER_TYPE,
                    'items_id'         => $destino,
                ]);
            }
        }
    }

    public static function desinstalar(): void
    {
        (new Notification())->deleteByCriteria(['itemtype' => Acta::class], true);
        (new NotificationTemplate())->deleteByCriteria(['itemtype' => Acta::class], true);
    }

    /** Contenido inicial de los correos (editable luego en GLPI). */
    public static function plantillas(): array
    {
        $activos_html = '<table style="border-collapse:collapse;width:100%;font-size:13px;margin:12px 0">'
            . '<tr style="background:#eef2f7"><th align="left" style="padding:6px">Activo</th><th align="left" style="padding:6px">Modelo</th>'
            . '<th align="left" style="padding:6px">Serie</th><th align="left" style="padding:6px">Estado</th></tr>'
            . '##FOREACHactivos##<tr><td style="padding:6px;border-top:1px solid #e3e8ef">##activo.nombre##</td>'
            . '<td style="padding:6px;border-top:1px solid #e3e8ef">##activo.modelo##</td>'
            . '<td style="padding:6px;border-top:1px solid #e3e8ef">##activo.serial##</td>'
            . '<td style="padding:6px;border-top:1px solid #e3e8ef">##activo.estado##</td></tr>##ENDFOREACHactivos##</table>';
        $activos_txt = "##FOREACHactivos##- ##activo.nombre## · ##activo.modelo## · serie ##activo.serial## · ##activo.estado##\n##ENDFOREACHactivos##";
        $boton = fn (string $texto, string $color = '#206bc4') => '<p style="margin:20px 0"><a href="##acta.url_firma##" '
            . 'style="background:' . $color . ';color:#ffffff;padding:12px 22px;border-radius:6px;text-decoration:none;font-weight:bold;display:inline-block">'
            . $texto . '</a></p>';
        $envoltura = fn (string $cuerpo) => '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1d273b;max-width:640px">'
            . $cuerpo . '<p style="font-size:12px;color:#667382;margin-top:24px">Acta ##acta.numero## · huella SHA-256 ##acta.huella##</p></div>';

        return [
            NotificationTargetActa::EV_POR_FIRMAR => [
                'nombre' => 'Actas de entrega: acta pendiente de firma',
                'asunto' => 'Acta ##acta.numero## lista para su firma',
                'html'   => $envoltura(
                    '<p>Hola, ##acta.firmante##:</p>'
                    . '<p>TI generó el acta de <b>##acta.tipo_minuscula##</b> <b>##acta.numero##</b> con los siguientes activos:</p>'
                    . $activos_html
                    . '<p>Revísela y, si todo coincide, fírmela electrónicamente. Si algo no coincide, pulse «No estoy de acuerdo» e indique el motivo.</p>'
                    . $boton('Revisar y firmar el acta')
                    . '<p style="font-size:12px;color:#667382">Se le pedirá iniciar sesión con su cuenta corporativa. Generada por ##acta.tecnico## el ##acta.fecha##.</p>'
                ),
                'texto' => "Hola, ##acta.firmante##:\n\nTI generó el acta de ##acta.tipo_minuscula## ##acta.numero## con estos activos:\n"
                    . $activos_txt
                    . "\nRevísela y fírmela en: ##acta.url_firma##\n\nGenerada por ##acta.tecnico## el ##acta.fecha##.",
            ],
            NotificationTargetActa::EV_RECORDATORIO => [
                'nombre' => 'Actas de entrega: recordatorio de firma',
                'asunto' => 'Recordatorio: el acta ##acta.numero## sigue pendiente de su firma',
                'html'   => $envoltura(
                    '<p>Hola, ##acta.firmante##:</p>'
                    . '<p>El acta de <b>##acta.tipo_minuscula##</b> <b>##acta.numero##</b> lleva ##acta.dias## día(s) pendiente de su firma.</p>'
                    . $activos_html
                    . $boton('Revisar y firmar el acta', '#f59f00')
                ),
                'texto' => "Hola, ##acta.firmante##:\n\nEl acta ##acta.numero## lleva ##acta.dias## día(s) pendiente de su firma.\n"
                    . $activos_txt . "\nFírmela en: ##acta.url_firma##",
            ],
            NotificationTargetActa::EV_FIRMADA => [
                'nombre' => 'Actas de entrega: acta firmada',
                'asunto' => 'Acta ##acta.numero## firmada',
                'html'   => $envoltura(
                    '<p>El acta de <b>##acta.tipo_minuscula##</b> <b>##acta.numero##</b> fue firmada electrónicamente por '
                    . '<b>##acta.firmante##</b> el ##acta.fecha_firma##.</p>'
                    . $activos_html
                    . '<p>El acta firmada, con la evidencia de las firmas en su anexo, queda disponible en «Mis actas» y en Gestión › Documentos de GLPI.</p>'
                    . '<p style="margin:20px 0"><a href="##acta.url_firma##" style="color:#206bc4">Ver el acta</a></p>'
                ),
                'texto' => "El acta ##acta.numero## fue firmada electrónicamente por ##acta.firmante## el ##acta.fecha_firma##.\n"
                    . $activos_txt . "\nVer el acta: ##acta.url_firma##",
            ],
            NotificationTargetActa::EV_RECHAZADA => [
                'nombre' => 'Actas de entrega: acta rechazada por el usuario',
                'asunto' => 'Acta ##acta.numero## rechazada por ##acta.firmante##',
                'html'   => $envoltura(
                    '<p><b>##acta.firmante##</b> no estuvo de acuerdo con el acta de ##acta.tipo_minuscula## <b>##acta.numero##</b> '
                    . '(##acta.fecha_firma##).</p>'
                    . '<p style="background:#fff4e5;border-left:4px solid #f59f00;padding:10px 12px"><b>Motivo:</b> ##acta.motivo_rechazo##</p>'
                    . $activos_html
                    . '<p>Revise el inventario, anule esta acta y genere una nueva.</p>'
                    . '<p style="margin:20px 0"><a href="##acta.url_ficha##" style="background:#206bc4;color:#ffffff;padding:12px 22px;border-radius:6px;'
                    . 'text-decoration:none;font-weight:bold;display:inline-block">Abrir el acta en GLPI</a></p>'
                ),
                'texto' => "##acta.firmante## no estuvo de acuerdo con el acta ##acta.numero##.\nMotivo: ##acta.motivo_rechazo##\n"
                    . $activos_txt . "\nAbrir el acta: ##acta.url_ficha##",
            ],
        ];
    }
}
