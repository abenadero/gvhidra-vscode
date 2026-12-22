const assert = require('node:assert/strict');
const { execFile } = require('node:child_process');
const { readFileSync } = require('node:fs');
const fs = require('node:fs/promises');
const Module = require('node:module');
const os = require('node:os');
const path = require('node:path');
const { beforeEach, test } = require('node:test');
const { promisify } = require('node:util');
const { createTaskHost } = require('./support/task-host.cjs');

const exec = promisify(execFile);
const taskHost = createTaskHost(execution => exec(execution.process, execution.args, { ...execution.options, timeout: 30000 }));
const realFixer = process.env.GVHIDRA_TEST_PHP_CS_FIXER;
const systemPath = process.env.PATH;
const uri = fsPath => ({ fsPath, scheme: 'file' });
let sandbox, project, warnings, errors, information, terminalMessages, saveCalls, fileSaveCalls, saveResult, picks, pickAnswer, beforePick;
let warningActions, warningAnswer;
const modalConfirmation = {
    options: { modal: true },
    actions: [{ title: 'Aceptar' }, { title: 'Cancelar', isCloseAffordance: true }]
};
const vscode = {
    ...taskHost.api,
    FileType: { File: 1, Directory: 2 },
    TaskPanelKind: { Dedicated: 2 },
    Uri: { file: uri, joinPath: (root, ...parts) => uri(path.join(root.fsPath, ...parts)) },
    RelativePattern: class {
        constructor(baseUri, pattern) { Object.assign(this, { baseUri, pattern }); }
    },
    EventEmitter: class {
        event = () => ({ dispose() {} });
        fire(message) { terminalMessages.push(message); }
        dispose() {}
    },
    workspace: {
        fs: { stat: async resource => ({ type: (await fs.stat(resource.fsPath)).isFile() ? 1 : 2 }) },
        getWorkspaceFolder: resource => vscode.workspace.workspaceFolders?.find(folder =>
            resource.fsPath === folder.uri.fsPath || resource.fsPath.startsWith(`${folder.uri.fsPath}/`)),
        saveAll: async includeUntitled => { assert.equal(includeUntitled, false); saveCalls++; return saveResult; },
        findFiles: async (pattern, exclude) => {
            assert.equal(pattern.pattern, '**/*.php');
            assert.ok(exclude.includes('**/doc/**'));
            assert.ok(exclude.includes('**/bbdd/**'));
            assert.ok(exclude.includes('**/.*,'));
            // Devuelve todo para comprobar el filtrado incluso con proveedores de búsqueda distintos.
            return listFiles(pattern.baseUri.fsPath);
        }
    },
    window: {
        showWarningMessage: async (message, options, ...actions) => {
            warnings.push(message);
            warningActions.push({ options, actions });
            return actions.find(action => action.title === warningAnswer);
        },
        showErrorMessage: async message => { errors.push(message); },
        showInformationMessage: async message => { information.push(message); },
        createTerminal: options => ({ show: () => options.pty.open(), dispose() {} }),
        showQuickPick: async (items, options) => {
            picks.push({ items, options });
            await beforePick?.();
            return items.find(item => item.label === pickAnswer);
        }
    }
};
const originalLoad = Module._load;
Module._load = function (name, ...args) {
    if (name === 'vscode') return vscode;
    if (name === 'node:os') return { ...os, homedir: () => path.join(sandbox, 'home') };
    return originalLoad.call(this, name, ...args);
};
const { PhpCsFixerSection } = require('../out/sections/php-cs-fixer/PhpCsFixerSection');
const PHP_CS_FIXER_CONFIGURATION = readFileSync(path.join(__dirname, '../assets/templates/php-cs-fixer.php'), 'utf8');
Module._load = originalLoad;

beforeEach(async t => {
    sandbox = await fs.mkdtemp(path.join(os.tmpdir(), 'gvhidra php fixer '));
    const directory = sandbox;
    t.after(() => fs.rm(directory, { recursive: true, force: true }));
    project = path.join(sandbox, "project's $(touch NEVER_EXECUTED) `literal`");
    await fs.mkdir(project);
    const previous = Object.fromEntries(['PATH', 'COMPOSER_HOME', 'APPDATA'].map(key => [key, process.env[key]]));
    process.env.PATH = path.join(sandbox, 'bin');
    process.env.COMPOSER_HOME = '';
    delete process.env.APPDATA;
    t.after(() => {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete process.env[key];
            else process.env[key] = value;
        }
    });
    vscode.workspace.workspaceFolders = [{ uri: uri(project) }];
    vscode.workspace.textDocuments = [];
    vscode.window.activeTextEditor = undefined;
    warnings = []; errors = []; information = []; terminalMessages = []; picks = [];
    warningActions = []; warningAnswer = undefined;
    saveCalls = 0; fileSaveCalls = 0; saveResult = true;
    pickAnswer = undefined; beforePick = undefined;
    taskHost.reset();
});

