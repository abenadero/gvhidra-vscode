import { constants } from 'node:fs';
import { access, stat, writeFile } from 'node:fs/promises';
import { homedir } from 'node:os';
import { delimiter, isAbsolute, join, relative, resolve } from 'node:path';
import * as vscode from 'vscode';
import { WorkingDirectoryControl } from '../../common/WorkingDirectoryControl';
import { WebviewControls } from '../../webview/components/WebviewControls';
import { sectionMarkup, WebviewSection } from '../WebviewSection';
import { RECTOR_CONFIGURATION, RECTOR_EXCLUDED_PATHS } from './RectorConfiguration';

const SELECTOR_EXCLUDE_GLOB = `{**/.*/**,${RECTOR_EXCLUDED_PATHS
    .map(pattern => pattern.replace(/^\*\//, '**/').replace(/\/\*$/, '/**'))
    .join(',')}}`;
const EXCLUDED_PATH_PATTERNS = RECTOR_EXCLUDED_PATHS.map(pattern => new RegExp(
    '^' + pattern.split('*').map(part => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.*') + '$'
));

/** Refactoriza el proyecto con Rector y su configuración explícita en la raíz. */
export class RectorSection extends WebviewSection {
    public readonly id = 'rector';

    /** @returns Panel con las acciones de refactorización y creación de rector.php. */
    public async render(): Promise<string> {
        const executable = await findExecutable(WorkingDirectoryControl.current());
        const extension = vscode.extensions.getExtension('vix.rector-vscode');
        return sectionMarkup('Rector', [
            !executable ? '<p class="repository-kind">No se encuentra Rector en el entorno local.</p>' : '',
            `<div class="button-row">${[
                WebviewControls.setButton(`${this.id}.previewProject`, 'Previsualizar (project)', {
                    icon: 'folder',
                    tooltip: 'Mostrar los cambios propuestos para el proyecto con --dry-run'
                }),
                WebviewControls.setButton(`${this.id}.refactorProject`, 'Refactorizar (project)', {
                    variant: 'primary',
                    icon: 'tools'
                })
            ].join('')}</div>`,
            `<div class="button-row">${[
                WebviewControls.setButton(`${this.id}.previewSelectedFile`, 'Previsualizar (selected file)', {
                    icon: 'file',
                    tooltip: 'Mostrar los cambios propuestos para el fichero activo o seleccionado con --dry-run'
                }),
                WebviewControls.setButton(`${this.id}.refactorSelectedFile`, 'Refactorizar (selected file)', {
                    variant: 'primary',
                    icon: 'tools'
                })
            ].join('')}</div>`,
            WebviewControls.setButton(`${this.id}.createConfiguration`, 'Crear fichero configuración', {
                icon: 'file'
            })
        ].join(''), {
            icon: 'tools',
            statuses: [
                {
                    label: executable ? 'Ready' : 'No disponible',
                    tone: executable ? 'success' : 'warning',
                    tooltip: executable ? `Ejecutable de Rector: ${executable}` : 'No se encuentra el ejecutable de Rector'
                },
                {
                    label: extension ? 'Ext. instalada' : 'Sin extensión',
                    tone: extension ? 'success' : 'neutral',
                    tooltip: extension
                        ? `Extensión vix.rector-vscode instalada (${extension.packageJSON.version})`
                        : 'La extensión vix.rector-vscode es opcional; Rector se ejecuta directamente'
                }
            ]
        });
    }

    /**
     * Atiende únicamente las acciones publicadas por la sección.
     *
     * @param action Nombre local de la acción recibida.
     * @returns `true` para acciones conocidas; en caso contrario, `false`.
     */
    public async handleAction(action: string): Promise<boolean> {
        switch (action) {
            case 'refactorProject':
                await this.runRector('project', false);
                return true;
            case 'previewProject':
                await this.runRector('project', true);
                return true;
            case 'refactorSelectedFile':
                await this.runRector('selectedFile', false);
                return true;
            case 'previewSelectedFile':
                await this.runRector('selectedFile', true);
                return true;
            case 'createConfiguration':
                await this.createConfiguration();
                return true;
            default:
                return false;
        }
    }

    /** Crea rector.php de forma exclusiva para conservar cualquier fichero existente. */
    private async createConfiguration(): Promise<void> {
        const root = WorkingDirectoryControl.current();
        if (!root) {
            void vscode.window.showWarningMessage('Abre una carpeta de proyecto antes de crear la configuración de Rector.');
            return;
        }

        const configuration = vscode.Uri.joinPath(root, 'rector.php');
        try {
            await writeFile(configuration.fsPath, RECTOR_CONFIGURATION, { encoding: 'utf8', flag: 'wx' });
            void vscode.window.showInformationMessage(`Configuración de Rector creada en ${configuration.fsPath}.`);
        } catch (error) {
            if ((error as NodeJS.ErrnoException).code === 'EEXIST') {
                void vscode.window.showWarningMessage(`El fichero ya existe: ${configuration.fsPath}`);
                return;
            }
            void vscode.window.showErrorMessage(`No se pudo crear ${configuration.fsPath}: ${errorMessage(error)}`);
        }
    }

    /** Ejecuta una corrección o un dry run con la configuración explícita del proyecto. */
    private async runRector(scope: 'project' | 'selectedFile', dryRun: boolean): Promise<void> {
        const root = WorkingDirectoryControl.current();
        if (!root) {
            void vscode.window.showWarningMessage('Abre una carpeta de proyecto antes de refactorizar con Rector.');
            return;
        }

        try {
            const configuration = vscode.Uri.joinPath(root, 'rector.php');
            if (!await isFile(configuration.fsPath)) {
                void vscode.window.showWarningMessage(
                    `No existe el fichero ${configuration.fsPath}. `
                    + 'Puedes crearlo con el botón "Crear fichero configuración" de la sección Rector.'
                );
                return;
            }

            // Se vuelve a buscar al pulsar el botón por si ha cambiado el proyecto o la instalación.
            const executable = await findExecutable(root);
            if (!executable) {
                void vscode.window.showErrorMessage(
                    'No se encuentra Rector. Instálalo en el proyecto, en Composer global o en PATH.'
                );
                return;
            }
            let file: vscode.Uri | undefined;
            if (scope === 'selectedFile') {
                file = await this.selectFile(root);
                if (!file) {
                    return;
                }
                const filePath = file.fsPath;
                const document = vscode.workspace.textDocuments.find(candidate =>
                    candidate.uri.scheme === 'file' && candidate.uri.fsPath === filePath);
                if (document?.isDirty && !await document.save()) {
                    return;
                }
            } else if (!await vscode.workspace.saveAll(false)) {
                return;
            }

            const args = ['process', '--config', configuration.fsPath];
            if (dryRun) {
                args.push('--dry-run');
            }
            if (file) {
                args.push('--', file.fsPath);
            }
            const operation = dryRun ? 'Previsualizar' : 'Refactorizar';
            const task = new vscode.Task(
                { type: 'gvhidra-rector' },
                vscode.workspace.getWorkspaceFolder(root) ?? vscode.TaskScope.Workspace,
                `${operation} (${file ? 'selected file' : 'project'})`,
                'GVHidra',
                new vscode.ProcessExecution(executable, args, {
                    cwd: root.fsPath
                })
            );
            task.presentationOptions = {
                reveal: vscode.TaskRevealKind.Always,
                panel: vscode.TaskPanelKind.Dedicated,
                clear: true
            };
            await vscode.tasks.executeTask(task);
        } catch (error) {
            void vscode.window.showErrorMessage(`No se pudo ejecutar Rector en ${root.fsPath}: ${errorMessage(error)}`);
        }
    }

    /** Usa el fichero activo o permite elegir omitiendo carpetas ocultas y rutas excluidas. */
    private async selectFile(root: vscode.Uri): Promise<vscode.Uri | undefined> {
        const activeFile = vscode.window.activeTextEditor?.document.uri;
        if (activeFile?.scheme === 'file' && isInside(activeFile, root) && await isFile(activeFile.fsPath)) {
            return activeFile;
        }

        const files = await vscode.workspace.findFiles(new vscode.RelativePattern(root, '**/*'), SELECTOR_EXCLUDE_GLOB);
        const items = files
            .filter(file => isSelectableFile(file, root))
            .map(file => ({ label: relative(root.fsPath, file.fsPath), uri: file }))
            .sort((left, right) => left.label.localeCompare(right.label));
        if (items.length === 0) {
            void vscode.window.showWarningMessage('No se han encontrado ficheros en el proyecto para seleccionar.');
            return undefined;
        }
        const selection = await vscode.window.showQuickPick(items, {
            title: 'Rector: seleccionar fichero',
            placeHolder: 'Selecciona un fichero del proyecto'
        });
        if (!selection) {
            return undefined;
        }
        if (!await isFile(selection.uri.fsPath)) {
            void vscode.window.showWarningMessage(`El fichero ya no existe: ${selection.uri.fsPath}`);
            return undefined;
        }
        return selection.uri;
    }
}

/** Busca Rector en el proyecto, Composer global y PATH, por ese orden. */
async function findExecutable(root?: vscode.Uri): Promise<string | undefined> {
    if (!root) {
        return undefined;
    }

    const composerHomes = [
        process.env.COMPOSER_HOME,
        process.env.XDG_CONFIG_HOME ? join(process.env.XDG_CONFIG_HOME, 'composer') : undefined,
        join(homedir(), '.config', 'composer'),
        join(homedir(), '.composer')
    ].filter((home): home is string => Boolean(home));
    const candidates = [
        join(root.fsPath, 'vendor', 'bin', 'rector'),
        ...composerHomes.map(home => resolve(root.fsPath, home, 'vendor', 'bin', 'rector')),
        ...(process.env.PATH ?? '').split(delimiter).map(directory => resolve(root.fsPath, directory, 'rector'))
    ];

    for (const candidate of new Set(candidates)) {
        try {
            if ((await stat(candidate)).isFile()) {
                await access(candidate, constants.X_OK);
                return candidate;
            }
        } catch {
            // Una ubicación ausente o sin permiso de ejecución no impide comprobar las siguientes.
        }
    }
    return undefined;
}

/** Distingue un fichero ausente de un error al consultar el sistema de ficheros. */
async function isFile(path: string): Promise<boolean> {
    try {
        return (await stat(path)).isFile();
    } catch (error) {
        if ((error as NodeJS.ErrnoException).code === 'ENOENT') {
            return false;
        }
        throw error;
    }
}

function isInside(file: vscode.Uri, root: vscode.Uri): boolean {
    const path = relative(root.fsPath, file.fsPath);
    return path !== '' && path !== '..' && !path.startsWith('../') && !isAbsolute(path);
}

/** Filtra también los resultados para conservar las exclusiones con cualquier proveedor de búsqueda. */
function isSelectableFile(file: vscode.Uri, root: vscode.Uri): boolean {
    if (file.scheme !== 'file' || !isInside(file, root)) {
        return false;
    }
    const directories = relative(root.fsPath, file.fsPath).split('/').slice(0, -1);
    return !directories.some(directory => directory.startsWith('.'))
        && !EXCLUDED_PATH_PATTERNS.some(pattern => pattern.test(file.fsPath));
}

function errorMessage(error: unknown): string {
    return error instanceof Error ? error.message : String(error);
}
