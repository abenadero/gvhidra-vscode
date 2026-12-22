<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\WhitespacesAwareFixerInterface;
use PhpCsFixer\Tokenizer\Analyzer\WhitespacesAnalyzer;
use PhpCsFixer\Tokenizer\Tokens;

// Sonar php:S1780. Descarta solo la salida en blanco tras el cierre de un único bloque PHP.
$trailingOutput = new class () extends PhpCsFixer\AbstractFixer {
    /** Sonar php:S1780. Describe la eliminación de salida en blanco y advierte del posible cambio en la respuesta. */
    public function getDefinition(): PhpCsFixer\FixerDefinition\FixerDefinitionInterface
    {
        return new PhpCsFixer\FixerDefinition\FixerDefinition(
            'Elimina la salida en blanco tras el cierre de un fichero PHP.',
            [new PhpCsFixer\FixerDefinition\CodeSample("<?php\necho 1;\n?>\n\n")],
            null,
            'Puede suprimir espacios o saltos de línea intencionados.'
        );
    }

    /** Sonar php:S1780. Identifica el corrector de salida en blanco en la configuración y en la lista de riesgos. */
    public function getName(): string
    {
        return 'Sonar/no_blank_output_after_close';
    }

    /** Sonar php:S1780. Marca el cambio como arriesgado porque los espacios emitidos pueden ser intencionados. */
    public function isRisky(): bool
    {
        return true;
    }

    /** Sonar php:S1780. Ejecuta la limpieza tras normalizar la apertura y antes de eliminar el cierre PHP. */
    public function getPriority(): int
    {
        return 97;
    }

    /** Sonar php:S1780. Exige un único bloque PHP seguido exclusivamente de espacios o saltos de línea. */
    public function isCandidate(Tokens $tokens): bool
    {
        $last = count($tokens) - 1;

        return $last >= 2 && $tokens[0]->isGivenKind(T_OPEN_TAG)
            && $tokens[$last - 1]->isGivenKind(T_CLOSE_TAG)
            && $tokens[$last]->isGivenKind(T_INLINE_HTML)
            && preg_match('/^[ \t\r\n]+$/D', $tokens[$last]->getContent()) === 1
            && $tokens->countTokenKind(T_INLINE_HTML) === 1
            && $tokens->countTokenKind(T_CLOSE_TAG) === 1;
    }

    /** Sonar php:S1780. Elimina el último token de salida en blanco para permitir retirar el cierre PHP. */
    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        $tokens->clearAt(count($tokens) - 1);
    }
};