async function write(relative, content = '<?php // before Fixer\n') {
    const file = path.join(project, relative);
    await fs.mkdir(path.dirname(file), { recursive: true });
    await fs.writeFile(file, content);
    return file;
}

async function listFiles(directory) {
    const files = [];
    for (const entry of await fs.readdir(directory, { withFileTypes: true })) {
        const file = path.join(directory, entry.name);
        if (entry.isDirectory()) files.push(...await listFiles(file));
        else files.push(uri(file));
    }
    return files;
}

function activate(file, isDirty = false, languageId = 'php') {
    const document = { uri: uri(file), languageId, isDirty, save: async () => { fileSaveCalls++; return saveResult; } };
    vscode.workspace.textDocuments.push(document);
    vscode.window.activeTextEditor = { document };
    return document;
}

async function installFixer(executable = path.join(project, 'vendor/bin/php-cs-fixer'), exitCode = 0) {
    await fs.mkdir(path.dirname(executable), { recursive: true });
    await fs.writeFile(executable, `#!${process.execPath}
const fs = require('node:fs');
const args = process.argv.slice(2);
fs.writeFileSync('fixer-invocation.json', JSON.stringify({ args, cwd: process.cwd(), executable: process.argv[1] }));
fs.writeSync(1, 'Salida de PHP CS Fixer\\n');
fs.writeSync(2, 'Diagnóstico de PHP CS Fixer\\n');
const separator = args.indexOf('--');
const input = separator === -1 ? 'fuentes/project.php' : args[separator + 1];
if (!args.includes('--dry-run') && fs.existsSync(input)) {
    fs.writeFileSync(input, fs.readFileSync(input, 'utf8').replace('before Fixer', 'after Fixer'));
}
process.exit(${exitCode});
`);
    await fs.chmod(executable, 0o755);
    return executable;
}

async function configure(section = new PhpCsFixerSection()) {
    await section.handleAction('createConfiguration');
    return section;
}

async function readInvocation() {
    return JSON.parse(await fs.readFile(path.join(project, 'fixer-invocation.json'), 'utf8'));
}

test('renders preview buttons to the left of primary fix buttons and keeps configuration available', async () => {
    const section = new PhpCsFixerSection();
    assert.match(await section.render(), /No disponible/);
    await installFixer();
    const html = await section.render();
    assert.match(html, />Ready</);
    assert.equal((html.match(/<button /g) ?? []).length, 5);
    const rows = [...html.matchAll(/<div class="button-row">([\s\S]*?)<\/div>/g)];
    assert.equal(rows.length, 2);
    assert.match(rows[0][1], /button--secondary[^>]+previewProject[^>]*>.*Previsualizar \(project\).*button--primary[^>]+fixProject[^>]*>.*Fix \(project\)/);
    assert.match(rows[1][1], /button--secondary[^>]+previewSelectedFile[^>]*>.*Previsualizar \(selected file\).*button--primary[^>]+fixSelectedFile[^>]*>.*Fix \(selected file\)/);
    assert.match(html, /Crear fichero configuración/);
    assert.equal(await section.handleAction('unknown'), false);
});

test('generates the updated configuration with the project root, shared exclusions and the provided rules', async () => {
    await configure();
    const configuration = await fs.readFile(path.join(project, '.php-cs-fixer.php'), 'utf8');
    assert.equal(configuration, PHP_CS_FIXER_CONFIGURATION);
    assert.ok(configuration.includes('        __DIR__,'));
    assert.ok(!configuration.includes("__DIR__ . '/fuentes'"));
    for (const exclusion of ['doc', 'bbdd', '.svn', '.hg', 'gvHidraConfig*.xml', '.*', 'rector.php']) {
        assert.ok(configuration.includes(`'${exclusion}'`), exclusion);
    }
    assert.match(configuration, /->setRiskyAllowed\(true\)/);
    assert.match(configuration, /Regla risky no autorizada:/);
    assert.doesNotMatch(configuration, /'@PSR12'/);
    assert.equal(information.length, 1);
    assert.equal(warnings.length, 0);
});

