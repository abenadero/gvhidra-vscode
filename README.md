# GVHidra for VSCode

GVHidra for VSCode es una extensión de Visual Studio Code ideada para apoyar los desarrollos **gvHidra en entornos de la Generalitat Valenciana (GVA)**. Se asume que se utiliza el entorno **gvhidradev dentro de WSL**, con el proyecto abierto en una ventana de VS Code conectada a esa distribución.

La extensión reúne en un panel herramientas de control de versiones, integración con Codex, corrección y refactorización de código PHP, configuración de Xdebug 3, control de contenedores Docker, utilidades y accesos a documentación y servicios del entorno.

## Entorno de trabajo

El proyecto está enfocado al uso de WSL y es compatible con Linux. El uso nativo en Windows queda fuera del ámbito de compatibilidad; no se asume responsabilidad por los fallos de compatibilidad derivados de ese uso.

- Visual Studio Code 1.100.0 o posterior, ejecutado en Linux o conectado a WSL, con la extensión instalada en ese entorno Linux.
- Bash configurado como shell de la terminal integrada de VS Code y utilidades GNU coreutils disponibles en `PATH`. El reseteo de credenciales SVN utiliza `rm -rf --` y `printf`.
- Entorno gvhidradev, con los proyectos bajo `~/gvhidra/gvhidradev/htdocs/`.
- Git o Subversion disponibles en el entorno Linux, según el repositorio del proyecto.
- Para corregir código: PHP y PHP CS Fixer disponibles en el entorno de ejecución de la extensión.
- Para refactorizar código: PHP y Rector compatibles con la configuración del proyecto, disponibles en ese mismo entorno Linux. No requiere instalar una extensión de Rector en VS Code.
- Para depurar: Xdebug 3 configurado en el servidor PHP y un adaptador de depuración PHP instalado en VS Code.
- Para gestionar los contenedores: Docker con el comando `docker compose` disponible en el entorno Linux y acceso al servicio de Docker.
- Para la sección Codex: la extensión OpenAI ChatGPT (`openai.chatgpt`) con su ejecutable de Codex accesible, y acceso al repositorio de plugins de Laberit.

Cada herramienta requiere sus propias dependencias y los permisos de acceso a los repositorios o servicios que se utilicen.

## Acceso al panel

1. Abre el proyecto de gvhidradev desde una ventana de VS Code conectada a WSL.
2. Pulsa el icono **GVHidra Extension** de la barra de actividad.
3. Despliega la sección de la herramienta que quieras utilizar.

La cabecera muestra **GVHidra Extension** seguida de la versión en uso.

Las confirmaciones de acciones aparecen en diálogos modales. Solo se continúa al aceptar. Cancelar, cerrar el diálogo o pulsar Escape detiene la acción.

### Directorio de trabajo

El campo **Directorio de trabajo**, situado encima de las secciones, muestra la carpeta del proyecto y es de solo lectura. Si hay varias carpetas abiertas, toma la que contiene el fichero del editor activo; en su defecto, utiliza la primera carpeta del espacio de trabajo.

## Version control

Detecta si el proyecto utiliza Git o SVN y muestra los controles correspondientes. El estado de la sección indica **Git active**, **SVN active** o **Not detected**. En SVN también puede detectar una copia de trabajo anidada a partir del fichero activo o cuando existe una única copia dentro de las carpetas abiertas.

### Sin repositorio detectado

| Elemento | Funcionalidad |
| --- | --- |
| **URL Repositorio** | Permite introducir la URL del proyecto que se quiere descargar. |
| **SVN checkout** | Solicita el nombre del nuevo proyecto y sus credenciales SVN, descarga la URL indicada y abre la carpeta al finalizar correctamente. |
| **GIT clone** | Solicita el nombre del nuevo proyecto y sus credenciales Git, clona la URL indicada y abre la carpeta al finalizar correctamente. |

Las descargas se crean en `~/gvhidra/gvhidradev/htdocs/<nombre-del-proyecto>`. Debe haber una carpeta abierta en VS Code para iniciar la operación; el destino es una carpeta nueva y el nombre solicitado no puede corresponder a una carpeta existente.

