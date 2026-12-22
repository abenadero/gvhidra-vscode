/** Exclusiones comunes de los selectores de ficheros para las herramientas PHP. */
export const PHP_PROJECT_EXCLUDED_DIRECTORIES = [
    'igep',
    'templates_c',
    'wscomun',
    'jasper',
    'custom',
    'doc',
    'bbdd',
    'vendor',
    'node_modules',
    '.git',
    '.svn',
    '.hg'
] as const;

export const PHP_PROJECT_EXCLUDED_FILE_PATTERNS = ['.*', 'gvHidraConfig*.xml', 'rector.php'] as const;

export const PHP_PROJECT_EXCLUDED_PATHS = [
    ...PHP_PROJECT_EXCLUDED_DIRECTORIES.map(directory => `*/${directory}/*`),
    ...PHP_PROJECT_EXCLUDED_FILE_PATTERNS.map(pattern => `*/${pattern}`)
];

export const PHP_PROJECT_EXCLUDE_GLOB = `{**/.*/**,${PHP_PROJECT_EXCLUDED_PATHS
    .map(pattern => pattern.replace(/^\*\//, '**/').replace(/\/\*$/, '/**'))
    .join(',')}}`;

const excludedPathPatterns = PHP_PROJECT_EXCLUDED_PATHS.map(pattern => new RegExp(
    '^' + pattern.split('*').map(part => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.*') + '$'
));

/** Aplica las exclusiones también a los resultados devueltos por el proveedor de búsqueda. */
export function isExcludedPhpProjectPath(path: string): boolean {
    return excludedPathPatterns.some(pattern => pattern.test(path));
}