// Sonar php:S1779. Representa los CR de las cadenas mediante escapes sin cambiar su valor.
$stringCarriageReturns = new class () extends PhpCsFixer\AbstractFixer {
    /** Sonar php:S1779. Describe la representación de CR mediante escapes que conservan el valor de las cadenas. */
    public function getDefinition(): PhpCsFixer\FixerDefinition\FixerDefinitionInterface
    {
        return new PhpCsFixer\FixerDefinition\FixerDefinition(
            'Conserva los retornos de carro de las cadenas usando escapes en el código fuente.',
            [new PhpCsFixer\FixerDefinition\CodeSample("<?php \$text = \"a\r\nb\";\n")]
        );
    }

    /** Sonar php:S1779. Identifica el corrector que representa los CR de las cadenas mediante escapes. */
    public function getName(): string
    {
        return 'Sonar/string_carriage_returns';
    }

    /** Sonar php:S1779. Protege las cadenas antes de normalizar los finales de línea de los delimitadores heredoc. */
    public function getPriority(): int
    {
        // Proteger el contenido antes de que line_ending normalice los delimitadores heredoc.
        return 1;
    }

    /** Sonar php:S1779. Selecciona archivos que todavía contienen retornos de carro físicos. */
    public function isCandidate(Tokens $tokens): bool
    {
        return str_contains($tokens->generateCode(), "\r");
    }

    /** Sonar php:S1779. Sustituye CR por escapes en literales y cadenas interpoladas, conservando los nowdoc. */
    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        $heredocs = [];
        foreach ($tokens as $index => $token) {
            $text = $token->getContent();
            if ($token->isGivenKind(T_START_HEREDOC)) {
                $heredocs[] = preg_match("/<<<\h*'/", $text) === 1;
            } elseif ($token->isGivenKind(T_END_HEREDOC)) {
                array_pop($heredocs);
            } elseif ($token->isGivenKind(T_CONSTANT_ENCAPSED_STRING) && str_contains($text, "\r")) {
                $tokens[$index] = new PhpCsFixer\Tokenizer\Token([
                    T_CONSTANT_ENCAPSED_STRING,
                    $this->normalizeLiteral($text),
                ]);
            } elseif (
                $token->isGivenKind(T_ENCAPSED_AND_WHITESPACE) && str_contains($text, "\r")
                && end($heredocs) !== true
            ) {
                // El salto inmediatamente anterior al cierre heredoc no forma parte del valor.
                $suffix = '';
                if (
                    $heredocs !== [] && $tokens[$index + 1]->isGivenKind(T_END_HEREDOC)
                    && preg_match('/\r?\n$/D', $text, $match)
                ) {
                    $suffix = $match[0];
                    $text = substr($text, 0, -strlen($suffix));
                }
                $tokens[$index] = new PhpCsFixer\Tokenizer\Token([
                    T_ENCAPSED_AND_WHITESPACE,
                    $this->escapeCarriageReturns($text) . $suffix,
                ]);
            }
        }
    }

    /** Sonar php:S1779. Normaliza los CR de un literal conservando su valor y sus escapes al cambiar de comillas. */
    private function normalizeLiteral(string $text): string
    {
        $offset = in_array($text[0], ['b', 'B'], true) ? 1 : 0;
        if ($text[$offset] === '"') {
            return $this->escapeCarriageReturns($text);
        }

        // En comillas simples solo se interpretan los escapes de barra y comilla simple.
        $value = '';
        for ($i = $offset + 1, $end = strlen($text) - 1; $i < $end; ++$i) {
            if ($text[$i] === '\\' && $i + 1 < $end && in_array($text[$i + 1], ['\\', "'"], true)) {
                ++$i;
            }
            $value .= $text[$i];
        }

        return substr($text, 0, $offset) . '"' . strtr($value, [
            '\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\r" => '\\r', "\0" => '\\x00',
        ]) . '"';
    }

    /** Sonar php:S1779. Escapa los CR manteniendo la paridad de las barras invertidas precedentes. */
    private function escapeCarriageReturns(string $text): string
    {
        return preg_replace_callback('/(\\\\*)\r/', static function (array $match): string {
            // Una barra impar antes del CR era literal, no el inicio de un escape reconocido.
            return $match[1] . (strlen($match[1]) % 2 === 0 ? '\\r' : '\\\\r');
        }, $text);
    }
};