### Proyecto Git

| Elemento | Funcionalidad |
| --- | --- |
| **URL Repositorio** | Muestra inicialmente la URL de `origin`. Permite elegir otra URL, que se recuerda por proyecto al utilizarla en una acción. |
| **Clonar desde URL** | Solicita el nombre del nuevo proyecto y sus credenciales Git, descarga la URL en `htdocs` y lo abre cuando termina. |
| **Crear tag desde URL** | Solicita el nombre, la rama o tag de origen y el comentario; mantiene visible el último tag mientras se escribe el nuevo nombre, crea un tag anotado y lo publica en la URL indicada. |
| **Update desde URL** | Actualiza la rama actual desde la misma rama de la URL indicada mediante un avance rápido (`fast-forward`). Se detiene si la actualización requiere una fusión. |
| **Cambiar rama** | Obtiene la rama solicitada desde la URL indicada. Si ya existe localmente, cambia a ella e intenta actualizarla mediante un avance rápido; si no, la crea desde la referencia descargada. |
| **Ir a pipeline del proyecto** | Abre en el navegador la página de pipelines de GitLab correspondiente a la URL del repositorio. |
| **Abrir Source Control** | Abre la vista de control de código fuente de VS Code. |

Las operaciones de descarga y los comandos Git muestran su ejecución en terminales de VS Code.

Cada clonado solicita usuario y contraseña o token, también con un repositorio activo. Para HTTP(S), las credenciales se utilizan solo durante ese clonado, sin guardarlas en la URL ni en la configuración Git. Se conservan si GitLab redirige entre la URL con `.git` y la URL sin ese sufijo.

### Proyecto SVN

| Elemento | Funcionalidad |
| --- | --- |
| **URL Repositorio** | Muestra la URL de la copia de trabajo, o la última URL guardada si no puede consultarla. Permite indicar la URL que utilizarán las acciones. |
| **Checkout de la URL** | Solicita un nombre de proyecto y credenciales, descarga la URL en una carpeta nueva de `htdocs` y la abre al finalizar correctamente. |
| **Crear tag desde URL** | Solicita un nombre de tag, una URL de destino y un comentario; mantiene visible el último tag mientras se escribe el nuevo nombre y crea el tag mediante una copia remota de la URL de origen. |
| **Borrar tag desde URL** | Lista los tags de la carpeta `tags` del proyecto indicado, permite seleccionar uno y solicita el comentario antes de borrarlo mediante `svn delete` en la terminal. |
| **Update desde URL** | Actualiza la copia de trabajo desde la URL indicada mediante `svn switch`, permitiendo cambiar la rama o ruta del repositorio asociada. |
| **Commit desde URL** | Comprueba que la copia de trabajo corresponde a la URL indicada, solicita un comentario y publica sus cambios mediante `svn commit`. |
| **Gestionar credenciales del proyecto** | Solicita y guarda el usuario y la contraseña SVN del proyecto identificado por el directorio de trabajo, que debe estar bajo `htdocs`. |
| **Resetear credenciales globales** | Solicita confirmación y elimina el contenido de `~/.subversion/auth`, incluidas las credenciales guardadas para otros repositorios del usuario. Muestra el comando y su resultado o errores en la terminal SVN. |
| **Mostrar historial del fichero activo** | Muestra en una terminal el historial SVN del fichero abierto, siempre que pertenezca a la copia de trabajo detectada. |
| **Abrir Source Control** | Abre la vista de control de código fuente de VS Code. |

Las credenciales del proyecto se guardan en `~/.subversion/auth/<ruta-del-proyecto-bajo-htdocs>/svn-credentials`, sin cifrar y con permisos de lectura y escritura para el propietario (`0600`). Cada checkout solicita las credenciales del nuevo proyecto, aunque haya un repositorio activo o credenciales guardadas. Las demás acciones SVN las reutilizan; si no están disponibles, los comandos de actualización, commit, creación de tags e historial permiten introducirlas en la terminal.

