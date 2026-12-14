import { execFile } from 'node:child_process';
import { constants } from 'node:fs';
import { access, readdir } from 'node:fs/promises';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import * as vscode from 'vscode';
import { WorkingDirectoryControl } from '../../common/WorkingDirectoryControl';
import { WebviewControls } from '../../webview/components/WebviewControls';
import { sectionMarkup, WebviewSection } from '../WebviewSection';
import { readInstalledSkills } from './CodexSkills';
import { isGitAuthenticationError, promptForMarketplaceGitEnvironment } from './MarketplaceGitAuthentication';

const execFileAsync = promisify(execFile);
const MARKETPLACE_NAME = 'am-marketplace';
const MARKETPLACE_URL = 'https://gitlab.laberit.com/am/ia/plugins/am-marketplace/codex.git';

interface CodexPlugin {
    pluginId: string;
    name: string;
    version?: string;
    installed?: boolean;
}

interface CodexPluginList {
    installed: CodexPlugin[];
    available: CodexPlugin[];
}

/** Gestiona Codex y los plugins publicados en el marketplace de Laberit. */
export class CodexSection extends WebviewSection {
    public readonly id = 'codex';

    private executable?: string;
    private version?: string;

    /**
     * Crea la sección y conserva la función que permite refrescar la vista.
     *
     * @param requestRender Callback que solicita un nuevo renderizado del Webview.
     */
    public constructor(private readonly requestRender: () => void) {
        super();
    }

    /**
     * Localiza el Codex incluido en la extensión de VS Code y muestra su versión.
     *
     * @returns Marcado HTML de la sección y de las acciones disponibles.
     */
    public async render(): Promise<string> {
        this.executable = await findCodexExecutable();
        this.version = this.executable
            ? await readCodexVersion(this.executable)
            : undefined;

        if (!this.executable) {
            return sectionMarkup(
                'Codex',
                '<p class="repository-kind">No se encuentra Codex en la extensión OpenAI ChatGPT de VS Code.</p>',
                { icon: 'sparkles', status: 'No disponible', statusTone: 'warning' }
            );
        }

        return sectionMarkup('Codex', [
            WebviewControls.setButton(
                `${this.id}.installMarketplace`,
                'Instalar am-marketplace',
                {
                    variant: 'primary',
                    icon: 'download',
                    tooltip: 'Añadir el marketplace de plugins de Laberit'
                }
            ),
            WebviewControls.setButton(
                `${this.id}.installMarketplacePlugin`,
                'Instalar skills del am-marketplace',
                {
                    variant: 'primary',
                    icon: 'sparkles',
                    tooltip: 'Consultar y seleccionar un plugin disponible'
                }
            ),
            `<div class="button-column">${WebviewControls.setButton(
                `${this.id}.listSkills`,
                'Listar skills instaladas',
                {
                    variant: 'secondary',
                    icon: 'book',
                    tooltip: 'Listar las skills del Codex incluido en la extensión de VS Code'
                }
            )}${WebviewControls.setButton(
                `${this.id}.upgradeMarketplace`,
                'Actualizar am-marketplace',
                {
                    variant: 'secondary',
                    icon: 'refresh',
                    tooltip: 'Actualizar am-marketplace en la terminal con el Codex de VS Code'
                }
            )}</div>`
        ].join(''), {
            icon: 'sparkles',
            status: this.version ?? 'Instalado',
            statusTone: 'success'
        });
    }

    /**
     * Ejecuta una acción publicada por la sección.
     *
     * @param action Nombre local de la acción solicitada.
     * @returns `true` si la acción es conocida; en caso contrario, `false`.
     */
    public async handleAction(action: string): Promise<boolean> {
        if (action === 'installMarketplace') {
            await this.installMarketplace();
            return true;
        }
        if (action === 'installMarketplacePlugin') {
            await this.chooseAndInstallPlugin();
            return true;
        }
        if (action === 'listSkills') {
            await this.listSkills();
            return true;
        }
        if (action === 'upgradeMarketplace') {
            await this.upgradeMarketplace();
            return true;
        }
        return false;
    }

