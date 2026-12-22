import { confirmAction } from './ConfirmAction';

const CODE_MODIFICATION_MESSAGES = {
    'PHP CS Fixer': 'PHP CS Fixer modificará el código para adecuarlo al formato esperado por Sonar. '
        + 'El riesgo es bajo y se recomienda revisar los cambios tras la ejecución.',
    Rector: 'Rector modificará el código aplicando numerosas reglas de refactorización. '
        + 'El riesgo es elevado y se requiere revisar los cambios tras la ejecución.'
};

/** Solicita aceptación del riesgo antes de aplicar cambios de código con la herramienta. */
export function confirmCodeModification(tool: keyof typeof CODE_MODIFICATION_MESSAGES): Promise<boolean> {
    return confirmAction(`${CODE_MODIFICATION_MESSAGES[tool]} ¿Deseas continuar?`);
}