test('overwrites an existing configuration with the supplied template only after accepting the prompt', async () => {
    const configuration = await write('.php-cs-fixer.php', 'custom rules\n'.repeat(5000));
    warningAnswer = 'Aceptar';
    assert.equal(await new PhpCsFixerSection().handleAction('createConfiguration'), true);
    assert.ok(warnings[0].includes(configuration));
    assert.match(warnings[0], /ya existe.*¿Deseas sobrescribirlo\?/);
    assert.deepEqual(warningActions, [modalConfirmation]);
    assert.equal(await fs.readFile(configuration, 'utf8'), PHP_CS_FIXER_CONFIGURATION);
    assert.equal(information.length, 1);
    assert.ok(information[0].includes(configuration));
    assert.equal(errors.length, 0);
});

test('cancelling or dismissing the overwrite prompt preserves the configuration without a success message', async () => {
    const configuration = await write('.php-cs-fixer.php', 'custom rules');
    const section = new PhpCsFixerSection();
    for (const answer of ['Cancelar', undefined]) {
        warningAnswer = answer;
        await section.handleAction('createConfiguration');
        assert.equal(await fs.readFile(configuration, 'utf8'), 'custom rules');
        assert.ok(warnings.at(-1).includes(configuration));
        assert.deepEqual(warningActions.at(-1), modalConfirmation);
    }
    assert.equal(warnings.length, 2);
    assert.equal(information.length, 0);
    assert.equal(errors.length, 0);
});

test('reports overwrite failures with the configuration path after accepting the prompt', async () => {
    const configuration = path.join(project, '.php-cs-fixer.php');
    await fs.mkdir(configuration);
    warningAnswer = 'Aceptar';
    await new PhpCsFixerSection().handleAction('createConfiguration');
    assert.ok((await fs.stat(configuration)).isDirectory());
    assert.equal(errors.length, 1);
    assert.ok(errors[0].includes(configuration));
    assert.equal(information.length, 0);
});

test('dismissed overwrite prompts preserve configurations and symlinks, including under concurrent clicks', async () => {
    const section = new PhpCsFixerSection();
    await Promise.all([section.handleAction('createConfiguration'), section.handleAction('createConfiguration')]);
    assert.equal(information.length, 1);
    assert.equal(warnings.length, 1);
    const configuration = path.join(project, '.php-cs-fixer.php');
    await fs.writeFile(configuration, 'custom rules');
    await section.handleAction('createConfiguration');
    assert.equal(await fs.readFile(configuration, 'utf8'), 'custom rules');
    await fs.rm(configuration);
    const target = await write('existing.php', 'keep target');
    await fs.symlink(target, configuration);
    await section.handleAction('createConfiguration');
    assert.equal(await fs.readFile(target, 'utf8'), 'keep target');
});

test('requires a workspace and an explicit root configuration for all processing actions', async () => {
    const section = new PhpCsFixerSection();
    const actions = ['previewProject', 'fixProject', 'previewSelectedFile', 'fixSelectedFile'];
    vscode.workspace.workspaceFolders = undefined;
    for (const action of [...actions, 'createConfiguration']) await section.handleAction(action);
    assert.equal(warnings.length, 5);
    vscode.workspace.workspaceFolders = [{ uri: uri(project) }];
    await installFixer();
    await write('.php-cs-fixer.dist.php');
    for (const action of actions) await section.handleAction(action);
    assert.equal(terminalMessages.length, 4);
    assert.ok(terminalMessages.every(message => message.includes('Crear fichero configuración')));
    assert.equal(taskHost.runs.length, 0);
    assert.equal(saveCalls, 0);
    assert.equal(picks.length, 0);
});