    /**
     * Obtiene el ejecutable de Codex y muestra un error si no está disponible.
     *
     * @returns Ruta del ejecutable o `undefined` cuando no se encuentra.
     */
    private async requireExecutable(): Promise<string | undefined> {
        this.executable = await findCodexExecutable();
        if (!this.executable) {
            void vscode.window.showErrorMessage(
                'No se encuentra el ejecutable de Codex instalado por la extensión OpenAI ChatGPT de VS Code.'
            );
        }
        return this.executable;
    }

    /** Muestra las skills que el Codex de VS Code descubre para el proyecto activo. */
    private async listSkills(): Promise<void> {
        const executable = await this.requireExecutable();
        if (!executable) {
            return;
        }

        try {
            const cwd = WorkingDirectoryControl.current()?.fsPath ?? homedir();
            const { skills, errors } = await vscode.window.withProgress(
                { location: vscode.ProgressLocation.Notification, title: 'Consultando skills instaladas…' },
                () => readInstalledSkills(executable, cwd)
            );
            if (errors.length > 0) {
                void vscode.window.showWarningMessage(
                    `No se pudieron cargar algunas skills:\n${errors.join('\n')}`
                );
            }
            if (skills.length === 0) {
                if (errors.length === 0) {
                    void vscode.window.showInformationMessage('No hay skills instaladas en el Codex de VS Code.');
                }
                return;
            }
            await vscode.window.showQuickPick(
                skills.map(skill => ({
                    label: skill.name,
                    description: `${skill.scope} · ${skill.enabled ? 'Habilitada' : 'Deshabilitada'}`,
                    detail: `${skill.description}\n${skill.path}`
                })),
                {
                    title: 'Skills instaladas en Codex de VS Code',
                    placeHolder: 'Filtra las skills por nombre, descripción o ruta',
                    matchOnDescription: true,
                    matchOnDetail: true
                }
            );
        } catch (error) {
            showCodexError('No se pudieron listar las skills instaladas', error);
        }
    }

    /** Envía ambas actualizaciones a la terminal con el ejecutable de Codex de VS Code. */
    private async upgradeMarketplace(): Promise<void> {
        const executable = await this.requireExecutable();
        if (!executable) {
            return;
        }

        try {
            const command = `'${executable.replace(/'/g, `'"'"'`)}'`;
            const terminal = vscode.window.createTerminal({
                name: 'GVHidra — Codex',
                cwd: WorkingDirectoryControl.current()?.fsPath ?? homedir()
            });
            terminal.show(true);
            // Actualiza am-marketplace aunque falle la actualización global de marketplaces.
            terminal.sendText(
                `${command} plugin marketplace upgrade; ${command} plugin marketplace upgrade ${MARKETPLACE_NAME}`,
                true
            );
        } catch (error) {
            showCodexError('No se pudo iniciar la actualización de am-marketplace', error);
        }
    }

    /**
     * Registra el marketplace de Laberit mediante la CLI de Codex.
     *
     * @returns Promesa que finaliza después del intento de instalación.
     */
    private async installMarketplace(): Promise<void> {
        const executable = await this.requireExecutable();
        if (!executable) {
            return;
        }

        try {
            const args = ['plugin', 'marketplace', 'add', MARKETPLACE_URL, '--ref', 'main'];
            const title = 'Instalando am-marketplace…';
            try {
                await runCodexWithProgress(executable, args, title, {
                    ...process.env,
                    GIT_TERMINAL_PROMPT: '0'
                });
            } catch (error) {
                if (!isGitAuthenticationError(error)) {
                    throw error;
                }
                const environment = await promptForMarketplaceGitEnvironment(MARKETPLACE_URL);
                if (!environment) {
                    return;
                }
                await runCodexWithProgress(executable, args, title, environment);
            }
            void vscode.window.showInformationMessage('am-marketplace se ha instalado correctamente.');
            this.requestRender();
        } catch (error) {
            showCodexError('No se pudo instalar am-marketplace', error);
        }
    }

