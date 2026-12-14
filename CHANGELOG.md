# Historial de versiones

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/). El proyecto usa [versionado semántico](https://semver.org/lang/es/).

## [2.0.0] — en desarrollo

Versión mayor: cambia la forma de firmar. Quien actualice desde la 1.x debe tener en cuenta:
- Las actas requieren **dos firmas electrónicas** (usuario y la otra parte); las pendientes de la 1.x también pasan a esperar la segunda.
- El PDF del acta **ya no se genera al crearla**, sino al quedar firmada. Las actas firmadas antes conservan su PDF y sus constancias.
- Se retiró «Marcar como firmada en papel».
- Mientras dure el desarrollo, la versión lleva el sufijo `-dev.N`, que sube con cada cambio de base de datos para que GLPI ofrezca «Actualizar».


### Agregado
- **Firma presencial por QR** en la ficha del acta: el usuario lo escanea con su propio teléfono. La ficha consulta el estado (`front/estado.php`) y se recarga sola al firmar o rechazar.
- **Firma dibujada** (dedo, lápiz o mouse): la imagen JPEG y el trazo (x, y, t) quedan sellados en la evidencia; la constancia muestra la firma y el canal (enlace o QR). Texto legal versión 2026-12-04.
- En el teléfono, al abrir el enlace o el QR, la **ventana de firma se abre sola a pantalla completa** con la caja de firma; el PDF queda como enlace opcional.
- **Doble firma**: después del usuario firma la otra parte (quien entrega en entregas y traslados; TI que recibe en devoluciones), con el mismo proceso por enlace o QR. Al firmar el usuario, la contraparte recibe el aviso por correo; el acta queda «firmada» solo con las dos firmas y cualquiera de los dos puede rechazarla con motivo. Cada firma tiene su evidencia sellada y su constancia. Texto legal versión 2026-12-11 con el texto de la segunda firma. Los recordatorios se cuentan de nuevo para la segunda persona.
- **Diseño configurable** del acta (`front/config.php`, engranaje en Configuración › Complementos): logo PNG/JPG, color principal, color de los encabezados de tabla, nombre de la organización y texto del pie, con vista previa en PDF. Se guarda en la configuración de GLPI; el logo, en la carpeta de archivos del plugin. Solo afecta a los PDF que se generen después.

- **Cargo y dependencia desde Microsoft Entra ID** (opcional, en la configuración del plugin): al generar el acta se consultan el cargo (jobTitle) y el departamento (department) de cada persona en Microsoft Graph, con una app de Entra con el permiso User.Read.All. El secreto se guarda cifrado con la llave de GLPI. Botón «Probar Entra con mi usuario». Con el permiso Organization.Read.All, si el nombre de la organización de la configuración está vacío, el encabezado usa el **nombre de la organización en Microsoft 365** (se renueva una vez al día).

### Cambiado
- **Ubicación** de las personas: la dirección de la entidad de GLPI (Administración › Entidades); si la entidad no la tiene, la localización del usuario.
- **Dependencia**: ya no se toma del primer grupo de GLPI (que puede ser un grupo de permisos), sino de Entra ID o de la Categoría del usuario.
- **Pie de página**: si el texto de la configuración está vacío, se arma con la identificación de la entidad (NIT, dirección y teléfono).
- **El PDF del acta se genera solo cuando la firman las dos partes**, con las firmas dibujadas sobre sus líneas, la fecha de cada firma y un **anexo con la evidencia** (firmante, fecha, autenticación, IP, navegador, canal, texto aceptado y sello). Mientras está pendiente, quienes firman revisan un **borrador con marca de agua** generado al vuelo, que no se guarda. Reemplaza las constancias de firma separadas (las de actas anteriores siguen disponibles).
- Método de autenticación en la evidencia: cuando un plugin de SSO (como samlSSO) abre la sesión sin registrar el método, se usa el del usuario en GLPI (con samlSSO: «Inicio de sesión único SAML»). También se reconoce el método OAuth de GLPI 12. Antes salía «Desconocido».
- Las especificaciones técnicas de cada activo se presentan en **bloques uniformes** (título y valor) en una cuadrícula de tres columnas, en lugar de un párrafo en la columna «Tipo».

### Eliminado
- «Marcar como firmada en papel»: el acta queda firmada solo con las firmas electrónicas.
- Constancia de firma en PDF por cada firma (`ConstanciaRenderer`): su contenido pasa al anexo del PDF firmado.

### Base de datos
- `glpi_plugin_actasentrega_firmas`: columnas `canal`, `firma_imagen`, `firma_trazo` y `rol` (usuario o contraparte; las firmas anteriores quedan como usuario). La clave única pasa de `plugin_actasentrega_actas_id` a `acta_rol` (acta y rol).

## [1.1.0] — 2026-12-01

### Agregado
- Compatibilidad con **GLPI 12** (y se mantiene GLPI 11) con un solo código: `src/Compat.php` y clases base en `src/Base/`.
- **Firma electrónica** del usuario desde un enlace (`front/firmar.php`): vista del PDF, ventana con las implicaciones legales y laborales, casilla de aceptación y confirmación; opción «No estoy de acuerdo» con motivo.
- Evidencia de cada firma sellada con SHA-256 (tabla `glpi_plugin_actasentrega_firmas`) y **constancia de firma en PDF** guardada en Documentos.
- Estado **rechazada** (solo lo asigna el usuario; luego se anula y se genera una nueva acta).
- Notificaciones de GLPI: acta por firmar, recordatorio, firmada y rechazada, con plantillas editables.
- Acción automática **recordatorios** (cada N días, máximo 5 por acta).
- Ficha del acta: bloque «Firma del usuario», copiar enlace y reenviar por correo.
- «Mis actas»: botón «Revisar y firmar» y aviso de pendientes.
- Verificación pública: fecha de la firma y control de la evidencia.

### Cambiado
- «Marcar como firmada» pasa a ser «Marcar como firmada en papel», con confirmación.
- La cobertura del panel no cuenta las actas rechazadas.

## [1.0.0] — 2026-11-08

Primera versión estable, entregada como resultado del proyecto de grado.

### Agregado
- Manual de usuario (`docs/manual_usuario.md`).
- Guía de instalación, actualización y desinstalación (`docs/guia_instalacion.md`).
- Licencia y términos de uso (`docs/licencia_y_terminos.md`).
- Política de soporte y canales de contacto (`SOPORTE.md`).
- Este historial de versiones.

### Cambiado
- Versión 1.0.0. Sin cambios en la base de datos respecto de 0.2.1.

## [0.2.1] — 2026-11-03

### Agregado
- Restricciones CHECK sobre el tipo, el estado y el consecutivo de la tabla de actas, instaladas mediante una migración que las crea solo si no existen.

## [0.2.0] — 2026-11-02

### Agregado
- Especificaciones técnicas de los activos (tipo de equipo, procesador, RAM, almacenamiento, sistema operativo, IP y pantalla) en la pestaña, la ficha y el PDF.
- Cargo, dependencia y ubicación de quien entrega y quien recibe.
- Accesorios entregados.
- Versión del contenido canónico, para seguir verificando las actas generadas con 0.1.0.

## [0.1.0] — 2026-10-31

### Agregado
- Generación de actas de entrega, devolución y traslado desde la ficha del usuario, con consecutivo anual por tipo.
- Validación de consistencia inventario–acta antes de generar.
- Contenido canónico, huella SHA-256, PDF con código QR y verificación pública con datos mínimos.
- Inmutabilidad: estados generada → firmada → anulada, con motivo obligatorio y bitácora.
- Historial de actas en la ficha de cada activo.
- Derechos por perfil.
- Panel de gestión con indicadores, pendientes por antigüedad, cobertura, filtros y exportación CSV.
- «Mis actas» en la interfaz simplificada.
- Pruebas unitarias (PHPUnit y ejecutor mínimo) y ambiente Docker.