test('previews the project with --dry-run --diff and fixes configured paths without a positional root override', async () => {
    const executable = await installFixer();
    const section = await configure();
    const input = await write('fuentes/project.php');
    await section.handleAction('previewProject');
    await taskHost.running;
    assert.deepEqual((await readInvocation()).args, ['fix', `--config=${project}/.php-cs-fixer.php`, '--no-interaction', '--dry-run', '--diff']);
    assert.equal(taskHost.runs[0].name, 'PHP CS Fixer — Previsualizar — project');
    assert.equal(taskHost.runs[0].presentationOptions.echo, false);
    assert.equal(taskHost.results[0].stdout,
        `PHP CS Fixer — Previsualización\nProyecto: ${project}\n\nSalida de PHP CS Fixer\n\nFin de previsualización — PHP CS Fixer\nProyecto: ${project}\n`);
    assert.match(await fs.readFile(input, 'utf8'), /before Fixer/);
    assert.equal(warnings.length, 0);
    warningAnswer = 'Aceptar';
    await section.handleAction('fixProject');
    await taskHost.running;
    assert.deepEqual(taskHost.runs[1].execution.args, ['fix', `--config=${project}/.php-cs-fixer.php`, '--no-interaction']);
    assert.match(await fs.readFile(input, 'utf8'), /after Fixer/);
    assert.equal(taskHost.runs[1].execution.process, executable);
    assert.equal(taskHost.runs[1].execution.options.cwd, project);
    assert.equal(taskHost.runs[1].presentationOptions.reveal, vscode.TaskRevealKind.Always);
    assert.equal(saveCalls, 2);
    assert.equal(warnings.length, 1);
    assert.match(warnings[0], /PHP CS Fixer modificará el código.*Sonar.*riesgo es bajo.*se recomienda revisar los cambios/);
    assert.deepEqual(warningActions, [modalConfirmation]);
    const invocation = JSON.parse(await fs.readFile(path.join(project, 'fixer-invocation.json'), 'utf8'));
    assert.equal(invocation.cwd, project);
    await assert.rejects(fs.stat(path.join(project, 'NEVER_EXECUTED')), { code: 'ENOENT' });
});

test('previews and fixes only the active PHP file, with intersection and literal process arguments', async () => {
    await installFixer();
    const section = await configure();
    const input = await write("fuentes/active ' $(touch NEVER_EXECUTED) `literal`.php");
    const other = await write('fuentes/project.php');
    activate(input, true);
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.deepEqual((await readInvocation()).args, ['fix', `--config=${project}/.php-cs-fixer.php`, '--no-interaction', '--dry-run', '--diff', '--path-mode=intersection', '--', input]);
    assert.equal(taskHost.runs[0].name, `PHP CS Fixer — Previsualizar — ${path.relative(project, input)}`);
    assert.ok(taskHost.results[0].stdout.startsWith(`PHP CS Fixer — Previsualización\nFichero: ${input}\n`));
    assert.ok(taskHost.results[0].stdout.endsWith(`Fin de previsualización — PHP CS Fixer\nFichero: ${input}\n`));
    assert.match(await fs.readFile(input, 'utf8'), /before Fixer/);
    assert.equal(warnings.length, 0);
    warningAnswer = 'Aceptar';
    await section.handleAction('fixSelectedFile');
    await taskHost.running;
    assert.deepEqual(taskHost.runs[1].execution.args.slice(-3), ['--path-mode=intersection', '--', input]);
    assert.match(await fs.readFile(input, 'utf8'), /after Fixer/);
    assert.match(await fs.readFile(other, 'utf8'), /before Fixer/);
    assert.equal(fileSaveCalls, 2);
    assert.equal(saveCalls, 0);
    assert.equal(picks.length, 0);
    assert.equal(warnings.length, 1);
    await assert.rejects(fs.stat(path.join(project, 'NEVER_EXECUTED')), { code: 'ENOENT' });
});

test('without an active file, lists only PHP files and excludes hidden and ignored project paths', async () => {
    await installFixer();
    const section = await configure();
    const selected = await write('fuentes/chosen.php');
    await write('fuentes/other.php');
    for (const file of ['readme.md', '.hidden.php', 'doc/file.php', 'fuentes/bbdd/file.php', 'fuentes/vendor/file.php', 'fuentes/.cache/file.php', 'igep/file.php', 'rector.php', 'fuentes/nested/rector.php']) await write(file);
    pickAnswer = 'fuentes/chosen.php';
    warningAnswer = 'Aceptar';
    for (const action of ['previewSelectedFile', 'fixSelectedFile']) {
        await section.handleAction(action);
        await taskHost.running;
        assert.equal(taskHost.runs.at(-1).execution.args.at(-1), selected);
    }
    assert.equal(taskHost.runs[0].name, 'PHP CS Fixer — Previsualizar — fuentes/chosen.php');
    assert.ok(taskHost.results[0].stdout.startsWith(`PHP CS Fixer — Previsualización\nFichero: ${selected}\n`));
    assert.ok(taskHost.results[0].stdout.endsWith(`Fin de previsualización — PHP CS Fixer\nFichero: ${selected}\n`));
    assert.deepEqual(picks[0].items.map(item => item.label), ['fuentes/chosen.php', 'fuentes/other.php']);
    assert.equal(picks.length, 2);
    assert.match(await fs.readFile(selected, 'utf8'), /after Fixer/);
});

