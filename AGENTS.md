# Normas del proyecto

## Preguntas teóricas y revisiones

- Las solicitudes de revisión y las preguntas teóricas autorizan únicamente a inspeccionar y explicar.
- Antes de modificar ficheros como resultado de estas consultas, preguntar al usuario y esperar su autorización explícita.

## Contexto y plataforma

- Extensión de Visual Studio Code para desarrollar proyectos gvHidra en el entorno gvhidradev de la GVA.
- El entorno previsto es WSL y es compatible con Linux. Windows nativo queda fuera del ámbito de compatibilidad; no se asume responsabilidad por fallos de compatibilidad derivados de su uso nativo en Windows.
- La extensión se ejecuta en el Extension Host del workspace (`extensionKind: workspace`), dentro del entorno Linux. Los comandos presuponen Bash como shell de la terminal integrada y GNU coreutils en `PATH`.
- Las dependencias externas corresponden a cada herramienta: Git o Subversion, PHP y PHP CS Fixer, Xdebug y su adaptador de depuración, Docker Compose y la extensión OpenAI ChatGPT para localizar Codex. Consultar el README para sus requisitos.

## Arquitectura

El proyecto está escrito en TypeScript estricto y usa la API de VS Code y los módulos de Node.js. Se compila como CommonJS con destino ES2022 desde `src/` a `out/`. No tiene dependencias npm de ejecución ni utiliza un framework de interfaz.

### Estructura y responsabilidades

| Ruta | Responsabilidad |
| --- | --- |
| `src/gvhidra-vscode.ts` | Punto de entrada: registra el proveedor de la vista al activar la extensión. |
| `src/webview/GvhidraWebviewProvider.ts` | Compone las secciones, genera el documento HTML con sus estilos y scripts y enruta los mensajes recibidos. |
| `src/webview/components/` | Controles HTML e iconos SVG reutilizables mediante `WebviewControls` y `WebviewIcon`. |
| `src/sections/WebviewSection.ts` | Contrato de las secciones (`id`, `render`, `handleAction`), envoltorio visual `sectionMarkup` y utilidad `escapeHtml`. |
| `src/common/WorkingDirectoryControl.ts` | Selección y validación de la carpeta de trabajo compartida entre secciones. |
| `src/common/GitAuthentication.ts` | Captura de credenciales Git y preparación del entorno temporal de autenticación. |
| `src/sections/version-control/` | `VersionControlSection` detecta el repositorio y delega en `GITHelper` o `SVNHelper`; `ProjectCheckout` comparte la creación del destino y la ejecución de las descargas. |
| `src/sections/codex/` | Localiza la CLI de Codex incluida en `openai.chatgpt` y gestiona am-marketplace; `MarketplaceGitAuthentication` adapta la autenticación Git compartida. |
| `src/sections/php-cs-fixer/` | Localiza y ejecuta PHP CS Fixer y permite copiar su plantilla de configuración. |
| `src/sections/rector/` | Localiza y ejecuta Rector y permite copiar su plantilla de configuración. |
| `src/sections/xdebug3/` | Genera `.vscode/launch.json` para Xdebug 3 y delega el inicio de la depuración en VS Code. |
| `src/sections/docker-container/` | Ejecuta las acciones Docker Compose del entorno gvhidradev. |
| `src/sections/utils/` | Gestiona los logs PHP y la limpieza de ficheros `:Zone.Identifier`. |
| `src/sections/documentation/` | Abre la documentación y los servicios externos; Manual y Wiki se leen de la configuración de VS Code. |
| `test/` | Pruebas con `node:test`; `support/task-host.cjs` simula el ciclo de tareas de VS Code ejecutando procesos reales. |
| `assets/icons/` | Recursos gráficos de la extensión. |
| `assets/templates/` | Plantillas PHP de Rector y PHP CS Fixer; los botones las copian íntegramente al proyecto mediante `ProjectConfiguration`. |

### Interfaz y acciones

