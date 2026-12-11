# Actas de entrega para GLPI

Plugin para **GLPI 11 y 12** que genera actas de **entrega, devolución y traslado** de activos tecnológicos a partir del inventario, con tres garantías que no ofrecen las alternativas existentes:

1. **Consistencia antes de generar.** El acta no se genera si el inventario no coincide: el activo debe estar asignado en GLPI a la persona correcta y tener número de serie y número de inventario.
2. **Integridad verificable.** Cada acta lleva una huella SHA-256 de su contenido, impresa en el PDF junto con un código QR que abre una página pública de verificación.
3. **Inmutabilidad.** Un acta generada no se modifica ni se elimina: solo se marca como firmada o se anula indicando el motivo. Todo queda en una bitácora.

Proyecto de grado — Programa de Ingeniería de Software, Universidad de Cartagena (2026-2). **Versión 1.1.0** ([historial de versiones](CHANGELOG.md)).

![Panel de gestión de actas](docs/img/11_panel_gestion.png)

## Funcionalidades

| Funcionalidad | Dónde |
|---|---|
| **Panel de gestión**: indicadores, pendientes de firma por antigüedad, cobertura de activos, listado con filtros y exportación CSV | Herramientas › Actas de entrega |
| **Mis actas** (autogestión): cada usuario ve y descarga solo sus actas | Interfaz simplificada › Plugins › Actas de entrega |
| Pestaña **Actas** en la ficha del usuario: activos asignados, generación y actas previas | Administración › Usuarios › *usuario* › Actas |
| Validación de consistencia inventario-acta (asignación, campos obligatorios, duplicados) | Al pulsar «Validar y generar acta» |
| Actas de entrega (AE-), devolución (AD-) y traslado (AT-) con consecutivo anual por tipo | Formulario de la pestaña |
| **PDF del acta solo al quedar firmada**: texto real, tabla de activos, las dos firmas dibujadas sobre sus líneas, huella SHA-256, QR y un anexo con la evidencia de cada firma. Mientras está pendiente se revisa un **borrador con marca de agua** que no se guarda | Gestión › Documentos, vinculado al acta, a las personas y a cada activo |
| Copia (snapshot) de los datos del activo en el momento del acta | El acta conserva lo entregado aunque el inventario cambie |
| **Especificaciones técnicas** de cada activo tomadas de GLPI: tipo de equipo, procesador, RAM, almacenamiento, sistema operativo, IP y tamaño de pantalla | Pestaña, ficha y PDF; entran a la huella |
| Cargo, dependencia y ubicación de quien entrega y quien recibe; accesorios entregados | Pestaña, ficha y PDF; entran a la huella |
| **Firma electrónica sin papel**: el usuario recibe un correo con el enlace, ve el acta, pulsa «Firmar», lee las implicaciones legales y laborales y confirma; o pulsa «No estoy de acuerdo» e indica el motivo | `front/firmar.php` (enlace del correo y «Mis actas») |
| **Evidencia sellada** de cada firma (cuenta autenticada, fecha, IP, navegador, método de autenticación, huella del acta y texto aceptado) en el **anexo del PDF firmado** | Ficha del acta, «Mis actas» y Gestión › Documentos |
| **Firma presencial por QR**: el usuario escanea el código de la ficha del acta con su teléfono; la ventana de firma se abre sola a pantalla completa y la ficha del técnico se actualiza al firmar | Ficha del acta › Firma del usuario |
| **Doble firma**: primero firma el usuario y después la otra parte (quien entrega, o TI en las devoluciones), que recibe el aviso por correo; el acta queda firmada con las dos firmas | Enlace del correo, QR de la ficha o «Mis actas» |
| **Firma dibujada** con el dedo, lápiz o mouse: imagen y trazo quedan sellados en la evidencia y la firma queda estampada en el PDF del acta | Ventana de firma |
| **Cargo y dependencia desde Microsoft Entra ID** (opcional) y **ubicación y pie de página desde la entidad** de GLPI (NIT, dirección, ciudad y teléfono) | Configuración del plugin · Administración › Entidades |
| **Diseño del acta configurable**: logo, color principal, color de los encabezados, nombre de la organización y texto del pie, con vista previa en PDF | Configuración › Complementos › Actas de entrega (engranaje) |
| **Correos** con las notificaciones de GLPI: acta por firmar, recordatorio, firmada y rechazada (plantillas editables) | Configuración › Notificaciones |
| **Recordatorios automáticos** de actas pendientes de firma | Configuración › Acciones automáticas › recordatorios |
| Estados: generada → firmada / rechazada → anulada (con motivo obligatorio) | Ficha del acta |
| Verificación de integridad interna y pública (sin sesión, datos mínimos) | Ficha del acta / `front/verificar.php` |
| Pestaña **Actas** en la ficha de cada activo: historial de movimientos | Activos › *activo* › Actas |
| Derechos por perfil: leer, generar, firmar/anular (no existe el derecho de borrar) | Administración › Perfiles › *perfil* › Actas de entrega |

## Requisitos

- GLPI 11.0.x o 12.0.x (probado en 11.0.11 y 12.0.1)
- Para los correos: notificaciones por correo activas en GLPI y la acción automática `queuednotification` en ejecución
- PHP 8.2 o superior
- MySQL 8 / MariaDB 10.5 o superior (las de la instancia de GLPI)
- Sin dependencias externas: el PDF y el QR usan la biblioteca TCPDF que ya incluye GLPI.

## Instalación

```bash
cd /ruta/de/glpi/plugins
git clone https://github.com/respanat/actasentrega.git actasentrega
```

La carpeta **debe llamarse `actasentrega`**. Luego, en GLPI: **Configuración › Complementos › Actas de entrega › Instalar › Activar**.
O por consola:

```bash
php bin/console plugin:install actasentrega --username=glpi
php bin/console plugin:activate actasentrega
```

El perfil Super-Admin recibe todos los derechos. Para otros perfiles: **Administración › Perfiles › *perfil* › Actas de entrega**.

### Actualizar desde una versión anterior

```bash
cd /ruta/de/glpi/plugins/actasentrega && git pull
```

Luego **Configuración › Complementos › Actas de entrega › Actualizar** (o `php bin/console plugin:install actasentrega --username=glpi` y `plugin:activate`).
La actualización agrega columnas y restricciones solo si faltan y no toca las actas existentes: las generadas con versiones anteriores se siguen verificando con su formato original (campo `version` del contenido canónico). Detalles en la [guía de instalación](docs/guia_instalacion.md).

### Ambiente de pruebas con Docker

```bash
docker compose up -d     # GLPI 11.0.11 + MariaDB 10.11 en http://localhost:8080
```

## Uso

1. En GLPI, asigne los activos al usuario (campo **Usuario** de cada activo).
2. Abra la ficha del usuario › pestaña **Actas**.
3. Elija el tipo de acta, marque los activos, indique su estado físico y pulse **Validar y generar acta**.
4. Si algo no cuadra con el inventario, el plugin lo explica y no genera nada. Si todo cuadra, abre la ficha del acta con su PDF.
5. El usuario recibe un correo con el enlace **Revisar y firmar el acta** (o escanea el QR de la ficha). Inicia sesión con su cuenta corporativa, revisa el borrador y firma dibujando su firma. Después recibe el aviso la otra parte, que hace lo mismo. Con las dos firmas se genera el PDF del acta. Si alguno no está de acuerdo, pulsa «No estoy de acuerdo» con el motivo.
6. El acta solo queda firmada con las firmas electrónicas (no hay firma en papel). Si hubo un error, **anúlela** con el motivo y genere una nueva.

### Firma electrónica

Firma quien recibe en entregas y traslados, y quien devuelve en devoluciones. Antes de confirmar, el usuario lee un texto con las implicaciones (Ley 527 de 1999 y Decreto 2364 de 2012 sobre firma electrónica; Código Sustantivo del Trabajo, art. 58 num. 3 y arts. 59 y 149; Ley 1581 de 2012). El texto tiene versión (`src/TextoLegal.php`) y se guarda completo con cada firma. **Es recomendable que el área jurídica o de talento humano lo revise antes de usarlo en producción.**

Cada firma guarda su evidencia en JSON canónico sellado con SHA-256; la ficha del acta y la verificación pública detectan si fue alterada. Es una firma electrónica, no una firma digital con certificado.

| Tipo | Entrega | Recibe | Regla de consistencia |
|---|---|---|---|
| Entrega | Técnico que genera | Usuario de la ficha | El activo ya está asignado al usuario en GLPI |
| Devolución | Usuario de la ficha | Técnico que genera | El activo sigue asignado al usuario en GLPI |
| Traslado | Custodio anterior | Usuario de la ficha | El activo ya fue reasignado al usuario en GLPI |

## Cómo funciona la huella

El plugin construye un **contenido canónico** del acta (número, tipo, fecha, entidad, personas, observaciones y los datos de cada activo, con claves y activos ordenados) y calcula su SHA-256. Esa huella:

- se imprime en el PDF y va dentro del QR;
- se guarda en la base de datos junto con el contenido canónico;
- se recalcula al verificar. Si alguien altera el PDF, la cabecera o los activos en la base de datos, la verificación lo detecta.

La huella **prueba integridad, no autoría**: no reemplaza una firma digital certificada (Ley 527 de 1999, arts. 6 a 8).

## Pruebas

```bash
composer install
composer test                         # PHPUnit
php tests/tools/mini-runner.php       # sin Composer ni internet
```

Resultados y casos de integración en [docs/pruebas.md](docs/pruebas.md).

## Documentación

- [Manual de usuario](docs/manual_usuario.md)
- [Guía de instalación](docs/guia_instalacion.md)
- [Licencia y términos de uso](docs/licencia_y_terminos.md)
- [Soporte](SOPORTE.md)
- [Requisitos](docs/requisitos.md)
- [Arquitectura y modelo de datos](docs/arquitectura.md)
- [Comparativa con complementos existentes](docs/comparativa.md)
- [Pruebas](docs/pruebas.md)

## Estructura

```
actasentrega/
├── setup.php            versión, requisitos, registro de pestañas, menú y ruta pública
├── hook.php             instalación y desinstalación (tablas y derechos)
├── src/
│   ├── ActaBuilder.php  lógica de dominio pura: validación, consecutivo, contenido canónico, huella
│   ├── Acta.php         modelo (CommonDBTM): generación, inmutabilidad, estados, verificación, vistas
│   ├── ActaItem.php     activos del acta (snapshot) e historial en la ficha del activo
│   ├── PdfRenderer.php  PDF con TCPDF, huella y QR
│   └── Profile.php      pestaña de derechos en el perfil
├── front/               acta.php (listado), acta.form.php (acciones), verificar.php (público)
├── templates/           vistas Twig
├── tests/               PHPUnit + mini-runner
└── docs/                requisitos, arquitectura, comparativa, pruebas, capturas
```

## Licencia

GPL-3.0-or-later. Ver [LICENSE](LICENSE) y [Licencia y términos de uso](docs/licencia_y_terminos.md).

## Autor y soporte

Ramiro Alfonso España Tejada — reporte errores o sugerencias en [Issues](https://github.com/respanat/actasentrega/issues) o escriba a respanat@unicartagena.edu.co. Alcance y tiempos en [SOPORTE.md](SOPORTE.md).