test('falls back to the picker for non-PHP, untitled, missing and outside files', async () => {
    await installFixer();
    const section = await configure();
    const selected = await write('fuentes/chosen.php');
    const outside = `${project}-outside.php`;
    await fs.writeFile(outside, 'outside');
    const text = await write('notes.txt');
    pickAnswer = 'fuentes/chosen.php';
    for (const document of [
        { uri: uri(text), languageId: 'plaintext' },
        { uri: { fsPath: 'Untitled-1', scheme: 'untitled' }, languageId: 'php' },
        { uri: uri(path.join(project, 'missing.php')), languageId: 'php' },
        { uri: uri(outside), languageId: 'php' }
    ]) {
        vscode.window.activeTextEditor = { document };
        await section.handleAction('previewSelectedFile');
        await taskHost.running;
        assert.equal(taskHost.runs.at(-1).execution.args.at(-1), selected);
    }
    assert.equal(picks.length, 4);
});

test('cancellation, an empty list and a deleted selection never fall back to fixing the project', async () => {
    await installFixer();
    const section = await configure();
    await section.handleAction('fixSelectedFile');
    assert.equal(picks.length, 0);
    assert.match(warnings[0], /No se han encontrado ficheros PHP/);
    const selected = await write('fuentes/chosen.php');
    for (const action of ['previewSelectedFile', 'fixSelectedFile']) await section.handleAction(action);
    assert.equal(picks.length, 2);
    pickAnswer = 'fuentes/chosen.php';
    beforePick = () => fs.rm(selected);
    await section.handleAction('fixSelectedFile');
    assert.match(warnings.at(-1), /El fichero ya no existe/);
    assert.equal(taskHost.runs.length, 0);
});

test('failed saves prevent project and selected-file previews and corrections', async () => {
    await installFixer();
    const section = await configure();
    activate(await write('fuentes/dirty.php'), true);
    saveResult = false;
    warningAnswer = 'Aceptar';
    for (const action of ['previewProject', 'fixProject', 'previewSelectedFile', 'fixSelectedFile']) await section.handleAction(action);
    assert.equal(saveCalls, 2);
    assert.equal(fileSaveCalls, 2);
    assert.equal(taskHost.runs.length, 0);
});

test('cancelling or dismissing execution warnings preserves files without saving or starting a task in either scope', async () => {
    await installFixer();
    const section = await configure();
    const input = await write('fuentes/project.php');
    activate(input, true);
    for (const action of ['fixProject', 'fixSelectedFile']) {
        for (const answer of ['Cancelar', undefined]) {
            warningAnswer = answer;
            assert.equal(await section.handleAction(action), true);
            assert.match(warnings.at(-1), /PHP CS Fixer modificará el código.*Sonar.*riesgo es bajo.*se recomienda revisar los cambios/);
            assert.deepEqual(warningActions.at(-1), modalConfirmation);
            assert.equal(taskHost.runs.length, 0);
            assert.equal(saveCalls, 0);
            assert.equal(fileSaveCalls, 0);
            assert.equal(await fs.readFile(input, 'utf8'), '<?php // before Fixer\n');
        }
    }
    assert.equal(warnings.length, 4);
    await assert.rejects(fs.stat(path.join(project, 'fixer-invocation.json')), { code: 'ENOENT' });
});

test('task startup failures and missing executables are visible', async () => {
    const section = await configure();
    await section.handleAction('previewProject');
    assert.match(errors[0], /No se encuentra PHP CS Fixer/);
    await installFixer();
    taskHost.startError = new Error('task rejected');
    await section.handleAction('previewProject');
    assert.match(errors[1], /task rejected/);
});

