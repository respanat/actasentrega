# Soporte — Actas de entrega para GLPI

## Contacto

| Canal | Uso |
|---|---|
| **Issues de GitHub**: <https://github.com/respanat/actasentrega/issues> | Reporte de errores, solicitudes de mejora y preguntas de uso. Es el canal principal |
| **Correo institucional**: <respanat@unicartagena.edu.co> | Consultas que no deban publicarse en el repositorio, por ejemplo las que involucran datos de una organización |
| **Repositorio**: <https://github.com/respanat/actasentrega> | Código fuente, versiones y documentación actualizada |

Responsable: Ramiro Alfonso España Tejada, autor del complemento.

## Cómo reportar un error

Para que el problema se pueda reproducir, incluya en el issue:

1. Versión del complemento (Configuración › Complementos), de GLPI, de PHP y de la base de datos.
2. Pasos exactos que llevan al error y qué esperaba que ocurriera.
3. Mensaje de error en pantalla y, si existe, el contenido relacionado de `files/_log/php-errors.log` de GLPI.
4. Capturas de pantalla, **sin datos personales reales** (use datos de prueba o tápelos).

No publique contraseñas, números de identificación, datos personales ni secretos de aplicaciones (por ejemplo, el de la app de Microsoft Entra ID) en los issues: el repositorio es público.

## Alcance del soporte

- **Versiones cubiertas:** la versión 2.0.x del complemento sobre GLPI 11.0.x y 12.0.x. La 1.x no recibe más cambios; se recomienda actualizar a la 2.0 (ver el [historial de versiones](CHANGELOG.md)).
- **Incluye:** corrección de errores del complemento, orientación sobre instalación, actualización y uso, y evaluación de solicitudes de mejora.
- **No incluye:** errores de GLPI o de su configuración, personalizaciones a la medida ni recuperación de datos tras una desinstalación sin copia de seguridad.
- **Tiempo de respuesta:** soporte de buena fe, sin acuerdo de nivel de servicio. Se procura responder los issues en un plazo de cinco días hábiles.

## Antes de pedir ayuda

Revise la sección *Solución de problemas* de la [Guía de instalación](docs/guia_instalacion.md) y las *Preguntas frecuentes* del [Manual de usuario](docs/manual_usuario.md).
