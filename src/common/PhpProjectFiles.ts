import { stat } from 'node:fs/promises';
import { isAbsolute, relative } from 'node:path';
import * as vscode from 'vscode';
import { isExcludedPhpProjectPath, PHP_PROJECT_EXCLUDE_GLOB } from './PhpProjectExclusions';

/** Usa el fichero activo del proyecto o abre un selector con las exclusiones compartidas. */
export async function selectPhpProjectFile(
    root: vscode.Uri,
    tool: string,
    phpOnly = false
): Promise<vscode.Uri | undefined> {
    const activeDocument = vscode.window.activeTextEditor?.document;
    const activeFile = activeDocument?.uri;
    if (
        activeFile?.scheme === 'file'
        && (!phpOnly || activeDocument?.languageId === 'php')
        && isInside(activeFile, root)
        && await isExistingFile(activeFile.fsPath)
    ) {
        return activeFile;
    }

    const files = await vscode.workspace.findFiles(
        new vscode.RelativePattern(root, phpOnly ? '**/*.php' : '**/*'),
        PHP_PROJECT_EXCLUDE_GLOB
    );
    const items = files
        .filter(file => isSelectableFile(file, root) && (!phpOnly || file.fsPath.endsWith('.php')))
        .map(file => ({ label: relative(root.fsPath, file.fsPath), uri: file }))
        .sort((left, right) => left.label.localeCompare(right.label));
    if (items.length === 0) {
        void vscode.window.showWarningMessage(`No se han encontrado ficheros${phpOnly ? ' PHP' : ''} en el proyecto para seleccionar.`);
        return undefined;
    }
    const selection = await vscode.window.showQuickPick(items, {
        title: `${tool}: seleccionar fichero`,
        placeHolder: 'Selecciona un fichero del proyecto'
    });
    if (!selection) {
        return undefined;
    }
    if (!await isExistingFile(selection.uri.fsPath)) {
        void vscode.window.showWarningMessage(`El fichero ya no existe: ${selection.uri.fsPath}`);
        return undefined;
    }
    return selection.uri;
}

/** Distingue un fichero ausente de un error al consultar el sistema de ficheros. */
export async function isExistingFile(path: string): Promise<boolean> {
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

function isSelectableFile(file: vscode.Uri, root: vscode.Uri): boolean {
    if (file.scheme !== 'file' || !isInside(file, root)) {
        return false;
    }
    const directories = relative(root.fsPath, file.fsPath).split('/').slice(0, -1);
    return !directories.some(directory => directory.startsWith('.'))
        && !isExcludedPhpProjectPath(file.fsPath);
}
