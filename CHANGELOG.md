# Historial de versiones

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/). El proyecto usa [versionado semántico](https://semver.org/lang/es/).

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