El listado para borrar tags utiliza las credenciales guardadas del proyecto o la caché de autenticación de SVN. Busca la carpeta `tags` desde la raíz del proyecto o desde una URL de `trunk`, `branches` o `tags`.

## Codex

Localiza el ejecutable de Codex incluido en la extensión OpenAI ChatGPT y muestra su versión. Prioriza la instalación registrada en VS Code y utiliza el binario de la arquitectura del host. Si no encuentra el ejecutable, indica **No disponible**.

| Elemento | Funcionalidad |
| --- | --- |
| **Instalar am-marketplace** | Registra el marketplace de plugins de Laberit desde `https://gitlab.laberit.com/am/ia/plugins/am-marketplace/codex.git`, utilizando la rama `main`. Si Git necesita autenticación, solicita el usuario y la contraseña o token de GitLab (oculto) y reintenta la instalación. Las credenciales introducidas se utilizan solo durante esa instalación. |
| **Instalar skills del am-marketplace** | Consulta los plugins disponibles en `am-marketplace`, muestra un selector e instala el elemento elegido mediante Codex. Requiere haber registrado el marketplace. |
| **Listar skills instaladas** | Muestra las skills que detecta el Codex incluido en OpenAI ChatGPT para el proyecto activo (o la carpeta personal si no hay proyecto), con su descripción, ruta y estado. Incluye las skills de plugins y las deshabilitadas. |
| **Actualizar am-marketplace** | Ejecuta en la terminal `codex plugin marketplace upgrade` y después `codex plugin marketplace upgrade am-marketplace`, utilizando la ruta completa del Codex incluido en la extensión. El segundo comando se ejecuta aunque falle el primero; la salida y los errores quedan visibles en la terminal. |

## PHP CS Fixer

Permite generar la configuración de estilo y ejecutar PHP CS Fixer sobre el proyecto. Busca el ejecutable primero en `vendor/bin/php-cs-fixer`, después en las ubicaciones de Composer global y finalmente en `PATH`. Si no lo encuentra, muestra **No disponible** y mantiene el botón para crear la configuración.

| Elemento | Funcionalidad |
| --- | --- |
| **Previsualizar (project)** | Guarda los documentos abiertos y muestra los cambios propuestos para las rutas del Finder mediante `--dry-run --diff`. |
| **Fix (project)** | Guarda los documentos abiertos y aplica la corrección a las rutas del Finder de la configuración. |
| **Previsualizar (selected file)** | Guarda el fichero PHP activo si tiene cambios y muestra sus cambios propuestos mediante `--dry-run --diff`; si no hay uno activo del proyecto, permite elegirlo de un listado. |
| **Fix (selected file)** | Guarda y corrige únicamente el fichero PHP activo del proyecto o el elegido en el listado. |
| **Crear fichero configuración** | Crea `.php-cs-fixer.php` en el directorio de trabajo y solicita confirmación si ya existe. |

Los botones **Fix** de proyecto y fichero avisan de que modificarán el código para adecuarlo al formato esperado por Sonar, con riesgo bajo y revisión recomendada tras la ejecución. **Aceptar** continúa; **Cancelar** o cerrar el aviso cancela la acción antes de guardar documentos o ejecutar la herramienta. Las previsualizaciones no requieren esta confirmación.

Los botones de previsualización se sitúan a la izquierda de los de corrección. El selector lista ficheros PHP ordenados por su ruta relativa y comparte las exclusiones habituales de las plantillas: omite carpetas y ficheros ocultos, `igep`, `templates_c`, `wscomun`, `jasper`, `custom`, `doc`, `bbdd`, `vendor`, `node_modules`, `.git`, `.svn`, `.hg`, `rector.php` y `gvHidraConfig*.xml`, a cualquier profundidad. Cancelar el selector cancela la acción.