    /**
     * Consulta los plugins disponibles, solicita una selección e instala el elegido.
     *
     * @returns Promesa que finaliza tras instalar o cancelar la selección.
     */
    private async chooseAndInstallPlugin(): Promise<void> {
        const executable = await this.requireExecutable();
        if (!executable) {
            return;
        }

        let plugins: CodexPluginList;
        try {
            const { stdout } = await runCodexWithProgress(
                executable,
                ['plugin', 'list', '--marketplace', MARKETPLACE_NAME, '--available', '--json'],
                'Consultando skills de am-marketplace…'
            );
            plugins = parsePluginList(stdout);
        } catch (error) {
            showCodexError(
                'No se pudieron consultar las skills. Comprueba que am-marketplace esté instalado',
                error
            );
            return;
        }

        if (plugins.available.length === 0) {
            void vscode.window.showInformationMessage(
                'No hay nuevas skills disponibles en am-marketplace.'
            );
            return;
        }

        const selection = await vscode.window.showQuickPick(
            plugins.available.map(plugin => ({
                label: plugin.name,
                description: plugin.version ? `v${plugin.version}` : undefined,
                detail: plugin.pluginId,
                pluginId: plugin.pluginId
            })),
            {
                title: 'Skills disponibles en am-marketplace',
                placeHolder: 'Selecciona la skill que quieres instalar',
                matchOnDescription: true,
                matchOnDetail: true
            }
        );
        if (!selection) {
            return;
        }

        try {
            await runCodexWithProgress(
                executable,
                ['plugin', 'add', selection.pluginId],
                `Instalando ${selection.label}…`
            );
            void vscode.window.showInformationMessage(`${selection.label} se ha instalado correctamente.`);
        } catch (error) {
            showCodexError(`No se pudo instalar ${selection.label}`, error);
        }
    }
}

/**
 * Prioriza la extensión ChatGPT registrada en VS Code. Si no está registrada,
 * busca sus instalaciones remota y local, de la más reciente a la más antigua.
 * Solo acepta el binario de la plataforma y arquitectura actuales; nunca usa PATH.
 *
 * @returns Ruta del primer ejecutable accesible o `undefined` si no existe.
 */
async function findCodexExecutable(): Promise<string | undefined> {
    const extension = vscode.extensions.getExtension('openai.chatgpt');
    if (extension) {
        return accessibleCodexExecutable(extension.extensionPath);
    }

    const extensionRoots = [
        join(homedir(), '.vscode-server', 'extensions'),
        join(homedir(), '.vscode-server-insiders', 'extensions'),
        join(homedir(), '.vscode', 'extensions'),
        join(homedir(), '.vscode-insiders', 'extensions')
    ];

    for (const extensionRoot of extensionRoots) {
        let extensionNames: string[];
        try {
            extensionNames = (await readdir(extensionRoot))
                .filter(name => name.startsWith('openai.chatgpt-'))
                .sort((left, right) => right.localeCompare(left, undefined, { numeric: true }));
        } catch {
            continue;
        }

        for (const extensionName of extensionNames) {
            const executable = await accessibleCodexExecutable(join(extensionRoot, extensionName));
            if (executable) {
                return executable;
            }
        }
    }
    return undefined;
}

/** Resuelve únicamente el binario de Codex correspondiente al host actual. */
async function accessibleCodexExecutable(extensionPath: string): Promise<string | undefined> {
    const architecture = process.arch === 'x64' ? 'x86_64'
        : process.arch === 'arm64' ? 'aarch64' : process.arch;
    const executable = join(extensionPath, 'bin', `${process.platform}-${architecture}`,
        process.platform === 'win32' ? 'codex.exe' : 'codex');
    try {
        await access(executable, constants.X_OK);
        return executable;
    } catch {
        return undefined;
    }
}

