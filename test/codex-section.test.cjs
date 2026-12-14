const assert = require('node:assert/strict');
const childProcess = require('node:child_process');
const { chmod, copyFile, mkdir, mkdtemp, readFile, rm, stat, writeFile } = require('node:fs/promises');
const http = require('node:http');
const Module = require('node:module');
const { tmpdir } = require('node:os');
const path = require('node:path');
const { test, beforeEach } = require('node:test');
const { promisify } = require('node:util');

const exec = promisify(childProcess.execFile);
const marketplaceUrl = 'https://gitlab.laberit.com/am/ia/plugins/am-marketplace/codex.git';
let answers, prompts, errors, information, warnings, picks, runs, runCommand, renderCount, sandbox;
let extensionPath, executable, directTimeout, terminals;
const architecture = process.arch === 'x64' ? 'x86_64' : process.arch === 'arm64' ? 'aarch64' : process.arch;
const platformDirectory = `${process.platform}-${architecture}`;
const vscode = {
    ProgressLocation: { Notification: 15 },
    extensions: {
        getExtension: id => {
            assert.equal(id, 'openai.chatgpt');
            return { extensionPath };
        }
    },
    workspace: {},
    window: {
        withProgress: async (_options, task) => task(),
        showInputBox: async options => { prompts.push(options); return answers.shift(); },
        showErrorMessage: async message => { errors.push(message); },
        showInformationMessage: async message => { information.push(message); },
        showWarningMessage: async message => { warnings.push(message); },
        showQuickPick: async (items, options) => { picks.push({ items, options }); },
        createTerminal: options => {
            const terminal = {
                options,
                commands: [],
                show() { this.shown = true; },
                sendText(text, addNewLine) { this.commands.push({ text, addNewLine }); }
            };
            terminals.push(terminal);
            return terminal;
        }
    }
};
const execFileMock = (file, args, options, callback) => {
    runs.push({ executable: file, args, options });
    return childProcess.execFile(file, args, { ...options, timeout: directTimeout ?? options.timeout }, callback);
};
execFileMock[promisify.custom] = async (executable, args, options) => {
    runs.push({ executable, args, options });
    return runCommand(executable, args, options);
};
const originalLoad = Module._load;
Module._load = function (name, ...args) {
    if (name === 'vscode') return vscode;
    if (name === 'node:child_process') return { ...childProcess, execFile: execFileMock };
    return originalLoad.call(this, name, ...args);
};
const { CodexSection } = require('../out/sections/codex/CodexSection');
const { readInstalledSkills } = require('../out/sections/codex/CodexSkills');
const { promptForMarketplaceGitEnvironment } = require('../out/sections/codex/MarketplaceGitAuthentication');
Module._load = originalLoad;

beforeEach(async t => {
    sandbox = await mkdtemp(path.join(tmpdir(), "gvhidra codex's "));
    const directory = sandbox;
    extensionPath = path.join(sandbox, 'registered-openai-extension');
    executable = path.join(extensionPath, 'bin', platformDirectory, 'codex');
    await mkdir(path.dirname(executable), { recursive: true });
    await writeFile(executable, '');
    await chmod(executable, 0o755);
    const config = path.join(directory, 'gitconfig');
    await writeFile(config, '[credential]\n\thelper =\n');
    // Keep real Git calls isolated from the user's credentials and configuration.
    const isolatedEnvironment = {
        GIT_CONFIG_NOSYSTEM: '1',
        GIT_CONFIG_GLOBAL: config,
        GIT_CONFIG_COUNT: '1',
        GIT_CONFIG_KEY_0: 'credential.interactive',
        GIT_CONFIG_VALUE_0: 'false',
        GIT_ASKPASS: '',
        SSH_ASKPASS: ''
    };
    const previous = Object.fromEntries(Object.keys(isolatedEnvironment).map(key => [key, process.env[key]]));
    Object.assign(process.env, isolatedEnvironment);
    t.after(async () => {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete process.env[key];
            else process.env[key] = value;
        }
        await rm(directory, { recursive: true, force: true });
    });
    answers = [];
    prompts = [];
    errors = [];
    information = [];
    warnings = [];
    picks = [];
    terminals = [];
    runs = [];
    renderCount = 0;
    directTimeout = undefined;
    vscode.workspace.workspaceFolders = undefined;
    vscode.window.activeTextEditor = undefined;
    runCommand = async () => ({ stdout: '', stderr: '' });
});

function section() {
    return new CodexSection(() => { renderCount++; });
}