Las cuatro acciones requieren `.php-cs-fixer.php` en la raíz y muestran la salida en una terminal de tareas. Las previsualizaciones utilizan `--dry-run --diff` para mostrar las diferencias sin aplicar la corrección al código, como indica la [documentación de PHP CS Fixer](https://cs.symfony.com/doc/usage.html). Las acciones de fichero usan `--path-mode=intersection` para respetar el Finder y sus exclusiones, incluso si el fichero activo está en una carpeta excluida.

Las previsualizaciones muestran la herramienta y la ruta absoluta del fichero al inicio y al final de la salida, incluso si no hay cambios propuestos. En las de proyecto se muestra su carpeta raíz. El nombre de la tarea identifica la herramienta y la ruta relativa del fichero.

El botón copia íntegramente `assets/templates/php-cs-fixer.php` como `.php-cs-fixer.php`, incluidos los comentarios que identifican las reglas de Sonar. La plantilla contiene una lista explícita de reglas de formato y correctores personalizados; utiliza la raíz del proyecto (`__DIR__`) como directorio del Finder y excluye las configuraciones de ambas herramientas. Permite hasta 15 minutos por lote de trabajo paralelo; la ejecución completa puede durar más.

La plantilla permite únicamente dos correctores `risky`: `no_trailing_whitespace_in_string` y `Sonar/no_blank_output_after_close`; rechaza cualquier otro. Estos correctores pueden modificar espacios que forman parte de cadenas o de la salida.

Si `.php-cs-fixer.php` ya existe, el botón de creación muestra un aviso con su ruta completa y las opciones **Aceptar** y **Cancelar**. Aceptar lo sobrescribe con la plantilla de la extensión; cancelar o cerrar el aviso conserva el fichero. Para adoptar todas las reglas actualizadas de Sonar, regenera la configuración con este botón.

Si ya tienes `.php-cs-fixer.php`, añade esta llamada después de `return (new PhpCsFixer\Config())` para ampliar el límite de los procesos paralelos:

```php
    ->setParallelConfig(PhpCsFixer\Runner\Parallel\ParallelConfigFactory::detect(null, 900))
```

Si el procesamiento paralelo sigue fallando, puedes ejecutar PHP CS Fixer con `--sequential` desde la terminal. Procesará los ficheros uno a uno, sin el límite por lote de los procesos paralelos, aunque puede tardar más.

## Rector

Permite refactorizar el proyecto ejecutando Rector directamente. Busca el ejecutable primero en `vendor/bin/rector`, después en las ubicaciones de Composer global (`COMPOSER_HOME`, `$XDG_CONFIG_HOME/composer`, `~/.config/composer` y `~/.composer`) y finalmente en `PATH`. Si no lo encuentra, muestra **No disponible** y permite crear la configuración.

La cabecera muestra **Ready** cuando encuentra el ejecutable, con su ruta al situar el cursor sobre el indicador.

| Elemento | Funcionalidad |
| --- | --- |
| **Previsualizar (project)** | Guarda los documentos abiertos y muestra los cambios propuestos para las rutas configuradas en `rector.php` mediante `--dry-run`. |
| **Refactorizar (project)** | Guarda los documentos abiertos y ejecuta la refactorización de las rutas configuradas en `rector.php`. |
| **Previsualizar (selected file)** | Guarda el fichero activo si tiene cambios y muestra sus cambios propuestos mediante `--dry-run`. Si no hay un fichero activo del proyecto, permite seleccionarlo de un listado. |
| **Refactorizar (selected file)** | Guarda y refactoriza únicamente el fichero activo del proyecto o el elegido en el listado. |
| **Crear fichero configuración** | Crea `rector.php` en la raíz del directorio de trabajo y solicita confirmación si ya existe. |

Los botones **Refactorizar** de proyecto y fichero avisan de que modificarán el código aplicando numerosas reglas de refactorización, con riesgo elevado y revisión requerida tras la ejecución. **Aceptar** continúa; **Cancelar** o cerrar el aviso cancela la acción antes de guardar documentos o ejecutar la herramienta. Las previsualizaciones no requieren esta confirmación.

Si `rector.php` ya existe, el aviso muestra su ruta completa y las opciones **Aceptar** y **Cancelar**. Aceptar lo sobrescribe con la plantilla de la extensión; cancelar o cerrar el aviso conserva el fichero.

Los botones de previsualización se sitúan a la izquierda de los de refactorización. El listado de selección muestra los ficheros ordenados por su ruta relativa. Omite las carpetas y ficheros ocultos y las exclusiones habituales de la plantilla de `rector.php`: `igep`, `templates_c`, `wscomun`, `jasper`, `custom`, `doc`, `bbdd`, `vendor`, `node_modules`, `.git`, `.svn`, `.hg`, `rector.php` y los ficheros `gvHidraConfig*.xml`, a cualquier profundidad. Cancelar el selector cancela la acción.

Todas las ejecuciones requieren `rector.php` en la raíz del proyecto y utilizan siempre ese fichero de forma explícita con `rector process --config <raíz-del-proyecto>/rector.php`. La salida se muestra en una terminal de tareas de VS Code. Las previsualizaciones añaden `--dry-run` para mostrar el diff sin aplicar la refactorización, como indica la [documentación de Rector](https://getrector.com/documentation/cli-options). En las acciones de proyecto, las rutas se leen de la configuración; en las de fichero, se pasa únicamente la ruta elegida. Las exclusiones se mantienen en la configuración.

Las previsualizaciones muestran la herramienta y la ruta absoluta del fichero al inicio y al final de la salida, incluso si no hay cambios propuestos. En las de proyecto se muestra su carpeta raíz. El nombre de la tarea identifica la herramienta y la ruta relativa del fichero.

El botón copia íntegramente `assets/templates/rector.php` como `rector.php`, incluidos los comentarios que identifican las reglas de Sonar. La plantilla utiliza PHP 8.4, procesa PHP y XML desde la raíz del proyecto (`__DIR__`) y selecciona reglas explícitas del perfil de Sonar, con refactorizaciones personalizadas para nombres, parámetros, código sin uso, condiciones, retornos, excepciones, comentarios y líneas largas. Excluye las configuraciones de ambas herramientas, las carpetas habituales y los ficheros ocultos, y aplica comprobaciones adicionales para descartar XML de configuración o con código PHP.

La plantilla permite hasta 15 minutos por lote de trabajo paralelo; la ejecución completa puede durar más. Para ampliar el límite en un `rector.php` existente, añade esta llamada después de `RectorConfig::configure()`:

```php
    ->withParallel(timeoutSeconds: 900)
```

Las dos plantillas se mantienen como ficheros PHP editables en `assets/templates/` y se incluyen directamente en el VSIX. Para actualizarlas, modifica esos ficheros; los botones copian su contenido sin interpolación ni sustitución de reglas.

## XDebug3

Ofrece accesos para preparar la configuración de depuración PHP del proyecto e iniciar el depurador de VS Code.

| Elemento | Funcionalidad |
| --- | --- |
| **Iniciar Debug** | Ejecuta la acción de iniciar depuración de VS Code con la configuración seleccionada. |
| **Reconfigurar XDebug3** | Crea `.vscode/launch.json` en el directorio de trabajo y solicita confirmación si el fichero ya existe. |

El directorio del proyecto debe estar bajo `htdocs`. La configuración relaciona `/var/www/htdocs/<proyecto>` del servidor con `${workspaceFolder}` y utiliza el puerto `9003`. Genera dos opciones:

- **Listen for Xdebug**: espera una conexión sin detenerse automáticamente en la primera línea.
- **Xdebug every line**: espera una conexión y se detiene al entrar en el programa.

Ambas opciones habilitan el registro de depuración e ignoran los ficheros PHP de `vendor`.

## Docker Container

Controla los contenedores del entorno desde una sección con el icono de la ballena de Docker. Ambas acciones se ejecutan en `~/gvhidra/gvhidradev`, independientemente del proyecto abierto, y muestran el comando y su salida en la terminal de tareas de VS Code.

| Elemento | Funcionalidad |
| --- | --- |
| **Levantar Contenedores** | Ejecuta `docker compose up -d`. |
| **Tumbar Contenedores** | Ejecuta `docker compose down`. |

Si el directorio no existe o no se puede iniciar la tarea, se muestra un mensaje de error. Los errores de Docker Compose se muestran en la terminal de la tarea.

## Utils

Utilidades que actúan sobre `~/gvhidra` del usuario de WSL, independientemente del proyecto abierto.

| Elemento | Funcionalidad |
| --- | --- |
| **Abrir log de errores PHP 7.4** | Abre `~/gvhidra/gvhidradev/logs/php74/error.log` en una pestaña del editor de VS Code. |
| **Limpiar log de errores PHP 7.4** | Vacía `~/gvhidra/gvhidradev/logs/php74/error.log` sin eliminar el fichero. |
| **Abrir log de errores PHP 8.4** | Abre `~/gvhidra/gvhidradev/logs/php84/error.log` en una pestaña del editor de VS Code. |
| **Limpiar log de errores PHP 8.4** | Vacía `~/gvhidra/gvhidradev/logs/php84/error.log` sin eliminar el fichero. |
| **Delete zone identifiers** | Elimina los ficheros cuyo nombre termina en `:Zone.Identifier` de `~/gvhidra` y sus subdirectorios, incluidos los ocultos. Omite las carpetas ignoradas y no sigue enlaces simbólicos. Muestra el número de ficheros eliminados e informa de los errores si no puede completar el borrado. |

Cada botón de limpieza aparece a la derecha del botón de apertura de su versión de PHP. Antes de vaciar el log, un diálogo modal indica la versión de PHP y pide confirmación. El borrado de Zone.Identifier ocupa la última fila.

Si un log no existe o no se puede abrir o vaciar, se muestra un mensaje de error.

### Carpetas ignoradas al borrar Zone.Identifier

Se omiten estas carpetas y todo su contenido a cualquier profundidad dentro de `~/gvhidra`:

- `templates_c`

## Documentation

Reúne accesos que se abren en el navegador.

| Elemento | Funcionalidad |
| --- | --- |
| **Manual** | Abre la URL definida en `gvhidra.documentation.manualUrl`. |
| **Wiki** | Abre la URL definida en `gvhidra.documentation.wikiUrl`. |
| **Confluence** | Abre la página «¿Qué es gvHIDRA?» del espacio gvHIDRA en Confluence de la GVA. |
| **Nexus** | Abre el repositorio de artefactos gvHIDRA en Nexus de la GVA. |
| **Jenkins** | Abre el servidor Jenkins de la GVA. |
| **Web Oficial** | Abre el apartado de descargas de la web oficial de gvHIDRA. |

Las direcciones de **Manual** y **Wiki** se pueden ajustar en la configuración de VS Code buscando sus identificadores. El valor predeterminado de **Manual** es `https://gvhidra.gva.es/es/manual`. El de **Wiki** es `https://example.com/wiki` y debe sustituirse por la dirección del entorno que se vaya a utilizar. El acceso a los servicios depende de la conectividad y los permisos del usuario.

## Desarrollo y empaquetado

Las novedades y correcciones de la versión `0.0.6` están recogidas en [CHANGELOG.md](CHANGELOG.md).

Para compilar y empaquetar la extensión se necesita Node.js 22 o posterior y npm. Las pruebas de control de versiones utilizan `git`, `svn` y `svnadmin`. Para incluir la prueba de integración con PHP CS Fixer real, define `GVHIDRA_TEST_PHP_CS_FIXER` con la ruta absoluta de su ejecutable al lanzar `npm test`.

```bash
npm ci
npm test
npm run package:ls
npm run package
```

`package:ls` permite revisar los archivos que se incluirán. `package` limpia la compilación anterior, compila automáticamente la extensión y genera `gvhidra-vscode-0.0.6.vsix` en la raíz del repositorio. El paquete incluye el código compilado, los iconos, las plantillas PHP, este README, el changelog y la licencia. Excluye las fuentes TypeScript, las pruebas y las dependencias de desarrollo. La extensión no utiliza dependencias de ejecución de npm, por lo que el empaquetado omite su búsqueda.

El VSIX se puede instalar desde **Extensions: Install from VSIX...** o con:

```bash
code --install-extension ./gvhidra-vscode-0.0.6.vsix
```

## Licencia

Distribuida bajo la licencia [MIT](LICENSE).