/**
 * Ejecuta Codex para obtener la versión instalada.
 *
 * @param executable Ruta del ejecutable de Codex.
 * @returns Versión normalizada o `undefined` si el comando falla o no informa una versión.
 */
async function readCodexVersion(executable: string): Promise<string | undefined> {
    try {
        const { stdout } = await execFileAsync(executable, ['--version'], {
            timeout: 5_000,
            windowsHide: true
        });
        const version = stdout.trim().replace(/^codex-cli\s+/i, '');
        return version || undefined;
    } catch {
        return undefined;
    }
}

/**
 * Ejecuta un comando de Codex mientras VS Code muestra una notificación de progreso.
 *
 * @param executable Ruta del ejecutable de Codex.
 * @param args Argumentos que se pasan a la CLI.
 * @param title Texto visible en la notificación de progreso.
 * @param environment Entorno del proceso, incluidas las credenciales temporales de Git.
 * @returns Salidas estándar y de error producidas por el proceso.
 */
async function runCodexWithProgress(
    executable: string,
    args: string[],
    title: string,
    environment?: NodeJS.ProcessEnv
): Promise<{ stdout: string; stderr: string }> {
    return vscode.window.withProgress(
        { location: vscode.ProgressLocation.Notification, title },
        () => execFileAsync(executable, args, {
            env: environment,
            timeout: 120_000,
            windowsHide: true,
            maxBuffer: 10 * 1024 * 1024
        })
    );
}

/**
 * Convierte la respuesta JSON de Codex en las listas de plugins esperadas.
 *
 * @param output Texto JSON devuelto por la CLI.
 * @returns Plugins instalados y disponibles con sus campos validados.
 * @throws Si la raíz del JSON no es un objeto.
 */
function parsePluginList(output: string): CodexPluginList {
    const value: unknown = JSON.parse(output);
    if (!isRecord(value)) {
        throw new Error('Codex ha devuelto una respuesta JSON no válida.');
    }
    return {
        installed: parsePlugins(value.installed),
        available: parsePlugins(value.available)
    };
}

/**
 * Filtra una colección desconocida y conserva únicamente plugins válidos.
 *
 * @param value Valor que debería contener una lista de plugins.
 * @returns Lista normalizada; vacía cuando el valor no es una colección válida.
 */
function parsePlugins(value: unknown): CodexPlugin[] {
    if (!Array.isArray(value)) {
        return [];
    }
    return value.flatMap(item => {
        if (!isRecord(item) || typeof item.pluginId !== 'string' || typeof item.name !== 'string') {
            return [];
        }
        return [{
            pluginId: item.pluginId,
            name: item.name,
            version: typeof item.version === 'string' ? item.version : undefined,
            installed: typeof item.installed === 'boolean' ? item.installed : undefined
        }];
    });
}

/**
 * Determina si un valor es un objeto no nulo que puede inspeccionarse por claves.
 *
 * @param value Valor desconocido que se desea comprobar.
 * @returns `true` cuando el valor es un registro.
 */
function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

/**
 * Muestra un error de Codex combinando el contexto de la acción y el detalle del proceso.
 *
 * @param prefix Mensaje que identifica la operación fallida.
 * @param error Error desconocido generado por la ejecución.
 * @returns No devuelve ningún valor.
 */
function showCodexError(prefix: string, error: unknown): void {
    const detail = commandErrorMessage(error);
    void vscode.window.showErrorMessage(detail ? `${prefix}: ${detail}` : `${prefix}.`);
}

/**
 * Extrae el mensaje más útil de un error de proceso o de una excepción estándar.
 *
 * @param error Error desconocido que se desea describir.
 * @returns Última línea de `stderr`, mensaje de la excepción o `undefined`.
 */
function commandErrorMessage(error: unknown): string | undefined {
    if (isRecord(error)) {
        const stderr = typeof error.stderr === 'string' ? error.stderr.trim() : '';
        if (stderr) {
            return stderr.split(/\r?\n/).at(-1);
        }
    }
    return error instanceof Error ? error.message : undefined;
}