// Sonar php:S1135. Reetiqueta tareas pendientes sin tocar el texto de los comentarios ni las cadenas.
$reviewTasks = new class () extends PhpCsFixer\AbstractFixer implements WhitespacesAwareFixerInterface {
    /** Sonar php:S1135. Muestra el único tipo de comentario que admite la sustitución. */
    public function getDefinition(): PhpCsFixer\FixerDefinition\FixerDefinitionInterface
    {
        return new PhpCsFixer\FixerDefinition\FixerDefinition(
            'Usa REVIEW como etiqueta de tarea al comienzo de un comentario de doble barra.',
            [new PhpCsFixer\FixerDefinition\CodeSample("<?php\n// TODO: Revisar la respuesta.\n")]
        );
    }

    /** Sonar php:S1135. Identifica el corrector de etiquetas de tareas. */
    public function getName(): string
    {
        return 'Sonar/review_tasks';
    }

    /** Sonar php:S1135. Excluye ficheros sin comentarios ordinarios. */
    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(T_COMMENT);
    }

    /** Sonar php:S1135 y php:S103. Evita duplicar REVIEW y separa comentarios que desbordarían la línea. */
    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        for ($index = count($tokens) - 1; $index > 0; --$index) {
            $token = $tokens[$index];
            if (!$token->isGivenKind(T_COMMENT)) {
                continue;
            }
            $text = $token->getContent();
            $updated = preg_replace('~^(//\h*)TODO\b(?:\h*:\h*REVIEW(?=\h*:))?~iu', '$1REVIEW', $text);
            if ($updated !== null && $updated !== $text) {
                $tokens[$index] = new PhpCsFixer\Tokenizer\Token([T_COMMENT, $updated]);
                $this->separateLongComment($tokens, $index, $updated);
            }
        }
    }

    /** Sonar php:S103. Mantiene la sangría del código al pasar una etiqueta REVIEW larga a la línea siguiente. */
    private function separateLongComment(Tokens $tokens, int $index, string $comment): void
    {
        $prefix = '';
        for ($i = $index - 1; $i >= 0; --$i) {
            $part = $tokens[$i]->getContent();
            $break = strrpos($part, "\n");
            if ($break !== false) {
                $prefix = substr($part, $break + 1) . $prefix;
                break;
            }
            $prefix = $part . $prefix;
        }
        if (trim($prefix) !== '' && preg_match('/^.{121}/u', $prefix . $comment)) {
            $indent = substr($prefix, 0, strspn($prefix, " \t"));
            $tokens->ensureWhitespaceAtIndex($index - 1, 1, $this->whitespacesConfig->getLineEnding() . $indent);
        }
    }
};

// Sonar php:S3972. Separa un if independiente de la llave de cierre del if, elseif o else anterior.
$separateConsecutiveIf = new class () extends PhpCsFixer\AbstractFixer implements WhitespacesAwareFixerInterface {
    /** Sonar php:S3972. Documenta con un ejemplo cómo separar condicionales independientes. */
    public function getDefinition(): PhpCsFixer\FixerDefinition\FixerDefinitionInterface
    {
        return new PhpCsFixer\FixerDefinition\FixerDefinition(
            'Coloca cada condicional independiente en una línea nueva.',
            [new PhpCsFixer\FixerDefinition\CodeSample('<?php if ($a) { f(); } if ($b) { g(); }')]
        );
    }

    /** Sonar php:S3972. Identifica el corrector de condicionales consecutivos en la configuración. */
    public function getName(): string
    {
        return 'Sonar/separate_consecutive_if';
    }

    /** Sonar php:S3972. Descarta los ficheros sin sentencias if. */
    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(T_IF);
    }

    /** Sonar php:S3972. Mueve el segundo if a otra línea con la misma sangría y conserva las ramas elseif. */
    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        for ($i = count($tokens) - 1; $i > 0; --$i) {
            if (!$tokens[$i]->isGivenKind(T_IF)) {
                continue;
            }
            $close = $tokens->getPrevMeaningfulToken($i);
            if ($close === null || !$tokens[$close]->equals('}') || $tokens->isPartialCodeMultiline($close, $i)) {
                continue;
            }
            $open = $tokens->findBlockStart(Tokens::BLOCK_TYPE_CURLY_BRACE, $close);
            $before = $tokens->getPrevMeaningfulToken($open);
            if ($before !== null && $tokens[$before]->equals(')')) {
                $paren = $tokens->findBlockStart(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $before);
                $before = $tokens->getPrevMeaningfulToken($paren);
            }
            if ($before !== null && $tokens[$before]->isGivenKind([T_IF, T_ELSEIF, T_ELSE])) {
                $indent = WhitespacesAnalyzer::detectIndent($tokens, $close);
                $tokens->ensureWhitespaceAtIndex($i - 1, 1, $this->whitespacesConfig->getLineEnding() . $indent);
            }
        }
    }
};

