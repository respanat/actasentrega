<?php

/**
 * Firma electrónica del acta por parte del usuario (sin papel).
 *
 * El usuario abre el enlace que recibe por correo, ve el acta, pulsa «Firmar», lee las implicaciones
 * legales y laborales y confirma. Se guarda una evidencia sellada con SHA-256: quién (cuenta autenticada
 * en GLPI), cuándo, desde dónde (IP y navegador), cómo (método de autenticación), qué firmó (huella del
 * acta y del PDF) y qué texto aceptó (versión, texto completo y su huella). Con eso se emite una
 * constancia en PDF, al estilo del «registro de auditoría» de los servicios de firma comerciales.
 *
 * Quién firma: el usuario de la ficha, es decir, quien recibe en entregas y traslados, y quien
 * devuelve en devoluciones. El técnico que genera el acta ya queda identificado en ella.
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

use Session;
use Throwable;
use User;

final class Firma
{
    public const TABLA     = 'glpi_plugin_actasentrega_firmas';
    public const ACEPTADA  = 'aceptada';
    public const RECHAZADA = 'rechazada';

    /** Cómo llegó el usuario a la página de firma. */
    public const CANAL_ENLACE = 'enlace';
    public const CANAL_QR     = 'qr';

    /** Usuario que debe firmar el acta. */
    public static function firmanteId(array $fields): int
    {
        return ($fields['tipo'] ?? '') === ActaBuilder::TIPO_DEVOLUCION
            ? (int) ($fields['users_id_entrega'] ?? 0)
            : (int) ($fields['users_id_recibe'] ?? 0);
    }

    public static function urlFirma(int $actas_id): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        return rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/actasentrega/front/firmar.php?id=' . $actas_id;
    }

    /** Decisión registrada para el acta (aceptada o rechazada), o null si aún no hay. */
    public static function deActa(int $actas_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;
        if (!$DB->tableExists(self::TABLA)) {
            return null;
        }
        $fila = $DB->request(['FROM' => self::TABLA, 'WHERE' => ['plugin_actasentrega_actas_id' => $actas_id], 'LIMIT' => 1])->current();
        return $fila ?: null;
    }

    /** ¿Puede el usuario de la sesión firmar o rechazar esta acta ahora? */
    public static function puedeFirmar(Acta $acta): bool
    {
        return !$acta->isNewItem()
            && $acta->fields['estado'] === Acta::ESTADO_GENERADA
            && (int) Session::getLoginUserID() === self::firmanteId($acta->fields)
            && self::deActa($acta->getID()) === null;
    }

    /** Texto legal que corresponde a esta acta. */
    public static function textoLegal(Acta $acta): array
    {
        $anterior = '';
        if ($acta->fields['tipo'] === ActaBuilder::TIPO_TRASLADO) {
            $anterior = (string) (Acta::personasFirmadas($acta->fields)['entrega']['nombre'] ?? '');
        }
        return TextoLegal::para((string) $acta->fields['tipo'], $anterior);
    }

    /**
     * @param string $huella_vista huella del acta que tenía la página cuando el usuario pulsó confirmar
     * @return true|string true, o el motivo por el que no se registró
     */
    public static function aceptar(
        Acta $acta,
        string $huella_vista,
        string $version_texto,
        string $imagen = '',
        string $trazo = '',
        string $canal = self::CANAL_ENLACE
    ): true|string {
        $dibujo = FirmaDibujada::validar($imagen, $trazo);
        if (is_string($dibujo)) {
            return __($dibujo, 'actasentrega');
        }
        return self::registrar($acta, self::ACEPTADA, $huella_vista, $version_texto, '', $dibujo, $canal);
    }

    /** @return true|string */
    public static function rechazar(Acta $acta, string $huella_vista, string $motivo, string $canal = self::CANAL_ENLACE): true|string
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            return __('Indique el motivo por el que no está de acuerdo.', 'actasentrega');
        }
        return self::registrar($acta, self::RECHAZADA, $huella_vista, TextoLegal::VERSION, mb_substr($motivo, 0, 1000), null, $canal);
    }

    /**
     * @param array{imagen: string, trazo: string, puntos: int, trazos: int}|null $dibujo firma dibujada ya validada
     */
    private static function registrar(
        Acta $acta,
        string $decision,
        string $huella_vista,
        string $version_texto,
        string $motivo,
        ?array $dibujo = null,
        string $canal = self::CANAL_ENLACE
    ): true|string {
        $canal = $canal === self::CANAL_QR ? self::CANAL_QR : self::CANAL_ENLACE;
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::puedeFirmar($acta)) {
            return __('Esta acta ya no está pendiente de su firma.', 'actasentrega');
        }
        if (!hash_equals((string) $acta->fields['huella_sha256'], strtolower(trim($huella_vista)))) {
            return __('El acta que usted revisó no coincide con la registrada. Recargue la página y revísela de nuevo.', 'actasentrega');
        }
        if ($decision === self::ACEPTADA && $version_texto !== TextoLegal::VERSION) {
            return __('El texto de aceptación cambió mientras revisaba. Recargue la página y léalo de nuevo.', 'actasentrega');
        }
        $integridad = $acta->verificarIntegridad();
        if (!$integridad['valida']) {
            return __('El acta no supera la verificación de integridad; no puede firmarse. Avise a TI.', 'actasentrega');
        }

        $user = new User();
        $user->getFromDB((int) Session::getLoginUserID());
        $texto = TextoLegal::textoPlano(self::textoLegal($acta));

        $evidencia = self::evidencia($acta, $user, $decision, $texto, $motivo, $dibujo, $canal);
        $sello     = hash('sha256', self::json($evidencia));

        $DB->beginTransaction();
        try {
            $DB->insert(self::TABLA, [
                'plugin_actasentrega_actas_id' => $acta->getID(),
                'decision'             => $decision,
                'users_id'             => $user->getID(),
                'fecha'                => $evidencia['fecha_local'],
                'ip'                   => $evidencia['ip'],
                'ip_reenviada'         => $evidencia['ip_reenviada'],
                'user_agent'           => $evidencia['navegador'],
                'metodo_autenticacion' => $evidencia['metodo_autenticacion'],
                'huella_acta'          => $evidencia['huella_acta'],
                'huella_pdf'           => $evidencia['huella_pdf'],
                'texto_version'        => TextoLegal::VERSION,
                'texto_aceptado'       => $texto,
                'texto_sha256'         => $evidencia['texto_sha256'],
                'motivo'               => $motivo,
                'evidencia'            => self::json($evidencia),
                'evidencia_sha256'     => $sello,
                'canal'                => $canal,
                'firma_imagen'         => $dibujo['imagen'] ?? null,
                'firma_trazo'          => $dibujo['trazo'] ?? null,
            ]);
            $ok = $acta->update([
                'id'             => $acta->getID(),
                'estado'         => $decision === self::ACEPTADA ? Acta::ESTADO_FIRMADA : Acta::ESTADO_RECHAZADA,
                '_desde_firma'   => true,
                '_detalle_firma' => $decision === self::ACEPTADA
                    ? sprintf('firma electrónica%s · IP %s · sello %s', $canal === self::CANAL_QR ? ' (QR en el teléfono)' : '', $evidencia['ip'], substr($sello, 0, 16))
                    : 'rechazada por el usuario: ' . $motivo,
            ]);
            if (!$ok) {
                throw new \RuntimeException('No se pudo cambiar el estado del acta.');
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            return __('No se pudo registrar su respuesta. Intente de nuevo o avise a TI.', 'actasentrega');
        }

        $acta->getFromDB($acta->getID());

        // Constancia en PDF (solo para firmas). Si falla, la firma ya es válida: queda en la bitácora.
        if ($decision === self::ACEPTADA) {
            try {
                $pdf = ConstanciaRenderer::render($acta, self::deActa($acta->getID()));
                $documents_id = Acta::guardarPdf(
                    $pdf,
                    $acta->fields['numero'] . '-constancia-firma.pdf',
                    sprintf(__('Constancia de firma %s', 'actasentrega'), $acta->fields['numero']),
                    (int) $acta->fields['entities_id'],
                    'Sello de evidencia SHA-256: ' . $sello
                );
                Acta::vincularDocumento($documents_id, [[Acta::class, $acta->getID()], [User::class, $user->getID()]]);
                $DB->update(self::TABLA, ['documents_id' => $documents_id], ['plugin_actasentrega_actas_id' => $acta->getID()]);
            } catch (Throwable $e) {
                Acta::registrarEvento($acta->getID(), 'error', 'constancia de firma: ' . $e->getMessage());
            }
        }

        Notificaciones::avisar($acta, $decision === self::ACEPTADA ? NotificationTargetActa::EV_FIRMADA : NotificationTargetActa::EV_RECHAZADA);
        return true;
    }

    /** Evidencia de la firma. Todo lo que entra aquí queda sellado con SHA-256. */
    public static function evidencia(
        Acta $acta,
        User $user,
        string $decision,
        string $texto,
        string $motivo,
        ?array $dibujo = null,
        string $canal = self::CANAL_ENLACE
    ): array {
        $ahora = new \DateTimeImmutable('now');
        $ev = [
            'acta'                 => (string) $acta->fields['numero'],
            'decision'             => $decision,
            'usuario_id'           => $user->getID(),
            'usuario_login'        => (string) ($user->fields['name'] ?? ''),
            'usuario_nombre'       => $user->getFriendlyName(),
            'usuario_correo'       => (string) $user->getDefaultEmail(),
            'fecha_local'          => $_SESSION['glpi_currenttime'] ?? $ahora->format('Y-m-d H:i:s'),
            'fecha_iso'            => $ahora->format(DATE_ATOM),
            'ip'                   => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'ip_reenviada'         => mb_substr((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), 0, 255),
            'navegador'            => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            'metodo_autenticacion' => self::metodoAutenticacion(),
            'sesion'               => hash('sha256', (string) session_id()),
            'huella_acta'          => (string) $acta->fields['huella_sha256'],
            'huella_pdf'           => (string) $acta->fields['huella_pdf'],
            'texto_version'        => TextoLegal::VERSION,
            'texto_sha256'         => hash('sha256', $texto),
            'motivo'               => $motivo,
            'canal'                => $canal,
        ];
        if ($dibujo !== null) {
            // La imagen y el trazo quedan en sus columnas; la evidencia sella su huella
            $ev['firma_imagen_sha256'] = hash('sha256', (string) base64_decode($dibujo['imagen']));
            $ev['firma_trazo_sha256']  = hash('sha256', $dibujo['trazo']);
            $ev['firma_puntos']        = $dibujo['puntos'];
            $ev['firma_trazos']        = $dibujo['trazos'];
        }
        return $ev;
    }

    /** Comprueba que la evidencia guardada no fue alterada. */
    public static function evidenciaIntegra(array $firma): bool
    {
        $ev = json_decode((string) $firma['evidencia'], true);
        return is_array($ev)
            && hash_equals((string) $firma['evidencia_sha256'], hash('sha256', self::json($ev)))
            && hash_equals((string) $firma['texto_sha256'], hash('sha256', (string) $firma['texto_aceptado']))
            && ($ev['huella_acta'] ?? '') === $firma['huella_acta']
            && ($ev['ip'] ?? '') === $firma['ip']
            && ($ev['decision'] ?? '') === $firma['decision']
            && (int) ($ev['usuario_id'] ?? 0) === (int) $firma['users_id']
            && self::dibujoIntegro($ev, $firma);
    }

    /** La imagen y el trazo guardados corresponden a las huellas selladas (o no hay firma dibujada en ninguno de los dos). */
    private static function dibujoIntegro(array $ev, array $firma): bool
    {
        $imagen = (string) ($firma['firma_imagen'] ?? '');
        $trazo  = (string) ($firma['firma_trazo'] ?? '');
        if (!isset($ev['firma_imagen_sha256'])) {
            return $imagen === '' && $trazo === '';
        }
        return hash_equals((string) $ev['firma_imagen_sha256'], hash('sha256', (string) base64_decode($imagen)))
            && hash_equals((string) ($ev['firma_trazo_sha256'] ?? ''), hash('sha256', $trazo));
    }

    public static function metodoAutenticacion(): string
    {
        $tipo = (int) ($_SESSION['glpiauthtype'] ?? 0);
        $nombres = [
            1 => 'Cuenta local de GLPI',
            2 => 'Servidor de correo',
            3 => 'Directorio LDAP',
            4 => 'Inicio de sesión único externo (SSO)',
            5 => 'CAS',
            6 => 'Certificado X.509',
            7 => 'API',
            8 => 'Cookie «recordarme»',
        ];
        $nombre = $nombres[$tipo] ?? 'Desconocido';
        // samlSSO (Microsoft Entra ID) inicia la sesión como autenticación externa
        if ($tipo === 4 && \Plugin::isPluginActive('samlsso')) {
            $nombre = 'Inicio de sesión único SAML (samlSSO / Microsoft Entra ID)';
        }
        return $nombre;
    }

    /** JSON canónico: claves ordenadas, sin escapar Unicode ni barras. */
    public static function json(array $d): string
    {
        ksort($d);
        return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
