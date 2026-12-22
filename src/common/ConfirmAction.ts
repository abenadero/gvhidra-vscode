import * as vscode from 'vscode';

/** Solo la aceptación explícita permite continuar con la acción. */
export async function confirmAction(message: string): Promise<boolean> {
    const choice = await vscode.window.showWarningMessage(
        message,
        { modal: true },
        { title: 'Aceptar' },
        { title: 'Cancelar', isCloseAffordance: true }
    );
    return choice?.title === 'Aceptar';
}