function authenticationError(detail = 'fatal: could not read Username for https://gitlab.laberit.com: terminal prompts disabled') {
    return Object.assign(new Error('Codex could not clone the marketplace'), { stderr: detail });
}

test('installs without prompting when Git already has access', async () => {
    assert.equal(await section().handleAction('installMarketplace'), true);
    assert.equal(prompts.length, 0);
    assert.equal(runs.length, 1);
    assert.deepEqual(runs[0].args, ['plugin', 'marketplace', 'add', marketplaceUrl, '--ref', 'main']);
    assert.equal(runs[0].options.env.GIT_TERMINAL_PROMPT, '0');
    assert.equal(information.length, 1);
    assert.equal(errors.length, 0);
    assert.equal(renderCount, 1);
});

test('missing credentials prompt for a username and masked token, then retry with working Git authentication', async () => {
    const password = "p@ss'\" $(touch NEVER_EXECUTED)`literal`=$value";
    const config = process.env.GIT_CONFIG_GLOBAL;
    const before = await readFile(config, 'utf8');
    answers = ['  laberit-user  ', password];
    runCommand = async (_executable, _args, options) => {
        if (runs.length === 1) throw authenticationError();
        // Exercise the actual Git credential protocol and shell helper, including special characters.
        const pending = exec('git', ['credential', 'fill'], { env: options.env, cwd: sandbox, timeout: 10000 });
        pending.child.stdin.end(`url=${marketplaceUrl}\n\n`);
        const { stdout } = await pending;
        assert.ok(stdout.includes('username=laberit-user\n'));
        assert.ok(stdout.includes(`password=${password}\n`));
        return { stdout: '', stderr: '' };
    };

    await section().handleAction('installMarketplace');
    assert.equal(runs.length, 2);
    assert.equal(prompts.length, 2);
    assert.equal(prompts[1].password, true);
    assert.match(prompts[1].prompt, /token/);
    assert.deepEqual(runs[1].args, runs[0].args);
    assert.equal(information.length, 1);
    assert.deepEqual(errors, []);
    assert.equal(renderCount, 1);
    assert.equal(process.env.GVHIDRA_MARKETPLACE_GIT_PASSWORD, undefined);
    assert.equal(process.env.GVHIDRA_GIT_PASSWORD, undefined);
    assert.equal(await readFile(config, 'utf8'), before);
    await assert.rejects(stat(path.join(sandbox, 'NEVER_EXECUTED')), { code: 'ENOENT' });
});

test('cancelling either prompt stops installation without success or error notifications', async () => {
    runCommand = async () => { throw authenticationError(); };
    for (const responses of [[undefined], ['user', undefined]]) {
        answers = [...responses];
        const previousRuns = runs.length;
        await section().handleAction('installMarketplace');
        assert.equal(runs.length, previousRuns + 1);
    }
    assert.equal(information.length, 0);
    assert.equal(errors.length, 0);
    assert.equal(renderCount, 0);
});

test('network errors do not request GitLab credentials', async () => {
    runCommand = async () => { throw authenticationError('fatal: Could not resolve host: gitlab.laberit.com'); };
    await section().handleAction('installMarketplace');
    assert.equal(prompts.length, 0);
    assert.equal(runs.length, 1);
    assert.match(errors[0], /Could not resolve host/);
    assert.equal(information.length, 0);
    assert.equal(renderCount, 0);
});

test('rejected saved credentials allow a retry, and an invalid token reports failure without looping', async () => {
    answers = ['user', 'invalid-token'];
    runCommand = async () => { throw authenticationError('remote: HTTP Basic: Access denied\nfatal: Authentication failed'); };
    await section().handleAction('installMarketplace');
    assert.equal(runs.length, 2);
    assert.equal(prompts.length, 2);
    assert.match(errors[0], /Authentication failed/);
    assert.equal(information.length, 0);
    assert.equal(renderCount, 0);
});

test('empty credentials and credential protocol injection never reach the installation command', async () => {
    runCommand = async () => { throw authenticationError(); };
    for (const responses of [[' '], ['user\npassword=bad'], ['user', ''], ['user', 'bad\npassword'], ['user', 'bad\0password']]) {
        answers = [...responses];
        const previousRuns = runs.length;
        await section().handleAction('installMarketplace');
        assert.equal(runs.length, previousRuns + 1);
    }
    assert.equal(information.length, 0);
    assert.equal(errors.length, 0);
});

