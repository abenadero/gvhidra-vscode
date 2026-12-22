import { constants } from 'node:fs';
import { copyFile } from 'node:fs/promises';
import { join } from 'node:path';
import { confirmAction } from './ConfirmAction';

/**
 * Copia la plantilla PHP distribuida con la extensión y confirma la sobrescritura.
 *
 * @param filePath Ruta absoluta del fichero de configuración del proyecto.
 * @param template Nombre de la plantilla en assets/templates.
 * @returns `true` si se escribe el fichero o `false` si se cancela la operación.
 */
export async function writeProjectConfiguration(
    filePath: string,
    template: 'rector.php' | 'php-cs-fixer.php'
): Promise<boolean> {
    const templatePath = join(__dirname, '..', '..', 'assets', 'templates', template);
    try {
        await copyFile(templatePath, filePath, constants.COPYFILE_EXCL);
    } catch (error) {
        if ((error as NodeJS.ErrnoException).code !== 'EEXIST') {
            throw error;
        }

        if (!await confirmAction(`El fichero ya existe: ${filePath}. ¿Deseas sobrescribirlo?`)) {
            return false;
        }
        await copyFile(templatePath, filePath);
    }
    return true;
}
