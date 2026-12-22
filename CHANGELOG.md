# Changelog

## 0.0.6

### Features

- La versión de la extensión aparece solo en la cabecera del panel.
- Utils pide confirmación antes de vaciar los logs de PHP 7.4 y 8.4.
- PHP CS Fixer y Rector avisan del riesgo y piden confirmación antes de modificar el código.
- PHP CS Fixer y Rector piden confirmación para sobrescribir la configuración existente.
- Las plantillas de PHP CS Fixer y Rector incluyen reglas personalizadas con sus identificadores de Sonar.
- Rector elimina fragmentos XML comentados.

### Solved Issues

- Todas las confirmaciones de acciones se muestran en diálogos modales.
- La cabecera «GVHidra Extension» muestra la versión incluso cuando VS Code agrupa la vista con el panel.
- Rector procesa el proyecto desde la raíz en lugar de limitarse a `fuentes`.
- Rector admite hasta 15 minutos por lote paralelo.
- Las previsualizaciones de PHP CS Fixer y Rector muestran la ruta al inicio y al final.
- Las plantillas y los selectores de ambas herramientas excluyen `rector.php` y `.php-cs-fixer.php`.

## 0.0.5

### Features

- PHP CS Fixer: previsualización por proyecto y fichero con selector.
- Rector: refactorización del proyecto y creación de rector.php.
- Rector: previsualización y refactorización por proyecto y fichero.
- SVN: borrado de tags desde URL.

### Solved Issues

- Rector: retirada la etiqueta de extensión en la cabecera.
- PHP CS Fixer: configuración desde la raíz del proyecto.
- PHP CS Fixer: plantilla actualizada y exclusiones compartidas con Rector.
- Rector: exclusión de doc, bbdd y ficheros ocultos.
- Rector: etiqueta Previsualizar y exclusión de rutas ocultas e ignoradas en el selector.
- SVN: etiqueta de borrado y distribución de botones corregidas.

## 0.0.4

### Features

- Codex: actualización de am-marketplace desde la terminal.
- Codex: listado de skills instaladas.

### Solved Issues

- Codex: comando válido al actualizar marketplaces.
- Codex: selección del ejecutable registrado y de la arquitectura correcta.
- Estilo Primary en Fix project e Instalar skills del am-marketplace.
- Documentation: URL del manual actualizada.
- Documentadas las dependencias de Bash y la compatibilidad con WSL y Linux.
- SVN: reseteo de credenciales globales visible en la terminal.

## 0.0.3

### Features

- Git y SVN: último tag visible al escribir uno nuevo.
- Utils: vaciado de logs PHP.
- Utils: botones de logs agrupados y Zone.Identifier al final.

### Solved Issues

- Git: credenciales válidas tras redirecciones de URLs con o sin .git.
- Git y SVN: solicitud de credenciales al descargar proyectos con o sin repositorio activo.
- PHP CS Fixer: exclusión de wscomun, jasper y custom.
- PHP CS Fixer: mayor tiempo de espera en procesos paralelos.
- PHP CS Fixer: respeto de las exclusiones al corregir el proyecto.
- Utils: exclusión de templates_c al borrar Zone.Identifier.
- Etiquetas de botones unificadas.
- PHP CS Fixer: cierre del aviso de configuración con cualquier tecla.
- PHP CS Fixer: configuración válida del espaciado de argumentos con nombre.

## 0.0.2

### Features

- Docker Container: gestión de contenedores.
- Utils: limpieza de Zone.Identifier y acceso a logs PHP.
- Git y SVN: último tag como placeholder.
- Changelog.

### Solved Issues

- Se excluyen las instrucciones del proyecto del VSIX.

## 0.0.1

### Features

- Panel de herramientas gvHidra.
- Control de versiones Git y SVN.
- Gestión de credenciales SVN.
- Integración con Codex y am-marketplace.
- PHP CS Fixer.
- Configuración de Xdebug 3.
- Accesos a documentación.
- Pruebas automatizadas.
- Empaquetado VSIX y licencia MIT.

### Solved Issues