test('temporary credentials authenticate a real HTTP Git request and remain scoped to that repository', async t => {
    const username = 'test-user';
    const password = 'test-token';
    const authorization = `Basic ${Buffer.from(`${username}:${password}`).toString('base64')}`;
    let authenticated = 0;
    const server = http.createServer((request, response) => {
        if (request.headers.authorization !== authorization) {
            response.writeHead(401, { 'WWW-Authenticate': 'Basic realm="GitLab"' });
            response.end();
            return;
        }
        authenticated++;
        response.writeHead(200, { 'Content-Type': 'text/plain' });
        response.end(request.url.endsWith('/HEAD') ? 'ref: refs/heads/main\n' : '');
    });
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
    });
    t.after(() => new Promise(resolve => server.close(resolve)));
    const url = `http://127.0.0.1:${server.address().port}/marketplace.git`;
    answers = [username, password];
    const environment = await promptForMarketplaceGitEnvironment(url);
    await exec('git', ['ls-remote', url], { env: environment, cwd: sandbox, timeout: 10000 });
    assert.ok(authenticated > 0);

    for (const variant of [url, url + '/', url.replace(/\.git$/, ''), url.replace(/\.git$/, '/')]) {
        const pending = exec('git', ['credential', 'fill'], { env: environment, cwd: sandbox, timeout: 10000 });
        pending.child.stdin.end(`url=${variant}\n\n`);
        const { stdout } = await pending;
        assert.ok(stdout.includes(`username=${username}\n`));
        assert.ok(stdout.includes(`password=${password}\n`));
    }
    for (const other of [
        url.replace('/marketplace.git', '/other.git'),
        url.replace('/marketplace.git', '/marketplace-other.git'),
        url.replace('127.0.0.1', 'localhost'),
        url.replace('http:', 'https:')
    ]) {
        const pending = exec('git', ['credential', 'fill'], { env: environment, cwd: sandbox, timeout: 10000 });
        pending.child.stdin.end(`url=${other}\n\n`);
        await assert.rejects(pending, error => {
            assert.match(error.stderr, /could not read Username/);
            assert.ok(!error.stderr.includes(password));
            return true;
        });
    }
});

async function appServerFixture(scenario = {}) {
    await copyFile(path.join(__dirname, 'support', 'codex-app-server.cjs'), executable);
    await writeFile(executable + '.json', JSON.stringify(scenario));
    await chmod(executable, 0o755);
}

function skill(name, enabled = true, scope = 'user') {
    return { name, description: `Description of ${name}`, path: `/skills/${name}/SKILL.md`, enabled, scope };
}

test('renders a secondary skills button using the registered extension binary for this architecture', async () => {
    runCommand = async () => ({ stdout: 'codex-cli 1.2.3\n', stderr: '' });
    const markup = await section().render();
    assert.match(markup, /button--secondary[^>]+data-command="codex.listSkills"/);
    assert.match(markup, /Listar skills instaladas/);
    assert.match(markup, /<div class="button-column">[\s\S]*data-command="codex.listSkills"[\s\S]*button--secondary[^>]+data-command="codex.upgradeMarketplace"[\s\S]*Actualizar am-marketplace[\s\S]*<\/div>/);
    assert.match(markup, /1\.2\.3/);
    assert.equal(runs[0].executable, executable);
    assert.deepEqual(runs[0].args, ['--version']);
});

test('lists enabled, disabled and plugin skills from the extension app-server for the active workspace', async () => {
    await appServerFixture({ skills: [skill('zeta'), { ...skill('plugin:alpha', false, 'repo'), pluginId: 'plugin' }] });
    vscode.workspace.workspaceFolders = [{ uri: { fsPath: sandbox } }];
    const activeFolder = path.join(sandbox, 'active project');
    await mkdir(activeFolder);
    vscode.window.activeTextEditor = { document: { uri: { fsPath: path.join(activeFolder, 'file.php') } } };
    vscode.workspace.getWorkspaceFolder = () => ({ uri: { fsPath: activeFolder } });
    assert.equal(await section().handleAction('listSkills'), true);
    assert.equal(runs.length, 1);
    assert.equal(runs[0].executable, executable);
    assert.deepEqual(runs[0].args, ['app-server']);
    assert.equal(runs[0].options.cwd, activeFolder);
    const messages = (await readFile(executable + '.requests', 'utf8')).trim().split('\n').map(JSON.parse);
    assert.deepEqual(messages.map(message => message.method), ['initialize', 'initialized', 'skills/list']);
    assert.deepEqual(messages[2].params, { cwds: [activeFolder], forceReload: true });
    assert.deepEqual(picks[0].items.map(item => item.label), ['plugin:alpha', 'zeta']);
    assert.match(picks[0].items[0].description, /Deshabilitada/);
    assert.match(picks[0].items[0].detail, /Description of plugin:alpha\n\/skills\/plugin:alpha\/SKILL.md/);
    assert.deepEqual(errors, []);
    assert.equal(renderCount, 0);
});

