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
const taskHost = createTaskHost(execution => exec(execution.process, execution.args, execution.options));
const uri = fsPath => ({ fsPath, scheme: 'file' });
let sandbox, project, testHome, warnings, errors, information, saveResult, saveCalls;
let picks, pickAnswer, searchCalls, beforePick, fileSaveCalls, fileSaveResult;
let warningActions, warningAnswer;
const modalConfirmation = {
    options: { modal: true },
    actions: [{ title: 'Aceptar' }, { title: 'Cancelar', isCloseAffordance: true }]
};
const vscode = {
    ...taskHost.api,
    TaskPanelKind: { Dedicated: 2 },
    Uri: {
        file: uri,
        joinPath: (root, ...parts) => uri(path.join(root.fsPath, ...parts))
    },
    RelativePattern: class {
        constructor(baseUri, pattern) { Object.assign(this, { baseUri, pattern }); }
    },
    workspace: {
        getWorkspaceFolder: resource => vscode.workspace.workspaceFolders?.find(folder =>
            resource.fsPath === folder.uri.fsPath || resource.fsPath.startsWith(`${folder.uri.fsPath}/`)),
        saveAll: async includeUntitled => {
            assert.equal(includeUntitled, false);
            saveCalls++;
            return saveResult;
        },
        findFiles: async (pattern, exclude) => {
            searchCalls.push({ pattern, exclude });
            assert.equal(pattern.pattern, '**/*');
            assert.equal(typeof exclude, 'string');
            // Devuelve todo para comprobar también el filtrado de resultados de la sección.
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
    if (name === 'node:os') return { ...os, homedir: () => testHome };
    return originalLoad.call(this, name, ...args);
};
const { RectorSection } = require('../out/sections/rector/RectorSection');
const RECTOR_CONFIGURATION = readFileSync(path.join(__dirname, '../assets/templates/rector.php'), 'utf8');
const { sectionMarkup } = require('../out/sections/WebviewSection');
Module._load = originalLoad;

beforeEach(async t => {
    sandbox = await fs.mkdtemp(path.join(os.tmpdir(), 'gvhidra rector '));
    const directory = sandbox;
    t.after(() => fs.rm(directory, { recursive: true, force: true }));
    project = path.join(sandbox, 'project\'s $(touch NEVER_EXECUTED) `literal`');
    testHome = path.join(sandbox, 'home');
    await fs.mkdir(project);
    await fs.mkdir(testHome);
    const environment = { PATH: path.join(sandbox, 'bin'), COMPOSER_HOME: '', XDG_CONFIG_HOME: '' };
    const previous = Object.fromEntries(Object.keys(environment).map(key => [key, process.env[key]]));
    Object.assign(process.env, environment);
    t.after(() => {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete process.env[key];
            else process.env[key] = value;
        }
    });
    vscode.workspace.workspaceFolders = [{ uri: uri(project) }];
    vscode.workspace.textDocuments = [];
    vscode.window.activeTextEditor = undefined;
    warnings = [];
    warningActions = [];
    warningAnswer = undefined;
    errors = [];
    information = [];
    saveResult = true;
    saveCalls = 0;
    fileSaveCalls = 0;
    fileSaveResult = true;
    picks = [];
    pickAnswer = undefined;
    searchCalls = [];
    beforePick = undefined;
    taskHost.reset();
});

async function installRector(executable = path.join(project, 'vendor/bin/rector'), exitCode = 0) {
    await fs.mkdir(path.dirname(executable), { recursive: true });
    // Ejecutable real de prueba: registra los argumentos sin interpretar un shell.
    await fs.writeFile(executable, `#!${process.execPath}
const fs = require('node:fs');
const args = process.argv.slice(2);
fs.writeFileSync('rector-invocation.json', JSON.stringify({ args, cwd: process.cwd(), executable: process.argv[1] }));
fs.writeSync(1, 'Salida de Rector\\n');
fs.writeSync(2, 'Diagnóstico de Rector\\n');
const separator = args.indexOf('--');
const input = separator === -1 ? 'rector-test-input.php' : args[separator + 1];
if (!args.includes('--dry-run') && fs.existsSync(input)) {
    fs.writeFileSync(input, fs.readFileSync(input, 'utf8').replace('before Rector', 'after Rector'));
}
process.exit(${exitCode});
`);
    await fs.chmod(executable, 0o755);
    return executable;
}

async function configure(section = new RectorSection()) {
    await section.handleAction('createConfiguration');
    return section;
}

async function readInvocation() {
    return JSON.parse(await fs.readFile(path.join(project, 'rector-invocation.json'), 'utf8'));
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

async function writeProjectFile(relativePath, text = '<?php // before Rector\n') {
    const file = path.join(project, relativePath);
    await fs.mkdir(path.dirname(file), { recursive: true });
    await fs.writeFile(file, text);
    return file;
}

async function setActiveFile(relativePath, isDirty = false) {
    const file = await writeProjectFile(relativePath);
    const document = {
        uri: uri(file),
        isDirty,
        save: async () => {
            fileSaveCalls++;
            return fileSaveResult;
        }
    };
    vscode.workspace.textDocuments.push(document);
    vscode.window.activeTextEditor = { document };
    return file;
}

test('shows two preview/refactor rows and the configuration button, with only the executable status', async () => {
    const section = new RectorSection();
    let html = await section.render();
    assert.match(html, /section-rector/);
    assert.equal((html.match(/<button /g) ?? []).length, 5);
    const rows = [...html.matchAll(/<div class="button-row">([\s\S]*?)<\/div>/g)];
    assert.equal(rows.length, 2);
    assert.match(rows[0][1], /button--secondary[^>]+data-command="rector.previewProject"[^>]*>.*Previsualizar \(project\).*button--primary[^>]+data-command="rector.refactorProject"[^>]*>.*Refactorizar \(project\)/);
    assert.match(rows[1][1], /button--secondary[^>]+data-command="rector.previewSelectedFile"[^>]*>.*Previsualizar \(selected file\).*button--primary[^>]+data-command="rector.refactorSelectedFile"[^>]*>.*Refactorizar \(selected file\)/);
    assert.match(html, /button--secondary[^>]+data-command="rector.createConfiguration"[^>]*>.*Crear fichero configuración/);
    assert.match(html, /No disponible/);
    assert.doesNotMatch(html, /Ext\. instalada|Sin extensión|vix\.rector-vscode/);
    assert.equal((html.match(/class="section-status /g) ?? []).length, 1);
    await installRector();
    html = await section.render();
    assert.match(html, />Ready</);
    assert.doesNotMatch(html, /No disponible/);
    assert.match(html, /Ejecutable de Rector:.*project&#39;s/);
    assert.doesNotMatch(html, /Ext\. instalada|Sin extensión|vix\.rector-vscode/);
    assert.equal((html.match(/class="section-status /g) ?? []).length, 1);
    assert.equal(await section.handleAction('unknown'), false);
});

test('creates the supplied configuration in the project root instead of the active file directory', async () => {
    const activeDirectory = path.join(project, 'fuentes', 'nested');
    await fs.mkdir(activeDirectory, { recursive: true });
    vscode.window.activeTextEditor = { document: { uri: uri(path.join(activeDirectory, 'file.php')) } };
    const section = new RectorSection();
    assert.equal(await section.handleAction('createConfiguration'), true);
    assert.equal(await fs.readFile(path.join(project, 'rector.php'), 'utf8'), RECTOR_CONFIGURATION);
    for (const exclusion of ['doc', 'bbdd', 'rector.php', '*/.*']) {
        assert.ok(RECTOR_CONFIGURATION.includes(`'${exclusion}'`), exclusion);
    }
    await assert.rejects(fs.stat(path.join(activeDirectory, 'rector.php')), { code: 'ENOENT' });
    assert.equal(information.length, 1);
    assert.equal(warnings.length, 0);
    assert.equal(errors.length, 0);
});

test('overwrites an existing configuration with the supplied template only after accepting the prompt', async () => {
    const configuration = await writeProjectFile('rector.php', 'custom rules\n'.repeat(5000));
    warningAnswer = 'Aceptar';
    assert.equal(await new RectorSection().handleAction('createConfiguration'), true);
    assert.ok(warnings[0].includes(configuration));
    assert.match(warnings[0], /ya existe.*¿Deseas sobrescribirlo\?/);
    assert.deepEqual(warningActions, [modalConfirmation]);
    assert.equal(await fs.readFile(configuration, 'utf8'), RECTOR_CONFIGURATION);
    assert.equal(information.length, 1);
    assert.ok(information[0].includes(configuration));
    assert.equal(errors.length, 0);
});

test('cancelling or dismissing the overwrite prompt preserves the configuration without a success message', async () => {
    const configuration = await writeProjectFile('rector.php', 'custom rules');
    const section = new RectorSection();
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
    const configuration = path.join(project, 'rector.php');
    await fs.mkdir(configuration);
    warningAnswer = 'Aceptar';
    await new RectorSection().handleAction('createConfiguration');
    assert.ok((await fs.stat(configuration)).isDirectory());
    assert.equal(errors.length, 1);
    assert.ok(errors[0].includes(configuration));
    assert.equal(information.length, 0);
});

test('preserves existing configurations, directories and symlinks when the overwrite prompt is dismissed', async () => {
    const configuration = path.join(project, 'rector.php');
    const section = new RectorSection();
    await fs.writeFile(configuration, '<?php // project-specific rules\n');
    await section.handleAction('createConfiguration');
    assert.equal(await fs.readFile(configuration, 'utf8'), '<?php // project-specific rules\n');
    await fs.rm(configuration);
    await fs.mkdir(configuration);
    await section.handleAction('createConfiguration');
    assert.ok((await fs.stat(configuration)).isDirectory());
    await fs.rm(configuration, { recursive: true });
    const target = path.join(sandbox, 'existing-config.php');
    await fs.writeFile(target, 'preserve target');
    await fs.symlink(target, configuration);
    await section.handleAction('createConfiguration');
    assert.equal(await fs.readFile(target, 'utf8'), 'preserve target');
    await fs.rm(target);
    await section.handleAction('createConfiguration');
    assert.ok((await fs.lstat(configuration)).isSymbolicLink());
    await assert.rejects(fs.stat(target), { code: 'ENOENT' });
    assert.equal(warnings.length, 4);
    assert.equal(information.length, 0);
    assert.equal(errors.length, 0);
});

test('concurrent creation reserves the file once without overwriting it', async () => {
    const section = new RectorSection();
    await Promise.all([section.handleAction('createConfiguration'), section.handleAction('createConfiguration')]);
    assert.equal(await fs.readFile(path.join(project, 'rector.php'), 'utf8'), RECTOR_CONFIGURATION);
    assert.equal(information.length, 1);
    assert.equal(warnings.length, 1);
});

test('requires a project for every action and reports creation failures', async () => {
    const section = new RectorSection();
    vscode.workspace.workspaceFolders = undefined;
    for (const action of ['createConfiguration', 'refactorProject', 'previewProject', 'refactorSelectedFile', 'previewSelectedFile']) {
        assert.equal(await section.handleAction(action), true);
    }
    assert.equal(warnings.length, 5);
    assert.equal(taskHost.runs.length, 0);
    vscode.workspace.workspaceFolders = [{ uri: uri(path.join(sandbox, 'missing')) }];
    await section.handleAction('createConfiguration');
    assert.match(errors[0], /No se pudo crear.*rector.php/);
});

test('refuses to run without root rector.php even if a parent config or rector.php.dist exists', async () => {
    await installRector();
    await fs.writeFile(path.join(sandbox, 'rector.php'), '<?php // parent');
    await fs.writeFile(path.join(project, 'rector.php.dist'), '<?php // dist');
    const section = new RectorSection();
    for (const action of ['refactorProject', 'previewProject', 'refactorSelectedFile', 'previewSelectedFile']) {
        assert.equal(await section.handleAction(action), true);
    }
    assert.match(warnings[0], /Crear fichero configuración/);
    assert.equal(saveCalls, 0);
    assert.equal(taskHost.runs.length, 0);
    await fs.mkdir(path.join(project, 'rector.php'));
    await section.handleAction('refactorProject');
    assert.equal(warnings.length, 5);
    assert.equal(taskHost.runs.length, 0);
});

test('executes a real process with explicit root config, literal paths and no override of configured source paths', async () => {
    const executable = await installRector();
    const section = await configure();
    warningAnswer = 'Aceptar';
    assert.equal(await section.handleAction('refactorProject'), true);
    await taskHost.running;
    const invocation = JSON.parse(await fs.readFile(path.join(project, 'rector-invocation.json'), 'utf8'));
    assert.deepEqual(invocation, {
        args: ['process', '--config', path.join(project, 'rector.php')],
        cwd: project,
        executable
    });
    assert.equal(taskHost.runs[0].execution.process, executable);
    assert.equal(taskHost.runs[0].scope, vscode.workspace.workspaceFolders[0]);
    assert.equal(taskHost.runs[0].presentationOptions.reveal, vscode.TaskRevealKind.Always);
    assert.equal(taskHost.runs[0].presentationOptions.panel, vscode.TaskPanelKind.Dedicated);
    assert.equal(taskHost.results[0].exitCode, 0);
    assert.equal(saveCalls, 1);
    assert.match(warnings[0], /Rector modificará el código.*numerosas reglas de refactorización.*riesgo es elevado.*se requiere revisar los cambios/);
    assert.deepEqual(warningActions, [modalConfirmation]);
    assert.equal(errors.length, 0);
    await assert.rejects(fs.stat(path.join(project, 'NEVER_EXECUTED')), { code: 'ENOENT' });
});

test('does not execute when Rector is missing or saving documents fails', async () => {
    const section = await configure();
    await section.handleAction('refactorProject');
    assert.match(errors[0], /No se encuentra Rector/);
    assert.equal(saveCalls, 0);
    await installRector();
    saveResult = false;
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorProject');
    assert.equal(saveCalls, 1);
    assert.equal(taskHost.runs.length, 0);
});

test('prefers project, Composer global and PATH installations in order', async () => {
    process.env.COMPOSER_HOME = path.join(sandbox, 'composer custom');
    process.env.XDG_CONFIG_HOME = path.join(sandbox, 'xdg config');
    const candidates = [
        path.join(project, 'vendor/bin/rector'),
        path.join(process.env.COMPOSER_HOME, 'vendor/bin/rector'),
        path.join(process.env.XDG_CONFIG_HOME, 'composer/vendor/bin/rector'),
        path.join(testHome, '.config/composer/vendor/bin/rector'),
        path.join(testHome, '.composer/vendor/bin/rector'),
        path.join(process.env.PATH, 'rector')
    ];
    for (const candidate of candidates) await installRector(candidate);
    const section = await configure();
    warningAnswer = 'Aceptar';
    for (const candidate of candidates) {
        await section.handleAction('refactorProject');
        await taskHost.running;
        assert.equal(taskHost.runs.at(-1).execution.process, candidate);
        await fs.rm(candidate);
    }
    assert.equal(errors.length, 0);
});

test('ignores directories and files without execution permissions while resolving Rector', async () => {
    const local = await installRector();
    await fs.chmod(local, 0o644);
    const fallback = await installRector(path.join(process.env.PATH, 'rector'));
    const section = await configure();
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorProject');
    await taskHost.running;
    assert.equal(taskHost.runs.at(-1).execution.process, fallback);
    await fs.rm(local);
    await fs.mkdir(local);
    await section.handleAction('refactorProject');
    await taskHost.running;
    assert.equal(taskHost.runs.at(-1).execution.process, fallback);
});

test('uses the active project and re-resolves Rector when switching folders after render', async () => {
    await installRector();
    const section = await configure();
    await section.render();
    const otherProject = path.join(sandbox, 'other project');
    await fs.mkdir(otherProject);
    const executable = await installRector(path.join(otherProject, 'vendor/bin/rector'));
    vscode.workspace.workspaceFolders.push({ uri: uri(otherProject) });
    vscode.window.activeTextEditor = { document: { uri: uri(path.join(otherProject, 'file.php')) } };
    await section.handleAction('createConfiguration');
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorProject');
    await taskHost.running;
    assert.equal(taskHost.runs[0].execution.process, executable);
    assert.equal(taskHost.runs[0].execution.options.cwd, otherProject);
    assert.deepEqual(taskHost.runs[0].execution.args, ['process', '--config', path.join(otherProject, 'rector.php')]);
    assert.equal(await fs.readFile(path.join(otherProject, 'rector.php'), 'utf8'), RECTOR_CONFIGURATION);
});

test('reports task startup errors and leaves nonzero process output to the task terminal', async () => {
    await installRector(undefined, 42);
    const section = await configure();
    warningAnswer = 'Aceptar';
    taskHost.startError = new Error('task rejected');
    await section.handleAction('refactorProject');
    assert.match(errors[0], /No se pudo ejecutar Rector.*task rejected/);
    taskHost.startError = undefined;
    await section.handleAction('refactorProject');
    await taskHost.running;
    assert.equal(taskHost.results[0].exitCode, 42);
    assert.equal(await fs.readFile(path.join(project, 'rector.php'), 'utf8'), RECTOR_CONFIGURATION);
    await section.handleAction('previewProject');
    await taskHost.running;
    assert.equal(taskHost.results[1].exitCode, 42);
    assert.ok(taskHost.results[1].stdout.endsWith(`Fin de previsualización — Rector\nProyecto: ${project}\n`));
    assert.equal(taskHost.results[1].stderr, 'Diagnóstico de Rector\n');
});

test('preserves existing section headers and escapes multiple status labels and tooltips', () => {
    const existing = sectionMarkup('Tool', '', { status: 'Ready', statusTone: 'success' });
    assert.match(existing, /<span class="section-status section-status--success">Ready<\/span>/);
    const html = sectionMarkup('Tool', '', {
        statuses: [{ label: '<installed>', tone: 'success', tooltip: 'path "quoted" & <file>' }]
    });
    assert.match(html, /title="path &quot;quoted&quot; &amp; &lt;file&gt;">&lt;installed&gt;<\/span>/);
    assert.doesNotMatch(html, /<installed>|<file>/);
});

test('project preview adds dry-run without overriding configured paths and leaves source files unchanged', async () => {
    await installRector();
    const section = await configure();
    const input = await writeProjectFile('rector-test-input.php');
    await section.handleAction('previewProject');
    await taskHost.running;
    assert.deepEqual((await readInvocation()).args, ['process', '--config', path.join(project, 'rector.php'), '--dry-run']);
    assert.equal(taskHost.runs[0].name, 'Rector — Previsualizar — project');
    assert.equal(taskHost.runs[0].presentationOptions.echo, false);
    assert.equal(taskHost.results[0].stdout,
        `Rector — Previsualización\nProyecto: ${project}\n\nSalida de Rector\n\nFin de previsualización — Rector\nProyecto: ${project}\n`);
    assert.match(await fs.readFile(input, 'utf8'), /before Rector/);
    assert.equal(saveCalls, 1);
    assert.equal(warnings.length, 0);
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorProject');
    await taskHost.running;
    assert.equal(taskHost.runs[1].name, 'Refactorizar (project)');
    assert.match(await fs.readFile(input, 'utf8'), /after Rector/);
    assert.equal(warnings.length, 1);
});

test('previews and refactors only the active file, saving that document and preserving other files', async () => {
    await installRector();
    const section = await configure();
    const active = await setActiveFile("fuentes/active ' $(touch NEVER_EXECUTED) `literal`.php", true);
    const other = await writeProjectFile('rector-test-input.php');
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.deepEqual((await readInvocation()).args, [
        'process', '--config', path.join(project, 'rector.php'), '--dry-run', '--', active
    ]);
    assert.equal(taskHost.runs[0].name, `Rector — Previsualizar — ${path.relative(project, active)}`);
    assert.ok(taskHost.results[0].stdout.startsWith(`Rector — Previsualización\nFichero: ${active}\n`));
    assert.ok(taskHost.results[0].stdout.endsWith(`Fin de previsualización — Rector\nFichero: ${active}\n`));
    assert.match(await fs.readFile(active, 'utf8'), /before Rector/);
    assert.equal(warnings.length, 0);
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorSelectedFile');
    await taskHost.running;
    assert.deepEqual(taskHost.runs[1].execution.args, ['process', '--config', path.join(project, 'rector.php'), '--', active]);
    assert.equal(taskHost.runs[1].name, 'Refactorizar (selected file)');
    assert.match(await fs.readFile(active, 'utf8'), /after Rector/);
    assert.match(await fs.readFile(other, 'utf8'), /before Rector/);
    assert.equal(fileSaveCalls, 2);
    assert.equal(saveCalls, 0);
    assert.equal(picks.length, 0);
    assert.equal(searchCalls.length, 0);
    assert.equal(warnings.length, 1);
    assert.equal(taskHost.results.every(result => result.exitCode === 0), true);
    await assert.rejects(fs.stat(path.join(project, 'NEVER_EXECUTED')), { code: 'ENOENT' });
});

test('without an active file, lists eligible project files with relative paths and executes only the chosen file', async () => {
    await installRector();
    const section = await configure();
    const selected = await writeProjectFile('fuentes/chosen.php');
    await writeProjectFile('docs/readme.md');
    await writeProjectFile('.hidden/config.txt');
    await writeProjectFile('vendor/ignored-by-rector.php');
    const otherProject = path.join(sandbox, 'other project');
    await fs.mkdir(otherProject);
    const outside = path.join(otherProject, 'outside.php');
    await fs.writeFile(outside, '<?php // outside');
    vscode.workspace.workspaceFolders.push({ uri: uri(otherProject) });
    pickAnswer = 'fuentes/chosen.php';
    // Cambiar de editor con el selector abierto no cambia el proyecto de la operación.
    beforePick = () => { vscode.window.activeTextEditor = { document: { uri: uri(outside) } }; };
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    const labels = picks[0].items.map(item => item.label);
    assert.deepEqual(labels, [...labels].sort((a, b) => a.localeCompare(b)));
    for (const label of ['fuentes/chosen.php', 'docs/readme.md']) {
        assert.ok(labels.includes(label), label);
    }
    for (const label of ['.hidden/config.txt', 'vendor/ignored-by-rector.php', 'rector.php']) {
        assert.ok(!labels.includes(label), label);
    }
    assert.ok(!labels.some(label => label.includes('outside.php')));
    assert.equal(searchCalls[0].pattern.baseUri.fsPath, project);
    assert.match(searchCalls[0].exclude, /\*\*\/\.\*\/\*\*/);
    assert.match(searchCalls[0].exclude, /\*\*\/vendor\/\*\*/);
    assert.equal(taskHost.runs[0].execution.options.cwd, project);
    assert.deepEqual((await readInvocation()).args, [
        'process', '--config', path.join(project, 'rector.php'), '--dry-run', '--', selected
    ]);
    assert.equal(taskHost.runs[0].name, 'Rector — Previsualizar — fuentes/chosen.php');
    assert.ok(taskHost.results[0].stdout.startsWith(`Rector — Previsualización\nFichero: ${selected}\n`));
    assert.ok(taskHost.results[0].stdout.endsWith(`Fin de previsualización — Rector\nFichero: ${selected}\n`));
    assert.match(await fs.readFile(selected, 'utf8'), /before Rector/);
    vscode.window.activeTextEditor = undefined;
    beforePick = undefined;
    warningAnswer = 'Aceptar';
    await section.handleAction('refactorSelectedFile');
    await taskHost.running;
    assert.deepEqual(taskHost.runs[1].execution.args, ['process', '--config', path.join(project, 'rector.php'), '--', selected]);
    assert.match(await fs.readFile(selected, 'utf8'), /after Rector/);
    assert.equal(picks.length, 2);
    assert.equal(saveCalls, 0);
});

test('falls back to the picker for untitled documents, missing files and files outside the project boundary', async () => {
    await installRector();
    const section = await configure();
    const selected = await writeProjectFile('fuentes/chosen.php');
    const outside = `${project}-outside.php`;
    await fs.writeFile(outside, 'outside');
    pickAnswer = 'fuentes/chosen.php';
    for (const activeUri of [
        { fsPath: 'Untitled-1', scheme: 'untitled' },
        uri(path.join(project, 'missing.php')),
        uri(outside)
    ]) {
        vscode.window.activeTextEditor = { document: { uri: activeUri } };
        await section.handleAction('previewSelectedFile');
        await taskHost.running;
        assert.equal(taskHost.runs.at(-1).execution.args.at(-1), selected);
    }
    assert.equal(picks.length, 3);
    assert.equal(await fs.readFile(outside, 'utf8'), 'outside');
});

test('excludes hidden folders and every Rector skip path at any depth while keeping similarly named paths', async () => {
    await installRector();
    const section = await configure();
    const allowed = [
        'fuentes/chosen.php',
        'fuentes/normal.test.php',
        'fuentes/templates_c-extra/keep.php',
        'fuentes/bbdd-backup/keep.php',
        'docs/vendor-note.md',
        'docs/gvHidraConfig.xml.bak',
        'gvHidraConfiguration.php'
    ];
    const excludedDirectories = ['igep', 'templates_c', 'wscomun', 'jasper', 'custom', 'doc', 'bbdd', 'vendor', 'node_modules', '.git', '.svn', '.hg'];
    const excluded = [
        ...excludedDirectories.flatMap(directory => [`${directory}/ignored.php`, `fuentes/nested/${directory}/ignored.php`]),
        '.cache/hidden.php',
        'fuentes/nested/.vscode/settings.json',
        'fuentes/.hidden/deep/file.php',
        '.env',
        '.gitignore',
        '.rector.php',
        'fuentes/nested/.local.php',
        'fuentes/.env.local',
        'fuentes/nested/rector.php',
        'gvHidraConfig.xml',
        'fuentes/nested/gvHidraConfigApp.xml'
    ];
    for (const file of [...allowed, ...excluded]) await writeProjectFile(file);
    pickAnswer = 'fuentes/chosen.php';
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.deepEqual(picks[0].items.map(item => item.label), [...allowed].sort((a, b) => a.localeCompare(b)));
    const searchExclusion = searchCalls[0].exclude;
    for (const directory of excludedDirectories) {
        assert.ok(searchExclusion.includes(`**/${directory}/**`), directory);
    }
    assert.ok(searchExclusion.includes('**/.*/**'));
    assert.ok(searchExclusion.includes('**/.*,'));
    assert.ok(searchExclusion.includes('**/gvHidraConfig*.xml'));
    pickAnswer = 'vendor/ignored.php';
    await section.handleAction('refactorSelectedFile');
    assert.equal(taskHost.runs.length, 1);
});

test('cancelling the file picker or deleting the chosen file never starts a project-wide run', async () => {
    await installRector();
    const section = await configure();
    const selected = await writeProjectFile('fuentes/chosen.php');
    for (const action of ['previewSelectedFile', 'refactorSelectedFile']) {
        await section.handleAction(action);
    }
    assert.equal(picks.length, 2);
    assert.equal(taskHost.runs.length, 0);
    assert.equal(saveCalls, 0);
    pickAnswer = 'fuentes/chosen.php';
    beforePick = () => fs.rm(selected);
    await section.handleAction('refactorSelectedFile');
    assert.match(warnings[0], /El fichero ya no existe/);
    assert.equal(taskHost.runs.length, 0);
});

test('failure to save the selected document prevents both preview and refactoring', async () => {
    await installRector();
    const section = await configure();
    await setActiveFile('fuentes/dirty.php', true);
    fileSaveResult = false;
    warningAnswer = 'Aceptar';
    for (const action of ['previewSelectedFile', 'refactorSelectedFile']) {
        await section.handleAction(action);
    }
    assert.equal(fileSaveCalls, 2);
    assert.equal(saveCalls, 0);
    assert.equal(taskHost.runs.length, 0);
});

test('cancelling or dismissing execution warnings preserves files without saving or starting a task in either scope', async () => {
    await installRector();
    const section = await configure();
    const input = await setActiveFile('rector-test-input.php', true);
    for (const action of ['refactorProject', 'refactorSelectedFile']) {
        for (const answer of ['Cancelar', undefined]) {
            warningAnswer = answer;
            assert.equal(await section.handleAction(action), true);
            assert.match(warnings.at(-1), /Rector modificará el código.*numerosas reglas de refactorización.*riesgo es elevado.*se requiere revisar los cambios/);
            assert.deepEqual(warningActions.at(-1), modalConfirmation);
            assert.equal(taskHost.runs.length, 0);
            assert.equal(saveCalls, 0);
            assert.equal(fileSaveCalls, 0);
            assert.equal(await fs.readFile(input, 'utf8'), '<?php // before Rector\n');
        }
    }
    assert.equal(warnings.length, 4);
    await assert.rejects(fs.stat(path.join(project, 'rector-invocation.json')), { code: 'ENOENT' });
});

test('selected-file actions use the active workspace root in a multi-root project', async () => {
    await installRector();
    const section = await configure();
    const firstProject = project;
    project = path.join(sandbox, 'second project');
    await fs.mkdir(project);
    const executable = await installRector();
    vscode.workspace.workspaceFolders.push({ uri: uri(project) });
    const selected = await setActiveFile('fuentes/active.php');
    await section.handleAction('createConfiguration');
    await section.handleAction('previewSelectedFile');
    await taskHost.running;
    assert.equal((await readInvocation()).executable, executable);
    assert.equal(taskHost.runs[0].execution.options.cwd, project);
    assert.deepEqual((await readInvocation()).args, [
        'process', '--config', path.join(project, 'rector.php'), '--dry-run', '--', selected
    ]);
    await assert.rejects(fs.stat(path.join(firstProject, 'rector-invocation.json')), { code: 'ENOENT' });
});