- Todas las confirmaciones de acciones deben ser diálogos modales de VS Code (`{ modal: true }`). Nunca usar notificaciones para pedir confirmación. Reutilizar `confirmAction` de `src/common/ConfirmAction.ts` para «Aceptar» y «Cancelar». Solo una aceptación explícita permite continuar. Cancelar, cerrar o pulsar Escape debe detener la acción.
- El código TypeScript de las secciones se ejecuta en el Extension Host. El DOM y `acquireVsCodeApi()` pertenecen únicamente al script del Webview.
- El Webview envía mensajes con `{ command, value? }`. El proveedor valida su estructura y delega por el prefijo `<id-seccion>.<accion>`; control de versiones añade el prefijo `git.` o `svn.` a la acción.
- Cada sección implementa `WebviewSection` y devuelve `false` ante acciones desconocidas. Para añadir una sección, implementarla en `src/sections/` y registrarla en el proveedor.
- Mantener la lógica de cada herramienta en su sección o helper. Reutilizar los controles, iconos y `sectionMarkup`; conservar el escapado HTML y la política CSP con nonce del proveedor.

### Directorios y ejecución

- `WorkingDirectoryControl` prioriza la carpeta del documento activo en workspaces con varias raíces; en su defecto utiliza la primera carpeta abierta. El campo visible es de solo lectura.
- Control de versiones conserva la raíz exacta del repositorio detectado. Respetar la detección de copias SVN anidadas y evitar seleccionar por error un repositorio Git de una carpeta superior.
- Los nuevos clones y checkouts se crean en `~/gvhidra/gvhidradev/htdocs/<proyecto>`. `ProjectCheckout` reserva una carpeta nueva, ejecuta la descarga como tarea y abre el proyecto únicamente tras un código de salida cero; ante un fallo solo descarta el destino si está vacío.
- Docker Compose usa `~/gvhidra/gvhidradev`; Utils opera sobre `~/gvhidra`, independientemente del proyecto abierto. PHP CS Fixer y Xdebug utilizan la carpeta del proyecto.
- Los helpers Git/SVN envían sus comandos de trabajo y el reseteo global de credenciales a la terminal integrada configurada con Bash. Las descargas, Docker y PHP CS Fixer utilizan tareas de VS Code. Las consultas internas y la integración con Codex usan también `execFile`; las operaciones de ficheros pueden usar las API de Node o VS Code. Mantener el mecanismo correspondiente a cada acción, con sus errores visibles y las rutas correctamente escapadas si se construyen comandos de shell.

### Estado y configuración

- Las URL Git/SVN elegidas se recuerdan por workspace mediante `workspaceState`. La configuración de Manual y Wiki se declara en `package.json` bajo `gvhidra.documentation`.
- Las credenciales Git de los clones HTTP(S) y de la instalación de am-marketplace se proporcionan mediante un entorno temporal, sin persistirlas en URL ni configuración Git. Reutilizar `GitAuthentication` para este comportamiento.
- Las credenciales SVN de proyecto se guardan en `~/.subversion/auth/<ruta-bajo-htdocs>/svn-credentials`, sin cifrar y con permisos `0600`. El reseteo global solicita confirmación y borra `~/.subversion/auth` desde la terminal.
- PHP CS Fixer utiliza la configuración `.php-cs-fixer.php` del proyecto y respeta sus exclusiones. Xdebug genera el mapeo entre `/var/www/htdocs/<proyecto>` y `${workspaceFolder}` con el puerto `9003`.

## Desarrollo y comprobación

- Para desarrollar y empaquetar: Node.js 22 o posterior y npm. VS Code mínimo: 1.100.0.
- `npm ci`: instala las dependencias de desarrollo.
- `npm run compile`: compila TypeScript en `out/`; modificar las fuentes de `src/`, no los ficheros generados.
- `npm test`: compila y ejecuta las pruebas de Git, SVN, Codex y Utils. Utilizan repositorios y credenciales temporales, requieren `git`, `svn` y `svnadmin`, y algunas levantan servidores HTTP en localhost.
- Elegir comprobaciones proporcionales al cambio. Para cambios de documentación, revisar el contenido y `git diff --check`; para cambios de comportamiento, ejecutar las pruebas pertinentes.
- `npm run package:ls`: revisa el contenido del VSIX. `npm run package`: limpia, compila mediante `vscode:prepublish` y empaqueta con `--no-dependencies`.
- `.vscodeignore` excluye fuentes, pruebas, dependencias de desarrollo e instrucciones de agentes del VSIX. El paquete distribuye el código compilado, los recursos y la documentación de usuario.

## Changelog

- Registrar cada nueva funcionalidad y cada corrección en `CHANGELOG.md` como parte del mismo cambio.
- Añadir las entradas a la versión en desarrollo: funcionalidades en `Features` y correcciones en `Solved Issues`.
- Escribir una frase muy breve en español por cambio, sin explicaciones ni detalles de implementación.