test('uses the home directory without a project and reports an empty skills list', async () => {
    await appServerFixture();
    await section().handleAction('listSkills');
    assert.equal(runs[0].options.cwd, require('node:os').homedir());
    assert.deepEqual(information, ['No hay skills instaladas en el Codex de VS Code.']);
    assert.deepEqual(picks, []);
    assert.deepEqual(errors, []);
});

test('shows skill loading errors alongside the skills that were loaded', async () => {
    await appServerFixture({ skills: [skill('valid')], errors: [{ path: '/bad/SKILL.md', message: 'Invalid metadata' }] });
    await section().handleAction('listSkills');
    assert.match(warnings[0], /\/bad\/SKILL.md: Invalid metadata/);
    assert.equal(picks[0].items.length, 1);
    assert.deepEqual(information, []);
});

test('reports protocol failures, malformed responses and early exit instead of an empty skills list', async () => {
    for (const scenario of [
        { initializeError: true }, { rpcError: true }, { malformed: true }, { invalidSkills: true }, { earlyExit: true }
    ]) {
        await appServerFixture(scenario);
        await section().handleAction('listSkills');
    }
    assert.equal(errors.length, 5);
    assert.match(errors[0], /Initialization failed/);
    assert.match(errors[1], /Skills failed/);
    assert.match(errors[3], /lista de skills no válida/);
    assert.match(errors[4], /finalizó sin devolver/);
    assert.deepEqual(information, []);
    assert.deepEqual(picks, []);
});

test('terminates an unresponsive app-server when the query times out', async () => {
    await appServerFixture({ hang: true });
    directTimeout = 250;
    await assert.rejects(readInstalledSkills(executable, sandbox));
});

test('does not use PATH, another architecture or a cached executable when the registered binary is unavailable', async () => {
    const value = section();
    await value.render();
    const wrongArchitecture = path.join(extensionPath, 'bin', 'other-architecture', 'codex');
    await mkdir(path.dirname(wrongArchitecture));
    await copyFile(executable, wrongArchitecture);
    await rm(executable);
    const previousRuns = runs.length;
    assert.equal(await value.handleAction('listSkills'), true);
    assert.equal(runs.length, previousRuns);
    assert.match(errors[0], /ejecutable de Codex instalado por la extensión/);
    assert.match(await value.render(), /No disponible/);
    assert.deepEqual(picks, []);
});

test('upgrades all marketplaces then am-marketplace in a visible terminal using the extension binary, even if the global upgrade fails', async () => {
    // The executable path already contains spaces and an apostrophe: exercise real Bash quoting.
    await writeFile(executable, `#!/bin/bash
printf '%s\\n' "$*" >> "\${BASH_SOURCE[0]}.calls"
if [[ "$1 $2 $3" != "plugin marketplace upgrade" ]]; then exit 64; fi
if [[ $# -eq 3 ]]; then exit 2; fi
`);
    vscode.workspace.workspaceFolders = [{ uri: { fsPath: sandbox } }];
    assert.equal(await section().handleAction('upgradeMarketplace'), true);
    assert.equal(terminals.length, 1);
    assert.equal(terminals[0].shown, true);
    assert.equal(terminals[0].options.cwd, sandbox);
    assert.equal(terminals[0].commands.length, 1);
    assert.equal(terminals[0].commands[0].addNewLine, true);
    await exec('/bin/bash', ['--noprofile', '--norc', '-c', terminals[0].commands[0].text], {
        cwd: sandbox, timeout: 10000
    });
    assert.equal(await readFile(executable + '.calls', 'utf8'),
        'plugin marketplace upgrade\nplugin marketplace upgrade am-marketplace\n');
    assert.deepEqual(runs, []);
    assert.deepEqual(errors, []);
    assert.deepEqual(information, []);
});

test('marketplace upgrade uses the home directory without an open project', async () => {
    await section().handleAction('upgradeMarketplace');
    assert.equal(terminals[0].options.cwd, require('node:os').homedir());
});

test('marketplace upgrade refuses to open a terminal without the extension executable', async () => {
    await rm(executable);
    assert.equal(await section().handleAction('upgradeMarketplace'), true);
    assert.deepEqual(terminals, []);
    assert.match(errors[0], /ejecutable de Codex instalado por la extensión/);
});