test('preserves nonzero preview exit codes and diagnostics while printing the final file path', async () => {
    await installFixer(undefined, 8);
    const section = await configure();
    const selected = await write('src/chosen.php');
    pickAnswer = 'src/chosen.php';
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.equal(taskHost.results[0].exitCode, 8);
    assert.ok(taskHost.results[0].stdout.startsWith(`PHP CS Fixer — Previsualización\nFichero: ${selected}\n`));
    assert.ok(taskHost.results[0].stdout.endsWith(`Fin de previsualización — PHP CS Fixer\nFichero: ${selected}\n`));
    assert.equal(taskHost.results[0].stderr, 'Diagnóstico de PHP CS Fixer\n');
    assert.match(await fs.readFile(selected, 'utf8'), /before Fixer/);
});

test('uses the active root in multi-root workspaces and keeps it when focus changes during file selection', async () => {
    const section = await configure();
    const first = project;
    project = path.join(sandbox, 'second project');
    await fs.mkdir(project);
    const executable = await installFixer();
    vscode.workspace.workspaceFolders.push({ uri: uri(project) });
    const selected = await write('fuentes/chosen.php');
    activate(selected);
    await section.handleAction('createConfiguration');
    // Un editor no PHP mantiene seleccionada esta raíz y abre el selector.
    vscode.window.activeTextEditor.document.languageId = 'plaintext';
    pickAnswer = 'fuentes/chosen.php';
    beforePick = () => { vscode.window.activeTextEditor = { document: { uri: uri(path.join(first, 'other.php')) } }; };
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.equal((await readInvocation()).executable, executable);
    assert.equal(taskHost.runs[0].execution.options.cwd, project);
    assert.equal(taskHost.runs[0].execution.args.at(-1), selected);
    assert.ok(taskHost.runs[0].execution.args.includes(`--config=${project}/.php-cs-fixer.php`));
});

test('real PHP CS Fixer respects dry runs, the supplied configuration and exclusions in both scopes', { skip: !realFixer }, async () => {
    process.env.PATH = systemPath;
    const local = path.join(project, 'vendor/bin/php-cs-fixer');
    await fs.mkdir(path.dirname(local), { recursive: true });
    await fs.symlink(realFixer, local);
    const section = await configure();
    const source = '<?php\nfunction demo( $x ){return $x+1;}\n';
    const input = await write('input.php', source);
    const other = await write('src/second.php', source);
    const excluded = ['.hidden.php', '.cache/ignored.php', ...['igep', 'templates_c', 'wscomun', 'jasper', 'custom', 'doc', 'bbdd', 'vendor', 'node_modules', '.git', '.svn', '.hg'].map(directory => `src/nested/${directory}/ignored.php`)];
    for (const file of excluded) await write(file, source);
    await assert.rejects(fs.stat(path.join(project, 'fuentes')), { code: 'ENOENT' });
    await section.handleAction('previewProject');
    await taskHost.running;
    assert.equal(taskHost.results.at(-1).exitCode, 8);
    assert.match(taskHost.results.at(-1).error.stdout + taskHost.results.at(-1).error.stderr, /---|\+\+\+/);
    assert.equal(await fs.readFile(input, 'utf8'), source);
    activate(input);
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.equal(taskHost.results.at(-1).exitCode, 8);
    assert.equal(await fs.readFile(input, 'utf8'), source);
    warningAnswer = 'Aceptar';
    await section.handleAction('fixSelectedFile');
    await taskHost.running;
    assert.equal(taskHost.results.at(-1).exitCode, 0);
    assert.notEqual(await fs.readFile(input, 'utf8'), source);
    assert.equal(await fs.readFile(other, 'utf8'), source);
    await section.handleAction('fixProject');
    await taskHost.running;
    assert.equal(taskHost.results.at(-1).exitCode, 0);
    assert.notEqual(await fs.readFile(other, 'utf8'), source);
    for (const file of excluded) assert.equal(await fs.readFile(path.join(project, file), 'utf8'), source, file);
    activate(path.join(project, 'src/nested/doc/ignored.php'));
    await section.handleAction('fixSelectedFile');
    await taskHost.running;
    assert.equal(taskHost.results.at(-1).exitCode, 0);
    assert.equal(await fs.readFile(path.join(project, 'src/nested/doc/ignored.php'), 'utf8'), source);
    assert.equal(errors.length, 0);
});
