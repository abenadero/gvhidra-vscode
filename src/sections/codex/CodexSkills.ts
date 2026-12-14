import { execFile } from 'node:child_process';
import { createInterface } from 'node:readline';

interface CodexSkill {
    name: string;
    description: string;
    path: string;
    scope: string;
    enabled: boolean;
}

interface CodexSkills {
    skills: CodexSkill[];
    errors: string[];
}

/** Consulta las skills mediante el protocolo local del ejecutable indicado, sin iniciar un turno. */
export function readInstalledSkills(executable: string, cwd: string): Promise<CodexSkills> {
    return new Promise((resolve, reject) => {
        let settled = false;
        const child = execFile(executable, ['app-server'], {
            cwd,
            timeout: 30_000,
            maxBuffer: 10 * 1024 * 1024,
            windowsHide: true
        }, error => {
            finish(error ?? new Error('Codex finalizó sin devolver la lista de skills.'));
        });
        const lines = createInterface({ input: child.stdout! });

        function finish(error?: Error, result?: CodexSkills): void {
            if (settled) {
                return;
            }
            settled = true;
            lines.close();
            child.stdin?.end();
            child.kill();
            if (error) {
                reject(error);
            } else {
                resolve(result!);
            }
        }

        function send(message: unknown): void {
            child.stdin?.write(`${JSON.stringify(message)}\n`);
        }

        child.stdin?.on('error', error => finish(error));
        let initialized = false;
        lines.on('line', line => {
            if (settled) {
                return;
            }
            try {
                const message: unknown = JSON.parse(line);
                if (!isRecord(message) || (message.id !== 1 && message.id !== 2)) {
                    return;
                }
                if (message.error !== undefined) {
                    throw new Error(isRecord(message.error) && typeof message.error.message === 'string'
                        ? message.error.message : 'Codex rechazó la consulta de skills.');
                }
                if (message.id === 1 && !initialized) {
                    initialized = true;
                    send({ method: 'initialized', params: {} });
                    send({ id: 2, method: 'skills/list', params: { cwds: [cwd], forceReload: true } });
                } else if (message.id === 2 && initialized) {
                    finish(undefined, parseSkills(message.result));
                }
            } catch (error) {
                finish(error instanceof Error ? error : new Error(String(error)));
            }
        });
        send({
            id: 1,
            method: 'initialize',
            params: { clientInfo: { name: 'gvhidra_vscode', version: '0.0.3' }, capabilities: null }
        });
    });
}

/** Valida la respuesta para que un formato desconocido no parezca una lista vacía. */
function parseSkills(value: unknown): CodexSkills {
    const invalidResponse = () => new Error('Codex ha devuelto una lista de skills no válida.');
    if (!isRecord(value) || !Array.isArray(value.data)) {
        throw invalidResponse();
    }
    const result: CodexSkills = { skills: [], errors: [] };
    for (const entry of value.data) {
        if (!isRecord(entry) || !Array.isArray(entry.skills) || !Array.isArray(entry.errors)) {
            throw invalidResponse();
        }
        for (const skill of entry.skills) {
            if (!isRecord(skill) || typeof skill.name !== 'string' || typeof skill.description !== 'string'
                || typeof skill.path !== 'string' || typeof skill.scope !== 'string'
                || typeof skill.enabled !== 'boolean') {
                throw invalidResponse();
            }
            result.skills.push({
                name: skill.name, description: skill.description, path: skill.path,
                scope: skill.scope, enabled: skill.enabled
            });
        }
        for (const error of entry.errors) {
            if (!isRecord(error) || typeof error.path !== 'string' || typeof error.message !== 'string') {
                throw invalidResponse();
            }
            result.errors.push(`${error.path}: ${error.message}`);
        }
    }
    result.skills.sort((left, right) => left.name.localeCompare(right.name));
    return result;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}
