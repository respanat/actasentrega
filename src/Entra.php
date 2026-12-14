<?php

/**
 * Datos de Microsoft Entra ID (Microsoft Graph): cargo y dependencia de las personas, y nombre de la organización.
 *
 * Opcional: se activa en la configuración del plugin con una app de Entra (credenciales de cliente)
 * que tenga el permiso de aplicación User.Read.All. Al generar un acta se consulta, para cada persona,
 * su cargo (jobTitle) y su departamento (department). Si Entra no responde o el usuario no existe,
 * se usan los campos de GLPI (Título y Categoría del usuario). Con el permiso Organization.Read.All,
 * además, el nombre de la organización para el encabezado del acta.
 *
 * El secreto se guarda cifrado con la llave de GLPI (GLPIKey).
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Actasentrega;

final class Entra
{
    public const CAMPOS = ['entra_activo', 'entra_tenant', 'entra_cliente', 'entra_secreto', 'entra_org', 'entra_org_fecha'];
    private const TIEMPO_MAX = 8;
    /** Los datos de la organización se guardan y se vuelven a consultar una vez al día. */
    private const VIGENCIA_ORG = 86400;

    private static ?string $token = null;

    /** @return array{entra_activo: string, entra_tenant: string, entra_cliente: string, entra_secreto: string} */
    public static function config(): array
    {
        $c = class_exists(\Config::class)
            ? (array) \Config::getConfigurationValues(Diseno::CONTEXTO, self::CAMPOS)
            : [];
        return [
            'entra_activo'  => (string) ($c['entra_activo'] ?? '0'),
            'entra_tenant'  => (string) ($c['entra_tenant'] ?? ''),
            'entra_cliente' => (string) ($c['entra_cliente'] ?? ''),
            'entra_secreto' => (string) ($c['entra_secreto'] ?? ''),
        ];
    }

    public static function activo(): bool
    {
        $c = self::config();
        return $c['entra_activo'] === '1' && $c['entra_tenant'] !== '' && $c['entra_cliente'] !== '' && $c['entra_secreto'] !== '';
    }

    /**
     * Valida y guarda la configuración. El secreto vacío conserva el anterior.
     *
     * @return string[] errores
     */
    public static function guardar(array $entrada): array
    {
        $guid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        $activo  = !empty($entrada['entra_activo']) ? '1' : '0';
        $tenant  = trim((string) ($entrada['entra_tenant'] ?? ''));
        $cliente = trim((string) ($entrada['entra_cliente'] ?? ''));
        $secreto = (string) ($entrada['entra_secreto'] ?? '');
        $errores = [];
        if ($tenant !== '' && preg_match($guid, $tenant) !== 1) {
            $errores[] = 'El ID del inquilino (tenant) de Entra debe ser un GUID.';
        }
        if ($cliente !== '' && preg_match($guid, $cliente) !== 1) {
            $errores[] = 'El ID de la aplicación (cliente) de Entra debe ser un GUID.';
        }
        if ($activo === '1' && ($tenant === '' || $cliente === '' || ($secreto === '' && self::config()['entra_secreto'] === ''))) {
            $errores[] = 'Para tomar el cargo y la dependencia de Entra ID se necesitan el inquilino, la aplicación y el secreto.';
        }
        if ($errores !== []) {
            return $errores;
        }
        $valores = ['entra_activo' => $activo, 'entra_tenant' => $tenant, 'entra_cliente' => $cliente];
        if ($secreto !== '') {
            $valores['entra_secreto'] = (new \GLPIKey())->encrypt($secreto);
        }
        // Con otra app o inquilino, el nombre de la organización se vuelve a consultar
        $valores['entra_org_fecha'] = '0';
        \Config::setConfigurationValues(Diseno::CONTEXTO, $valores);
        self::$token = null;
        return [];
    }

    /**
     * Cargo y departamento de un usuario de Entra, buscado por su UPN o su correo.
     *
     * @return array{cargo: string, dependencia: string}|null null si Entra no está activo o no lo encontró
     */
    public static function persona(\User $u): ?array
    {
        if (!self::activo()) {
            return null;
        }
        $claves = array_unique(array_filter([
            str_contains((string) $u->fields['name'], '@') ? (string) $u->fields['name'] : '',
            (string) $u->getDefaultEmail(),
        ]));
        foreach ($claves as $clave) {
            $r = self::consultar('/users/' . rawurlencode($clave) . '?$select=jobTitle,department');
            if (is_array($r)) {
                return ['cargo' => trim((string) ($r['jobTitle'] ?? '')), 'dependencia' => trim((string) ($r['department'] ?? ''))];
            }
        }
        return null;
    }

    /**
     * Nombre de la organización en Microsoft 365 (GET /organization). Necesita el permiso de aplicación
     * Organization.Read.All. Se guarda en la configuración y se renueva una vez al día, para no
     * consultar Microsoft cada vez que se abre un borrador.
     *
     * @param bool $renovar consultar ya, sin usar lo guardado
     * @return string nombre, o '' si Entra no está activo o no se pudo leer
     */
    public static function organizacion(bool $renovar = false): string
    {
        if (!self::activo()) {
            return '';
        }
        $c = \Config::getConfigurationValues(Diseno::CONTEXTO, ['entra_org', 'entra_org_fecha']);
        $guardado = (string) ($c['entra_org'] ?? '');
        $fecha    = (int) ($c['entra_org_fecha'] ?? 0);
        if (!$renovar && $fecha > 0 && time() - $fecha < self::VIGENCIA_ORG) {
            return $guardado;
        }
        $r = self::consultar('/organization?$select=displayName');
        $nombre = is_array($r) ? trim((string) ($r['value'][0]['displayName'] ?? '')) : '';
        if ($nombre === '' && $guardado !== '' && !$renovar) {
            // Microsoft no respondió: se conserva el último nombre leído
            $nombre = $guardado;
        }
        \Config::setConfigurationValues(Diseno::CONTEXTO, ['entra_org' => $nombre, 'entra_org_fecha' => (string) time()]);
        return $nombre;
    }

    /**
     * Prueba la conexión con un usuario.
     *
     * @return string resultado legible
     */
    public static function probar(string $clave): string
    {
        if (!self::activo()) {
            return 'Entra ID no está activo o le falta configuración.';
        }
        self::$token = null;
        if (self::token() === null) {
            return 'No se obtuvo el token: revise el inquilino, la aplicación y el secreto (y que el secreto no haya vencido).';
        }
        $r = self::consultar('/users/' . rawurlencode($clave) . '?$select=displayName,jobTitle,department');
        if (!is_array($r)) {
            return sprintf('Token correcto, pero no se pudo leer el usuario %s: revise que la app tenga el permiso de aplicación User.Read.All con consentimiento de administrador.', $clave);
        }
        $org = self::organizacion(true);
        return sprintf(
            'Conexión correcta. %s · Cargo: %s · Departamento: %s · Organización: %s',
            (string) ($r['displayName'] ?? $clave),
            ($r['jobTitle'] ?? '') !== '' ? $r['jobTitle'] : '(vacío en Entra)',
            ($r['department'] ?? '') !== '' ? $r['department'] : '(vacío en Entra)',
            $org !== '' ? $org : '(no se pudo leer: falta el permiso de aplicación Organization.Read.All)'
        );
    }

    private static function token(): ?string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        $c = self::config();
        $secreto = (string) (new \GLPIKey())->decrypt($c['entra_secreto']);
        $r = self::http(
            'https://login.microsoftonline.com/' . rawurlencode($c['entra_tenant']) . '/oauth2/v2.0/token',
            http_build_query([
                'grant_type'    => 'client_credentials',
                'client_id'     => $c['entra_cliente'],
                'client_secret' => $secreto,
                'scope'         => 'https://graph.microsoft.com/.default',
            ])
        );
        self::$token = is_array($r) && isset($r['access_token']) ? (string) $r['access_token'] : null;
        return self::$token;
    }

    private static function consultar(string $ruta): ?array
    {
        $token = self::token();
        return $token === null ? null : self::http('https://graph.microsoft.com/v1.0' . $ruta, null, $token);
    }

    /** Petición HTTPS con el proxy configurado en GLPI, si lo hay. */
    private static function http(string $url, ?string $post = null, ?string $token = null): ?array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        $cabeceras = ['Accept: application/json'];
        if ($token !== null) {
            $cabeceras[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIEMPO_MAX,
            CURLOPT_CONNECTTIMEOUT => self::TIEMPO_MAX,
            CURLOPT_HTTPHEADER     => $cabeceras,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        if (!empty($CFG_GLPI['proxy_name'])) {
            curl_setopt($ch, CURLOPT_PROXY, $CFG_GLPI['proxy_name'] . (!empty($CFG_GLPI['proxy_port']) ? ':' . $CFG_GLPI['proxy_port'] : ''));
        }
        $cuerpo = curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($cuerpo) || $codigo < 200 || $codigo >= 300) {
            return null;
        }
        $json = json_decode($cuerpo, true);
        return is_array($json) ? $json : null;
    }
}