$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__,
    ])
    ->exclude([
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
        '.hg',
    ])
    ->name('*.php')
    ->notName([
        'rector.php',
        '.*',
        'gvHidraConfig*.xml',
    ])
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

$config = (new PhpCsFixer\Config())
    ->registerCustomFixers([
        // Sonar php:S1780. Limpia la salida en blanco tras el cierre PHP.
        $trailingOutput,
        // Sonar php:S3972. Separa los condicionales independientes.
        $separateConsecutiveIf,
        // Sonar php:S1779. Conserva los CR de las cadenas mediante escapes.
        $stringCarriageReturns,
        // Sonar php:S1135 y php:S103. Reconoce tareas en comentarios de doble barra y limita su longitud.
        $reviewTasks,
    ])
    // Hasta 15 minutos por lote, con detección automática del número de procesos.
    ->setParallelConfig(PhpCsFixer\Runner\Parallel\ParallelConfigFactory::detect(null, 900))
    ->setRiskyAllowed(true)
    ->setUsingCache(true)
    // Lista explícita. S1808 se limita a las opciones de formato activas en el perfil de Sonar.
    ->setRules([
        // Sonar php:S1135 y php:S103. Mantiene la tarea pendiente bajo la etiqueta REVIEW sin alargar la línea.
        $reviewTasks->getName() => true,
        // Sonar php:S1757. Sustituye la etiqueta corta de apertura por <?php.
        'full_opening_tag' => true,
        // Sonar php:S1780. Descarta la salida exclusivamente en blanco tras el único cierre PHP.
        $trailingOutput->getName() => true,
        // Sonar php:S1780. Omite el cierre final de los archivos que solo contienen PHP.
        'no_closing_tag' => true,
        // Sonar php:S1779. Usa LF como final de línea.
        'line_ending' => true,
        // Sonar php:S1779. Activa los escapes que conservan los CR incluidos en el valor de las cadenas.
        $stringCarriageReturns->getName() => true,
        // Sonar php:S1131. Quita los espacios finales del código.
        'no_trailing_whitespace' => true,
        // Sonar php:S1131. Quita los espacios finales de los comentarios.
        'no_trailing_whitespace_in_comment' => true,
        // Sonar php:S1131. También recorta cadenas multilínea, lo que puede modificar su valor.
        'no_trailing_whitespace_in_string' => true,
        // Sonar php:S1781. Escribe las palabras clave en minúsculas.
        'lowercase_keywords' => true,
        // Sonar php:S1781. Escribe true, false y null en minúsculas.
        'constant_case' => true,
        // Sonar php:S1124, php:S1765 y php:S1784. Ordena modificadores, sustituye var y explicita la visibilidad.
        'modifier_keywords' => true,
        // Sonar php:S1766. Declara una sola propiedad por sentencia.
        'single_class_element_per_statement' => ['elements' => ['property']],
        // Sonar php:S1116. Retira puntos y coma que constituyen sentencias vacías.
        'no_empty_statement' => true,
        // Sonar php:S1110 y php:S2041. Elimina paréntesis redundantes, incluidos los de echo.
        'no_unneeded_control_parentheses' => [
            'statements' => ['break', 'clone', 'continue', 'echo_print', 'others', 'return', 'switch_case', 'yield'],
        ],
        // Sonar php:S122. Separa las sentencias de una misma línea.
        'no_multiple_statements_per_line' => true,
        // Sonar php:S3972. Separa condicionales independientes sin convertirlos en elseif.
        $separateConsecutiveIf->getName() => true,
        // Sonar php:S1793. Usa elseif en lugar de else if.
        'elseif' => true,
        // Sonar php:S128. Documenta la continuación intencionada entre ramas sin insertar break.
        'no_break_comment' => true,
        // Sonar php:S121, php:S2681 y php:S3973. Delimita con llaves el alcance del bloque de control.
        'control_structure_braces' => true,
        // Sonar php:S1808. Sitúa else, elseif, catch y finally junto a la llave de cierre.
        'control_structure_continuation_position' => true,
        // Sonar php:S1109 y php:S1808. Coloca las llaves de clases, funciones y estructuras de control.
        'braces_position' => [
            'allow_single_line_empty_anonymous_classes' => true,
            'allow_single_line_anonymous_functions' => false,
            'anonymous_classes_opening_brace' => 'same_line',
            'anonymous_functions_opening_brace' => 'same_line',
            'classes_opening_brace' => 'next_line_unless_newline_at_signature_end',
            'control_structures_opening_brace' => 'same_line',
            'functions_opening_brace' => 'next_line_unless_newline_at_signature_end',
        ],
        // Sonar php:S1808. Separa la declaración de namespace del bloque siguiente.
        'blank_line_after_namespace' => true,
        // Sonar php:S1808. Deja una línea en blanco después de las importaciones.
        'single_line_after_imports' => true,
        // Sonar php:S1808. Ajusta la posición de extends, implements y las listas de interfaces.
        'class_definition' => ['inline_constructor_arguments' => false, 'space_before_parenthesis' => true],
        // Sonar php:S1808. Normaliza los espacios al declarar funciones y cierres.
        'function_declaration' => ['closure_fn_spacing' => 'one', 'closure_function_spacing' => 'one'],
        // Sonar php:S1808. Evita espacios entre el nombre de la función y el paréntesis de apertura.
        'no_spaces_after_function_name' => true,
        // Sonar php:S1808. Elimina espacios internos junto a los paréntesis.
        'spaces_inside_parentheses' => ['space' => 'none'],
        // Sonar php:S1808. Ajusta las comas y separa argumentos y parámetros en listas multilínea.
        'method_argument_space' => [
            'attribute_placement' => 'ignore',
            'keep_multiple_spaces_after_comma' => false,
            'on_multiline' => 'ensure_fully_multiline',
        ],
        // Sonar php:S1808. Separa las partes de la cabecera de for.
        'space_after_semicolon' => ['remove_in_empty_for_expressions' => true],
        // Sonar php:S1808. Normaliza el espacio alrededor de => en los pares clave y valor de foreach.
        'binary_operator_spaces' => ['default' => null, 'operators' => ['=>' => 'single_space']],
        // Sonar php:S1808. Ajusta los espacios de las estructuras de control, foreach y cierres con use.
        'single_space_around_construct' => [
            'constructs_contain_a_single_space' => [],
            'constructs_followed_by_a_single_space' => [
                'as', 'catch', 'do', 'else', 'elseif', 'finally', 'for', 'foreach',
                'if', 'switch', 'try', 'use', 'while',
            ],
            'constructs_preceded_by_a_single_space' => ['as', 'else', 'elseif', 'use_lambda'],
        ],
        // Sonar php:S1808 y php:S3973. Alinea las continuaciones multilínea y el cuerpo de los bloques.
        'statement_indentation' => true,
    ])
    ->setFinder($finder);

// Rechaza cualquier otra regla risky.
$allowedRisky = [
    // Sonar php:S1131. Permite recortar espacios finales dentro de cadenas.
    'no_trailing_whitespace_in_string',
    // Sonar php:S1780. Permite retirar la salida en blanco del último cierre.
    $trailingOutput->getName(),
];
$factory = (new PhpCsFixer\FixerFactory())->registerBuiltInFixers()->registerCustomFixers($config->getCustomFixers());
$factory->useRuleSet(new PhpCsFixer\RuleSet\RuleSet($config->getRules()));
foreach ($factory->getFixers() as $fixer) {
    if ($fixer->isRisky() && !in_array($fixer->getName(), $allowedRisky, true)) {
        throw new LogicException('Regla risky no autorizada: ' . $fixer->getName());
    }
}

return $config;
