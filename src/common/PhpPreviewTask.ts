import { relative } from 'node:path';
import * as vscode from 'vscode';

// Los textos, el ejecutable y sus argumentos se pasan por separado al script.
// printf usa un formato fijo y "$@" conserva las rutas sin interpretarlas como shell.
const PREVIEW_COMMAND = [
    'gvhidra_preview_header=$1',
    'gvhidra_preview_footer=$2',
    'shift 2',
    'printf \'%s\\n\\n\' "$gvhidra_preview_header"',
    'gvhidra_preview_status=0',
    '"$@" || gvhidra_preview_status=$?',
    'printf \'\\n%s\\n\' "$gvhidra_preview_footer"',
    'exit "$gvhidra_preview_status"'
].join('\n');

/** Añade el contexto al inicio y al final de una tarea de previsualización. */
export function configurePhpPreviewTask(
    task: vscode.Task,
    tool: string,
    root: vscode.Uri,
    file?: vscode.Uri
): void {
    const execution = task.execution;
    if (!(execution instanceof vscode.ProcessExecution)) {
        throw new Error('La previsualización requiere una tarea de proceso.');
    }

    const target = `${file ? 'Fichero' : 'Proyecto'}: ${file?.fsPath ?? root.fsPath}`;
    task.name = `${tool} — Previsualizar — ${file ? relative(root.fsPath, file.fsPath) : 'project'}`;
    task.execution = new vscode.ProcessExecution('/bin/bash', [
        '--noprofile', '--norc', '-c', PREVIEW_COMMAND, 'gvhidra-preview',
        `${tool} — Previsualización\n${target}`,
        `Fin de previsualización — ${tool}\n${target}`,
        execution.process, ...execution.args
    ], execution.options);
    task.presentationOptions = { ...task.presentationOptions, echo: false };
}
