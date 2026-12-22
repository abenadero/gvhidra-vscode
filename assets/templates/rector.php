<?php

declare(strict_types=1);

use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Label;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\NodeVisitor;
use Rector\CodeQuality\Rector\If_\CombineIfRector;
use Rector\CodeQuality\Rector\LogicalAnd\LogicalToBooleanRector;
use Rector\Config\RectorConfig;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\PhpParser\Enum\NodeGroup;
use Rector\PhpParser\Node\FileNode;
use Rector\PHPStan\ScopeFetcher;
use Rector\Rector\AbstractRector;
use Rector\ValueObject\PhpVersion;

// Sonar php:S117, php:S1172, php:S1481, php:S1488, php:S1656 y php:S1854. Protege variables con usos indirectos.
trait LocalVariableSafety
{
    private const RESERVED = [
        'this',
        'GLOBALS',
        'http_response_header',
        'php_errormsg',
        '_SERVER',
        '_GET',
        '_POST',
        '_FILES',
        '_COOKIE',
        '_SESSION',
        '_REQUEST',
        '_ENV',
    ];

    /**
     * Sonar php:S117, php:S1172, php:S1481, php:S1488, php:S1854. Detecta usos indirectos que impiden
     * renombrar o eliminar variables con seguridad.
     */
    private function usesDynamicVariables(Node $node): bool
    {
        return $node instanceof Eval_
            || $node instanceof Include_
            || ($node instanceof Variable && !is_string($node->name))
            || ($node instanceof FuncCall && $this->isNames($node, [
                'compact', 'extract', 'get_defined_vars', 'parse_str', 'mb_parse_str',
            ]));
    }
}

// Sonar php:S100, php:S116 y php:S117. Comparte la nomenclatura de métodos, propiedades y variables.
trait CamelCaseName
{
    // Sonar php:S100, php:S116 y php:S117. Patrón de nombres para métodos, propiedades, variables y parámetros.
    private const VALID_NAME = '/^[a-z][a-zA-Z0-9]*$/D';

    /** Sonar php:S100, php:S116 y php:S117. Separa palabras y siglas para proponer un nombre en camelCase. */
    private function toCamelCase(string $name): string
    {
        // Separar también las siglas iniciales (HTTPClient) y conservar las mayúsculas internas (userName).
        $parts = preg_split('/_+|(?<=[A-Z])(?=[A-Z][a-z])/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $result = '';
        foreach ($parts as $part) {
            $result .= ucfirst(strtoupper($part) === $part ? strtolower($part) : $part);
        }

        return lcfirst($result);
    }
}

// Sonar php:S117. Pasa variables locales y parámetros a camelCase sin colisiones y actualiza el PHPDoc.
final class SnakeToCamelLocalVariableRector extends AbstractRector
{
    use CamelCaseName;
    use LocalVariableSafety;

    /** Sonar php:S117. Selecciona funciones, métodos y cierres con ámbito propio. */
    public function getNodeTypes(): array
    {
        return [
            ClassMethod::class,
            Function_::class,
            Closure::class,
            ArrowFunction::class,
        ];
    }

    /** Sonar php:S117. Renombra variables y parámetros sin colisiones y sincroniza sus usos y PHPDoc. */
    public function refactor(Node $node): ?Node
    {
        $variables = [];
        $parameters = [];
        $protected = array_fill_keys(self::RESERVED, true);
        $unsafe = false;

        foreach ($node->getParams() as $parameter) {
            if (is_string($parameter->var->name)) {
                $variables[$parameter->var->name] = true;
                $parameters[$parameter->var->name] = true;
                // Los parámetros promocionados también definen propiedades de la clase.
                if ($parameter->flags !== 0) {
                    $protected[$parameter->var->name] = true;
                }
            }
        }

        if ($node instanceof Closure) {
            foreach ($node->uses as $use) {
                $protected[$use->var->name] = true;
            }
        }

        $this->traverseNodesWithCallable($node, function (Node $subNode) use (
            $node,
            &$variables,
            &$protected,
            &$unsafe
        ) {
            if ($subNode !== $node && ($subNode instanceof FunctionLike || $subNode instanceof ClassLike)) {
                if ($subNode instanceof Closure) {
                    foreach ($subNode->uses as $use) {
                        $variables[$use->var->name] = true;
                        $protected[$use->var->name] = true;
                    }
                } elseif ($subNode instanceof ArrowFunction) {
                    // Sus variables libres se capturan implícitamente desde este scope.
                    $this->traverseNodesWithCallable($subNode, function (Node $arrowNode) use (
                        &$variables,
                        &$protected,
                        &$unsafe
                    ) {
                        if ($arrowNode instanceof Variable && is_string($arrowNode->name)) {
                            $variables[$arrowNode->name] = true;
                            $protected[$arrowNode->name] = true;
                        } elseif ($arrowNode instanceof Variable) {
                            $unsafe = true;
                        }

                        return null;
                    });
                }

                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            if ($subNode instanceof Global_) {
                foreach ($subNode->vars as $variable) {
                    if (is_string($variable->name)) {
                        $protected[$variable->name] = true;
                    }
                }
            }

            if ($this->usesDynamicVariables($subNode)) {
                // Estas construcciones pueden acceder a variables mediante sus nombres originales.
                $unsafe = true;
            }

            if ($subNode instanceof Variable && is_string($subNode->name)) {
                $variables[$subNode->name] = true;
            }

            return null;
        });

        if ($unsafe) {
            return null;
        }

        if ($node instanceof ArrowFunction) {
            foreach ($variables as $name => $unused) {
                if (!isset($parameters[$name])) {
                    $protected[$name] = true;
                }
            }
        }

        $renames = [];
        $targets = [];
        foreach ($variables as $name => $unused) {
            if (isset($protected[$name]) || preg_match(self::VALID_NAME, $name)) {
                continue;
            }

            $newName = $this->toCamelCase($name);
            if (
                !preg_match(self::VALID_NAME, $newName)
                || isset($variables[$newName])
                || isset($protected[$newName])
            ) {
                continue;
            }

            $renames[$name] = $newName;
            $targets[$newName] = ($targets[$newName] ?? 0) + 1;
        }

        foreach ($renames as $name => $newName) {
            if ($targets[$newName] > 1) {
                unset($renames[$name]);
            }
        }

        if ($renames === []) {
            return null;
        }

        $this->traverseNodesWithCallable($node, function (Node $subNode) use ($node, $renames) {
            if ($subNode !== $node && ($subNode instanceof FunctionLike || $subNode instanceof ClassLike)) {
                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            $this->renamePhpDoc($subNode, $renames);

            if ($subNode instanceof Variable && is_string($subNode->name) && isset($renames[$subNode->name])) {
                $subNode->name = $renames[$subNode->name];
            }

            return null;
        });

        return $node;
    }

    /** Sonar php:S117. Actualiza las referencias del PHPDoc y los tokens originales de los cierres. */
    private function renamePhpDoc(Node $node, array $renames): void
    {
        $docComment = $node->getDocComment();
        if ($docComment === null) {
            return;
        }

        $text = preg_replace_callback(
            '/\$([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)/',
            static function (array $matches) use ($renames): string {
                return '$' . ($renames[$matches[1]] ?? $matches[1]);
            },
            $docComment->getText()
        );
        if ($text !== $docComment->getText()) {
            $node->setDocComment(new Doc($text));
            if ($node instanceof Closure || $node instanceof ArrowFunction) {
                // El impresor conserva el token original de los PHPDoc en expresiones.
                $tokens = $this->file->getOldTokens();
                $position = $docComment->getStartTokenPos();
                if (isset($tokens[$position]) && $tokens[$position]->id === T_DOC_COMMENT) {
                    $tokens[$position]->text = $text;
                }
            }
        }
    }
}

// Sonar php:S100 y php:S1144. Protege métodos que pueden invocarse indirectamente.
trait PrivateMethodSafety
{
    /** Sonar php:S100 y php:S1144. Descarta clases con usos externos o resolución mágica de llamadas. */
    private function hasIndirectDispatch(Class_ $node): bool
    {
        return $node->isAnonymous() || $node->getTraitUses() || $node->getMethod('__call')
            || $node->getMethod('__callStatic');
    }

    /** Sonar php:S100 y php:S1144. Solo el renombrado admite llamadas directas que se puedan actualizar. */
    private function filterPrivateMethods(Class_ $node, array $candidates, bool $renaming): array
    {
        $unsafe = false;
        $this->traverseNodesWithCallable($node, function (Node $part) use (
            $node,
            &$candidates,
            &$unsafe,
            $renaming
        ) {
            if (
                ($part instanceof ClassLike && $part !== $node) || $part instanceof Eval_
                || $part instanceof Include_
            ) {
                $unsafe = true;

                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }
            if (
                $part instanceof FuncCall && (!$part->name instanceof Node\Name || $this->isNames($part, [
                    'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
                    'get_class_methods', 'method_exists', 'is_callable',
                ]))
            ) {
                $unsafe = true;
            }
            if ($part instanceof New_ && $part->class instanceof Node\Name && $this->isNames($part->class, [
                ReflectionClass::class, ReflectionMethod::class, ReflectionObject::class,
            ])) {
                $unsafe = true;
            }
            // Sonar php:S100 y php:S1144. Un callback puede construir el nombre en tiempo de ejecución.
            if (
                $part instanceof Node\Expr\Array_ && count($part->items) === 2
                && ($part->items[0]->value ?? null) instanceof Variable && $part->items[0]->value->name === 'this'
                && !(($part->items[1]->value ?? null) instanceof String_)
            ) {
                $unsafe = true;
            }
            if ($part instanceof String_) {
                $parts = explode('::', $part->value);
                unset($candidates[strtolower(end($parts))]);
            }
            if (
                $part instanceof Node\Expr\MethodCall || $part instanceof Node\Expr\NullsafeMethodCall
                || $part instanceof Node\Expr\StaticCall
            ) {
                if (!$part->name instanceof Node\Identifier) {
                    $unsafe = true;
                } elseif (!$renaming) {
                    unset($candidates[strtolower($part->name->toString())]);
                } elseif (
                    $part instanceof Node\Expr\StaticCall
                    ? !$part->class instanceof Node\Name || strcasecmp($part->class->toString(), 'self') !== 0
                    : !$part->var instanceof Variable || $part->var->name !== 'this'
                ) {
                    // No se renombra una llamada cuyo receptor no pertenece inequívocamente a esta clase.
                    unset($candidates[strtolower($part->name->toString())]);
                }
            }

            return null;
        });

        return $unsafe ? [] : $candidates;
    }
}

// Sonar php:S1144. Conserva los contratos, métodos mágicos, anotaciones y callbacks potenciales.
final class RemoveUnreferencedPrivateMethodRector extends AbstractRector
{
    use PrivateMethodSafety;

    /** Sonar php:S1144. Limita la búsqueda a la clase que puede acceder al método privado. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S1144. Elimina solo métodos privados sin llamadas ni referencias indirectas detectadas. */
    public function refactor(Node $node): ?Node
    {
        if ($this->hasIndirectDispatch($node) || $node->attrGroups) {
            return null;
        }
        $candidates = [];
        foreach ($node->stmts as $i => $method) {
            // Sonar php:S1144. Los métodos estáticos también pueden referenciarse como cadenas Clase::método.
            if (
                !$method instanceof ClassMethod || !$method->isPrivate() || $method->isStatic() || $method->attrGroups
            ) {
                continue;
            }
            $name = strtolower($method->name->toString());
            if (
                str_starts_with($name, '__') || $method->isAbstract()
                || preg_match(
                    '/@(?!access\b|param\b|return\b|throws\b|see\b|author\b|since\b)\w/i',
                    (string) $method->getDocComment()
                )
            ) {
                continue;
            }
            $candidates[$name] = $i;
        }
        if (!$candidates) {
            return null;
        }
        $unused = $this->filterPrivateMethods($node, $candidates, false);
        if (!$unused) {
            return null;
        }
        foreach ($unused as $index) {
            unset($node->stmts[$index]);
        }
        $node->stmts = array_values($node->stmts);

        return $node;
    }
}

// Sonar php:S100. Renombra métodos privados y sus llamadas directas sin cambiar contratos públicos.
final class CamelCasePrivateMethodRector extends AbstractRector
{
    use CamelCaseName;
    use PrivateMethodSafety;

    /** Sonar php:S100. Selecciona clases para revisar los nombres y las llamadas de sus métodos privados. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S100. Renombra métodos privados y sus llamadas sin colisiones ni accesos dinámicos ambiguos. */
    public function refactor(Node $node): ?Node
    {
        if ($this->hasIndirectDispatch($node)) {
            return null;
        }

        $reflection = ScopeFetcher::fetch($node)->getClassReflection();
        $renames = [];
        foreach ($node->getMethods() as $method) {
            $old = $method->name->toString();
            if (
                !$method->isPrivate() || $method->attrGroups || str_starts_with($old, '__')
                || preg_match(self::VALID_NAME, $old)
            ) {
                continue;
            }
            $ascii = $old;
            if (!preg_match('/^[\x00-\x7f]+$/D', $old)) {
                if (!function_exists('iconv') || preg_match('//u', $old) !== 1) {
                    continue;
                }
                $ascii = iconv('UTF-8', 'ASCII//TRANSLIT', $old);
                if ($ascii === false) {
                    continue;
                }
            }
            $new = $this->toCamelCase($ascii);
            if (
                !preg_match(self::VALID_NAME, $new) || $node->getMethod($new)
                || ($reflection !== null && $reflection->hasMethod($new))
            ) {
                continue;
            }
            $renames[strtolower($old)] = $new;
        }
        $targets = array_count_values(array_map('strtolower', $renames));
        $renames = array_filter($renames, static fn (string $name): bool => $targets[strtolower($name)] === 1);
        if ($renames === []) {
            return null;
        }

        $renames = $this->filterPrivateMethods($node, $renames, true);
        if ($renames === []) {
            return null;
        }

        $this->traverseNodesWithCallable($node, static function (Node $part) use ($renames) {
            if (
                $part instanceof ClassMethod || $part instanceof Node\Expr\MethodCall
                || $part instanceof Node\Expr\NullsafeMethodCall || $part instanceof Node\Expr\StaticCall
            ) {
                $new = $renames[strtolower($part->name->toString())] ?? null;
                if ($new !== null) {
                    $part->name = new Node\Identifier($new, $part->name->getAttributes());
                }
            }

            return null;
        });

        return $node;
    }
}

// Sonar php:S112, php:S116, php:S1172, php:S1185, php:S1854 y xml:S125. Delimita los ficheros consultados.
final class ProjectSourceFiles
{
    public const CONFIG_FILES = ['rector.php', '.php-cs-fixer.php'];

    public const EXCLUDED = [
        'igep', 'templates_c', 'wscomun', 'jasper', 'custom', 'doc', 'bbdd', 'vendor', 'node_modules',
        '.git', '.svn', '.hg',
    ];

    /**
     * Sonar php:S112, php:S116, php:S1172, php:S1185, php:S1854 y xml:S125. Recorre los archivos permitidos.
     * El índice de declaraciones puede consultar el framework sin modificarlo.
     */
    public static function paths(string $extension = 'php', bool $forInheritance = false): Generator
    {
        $excluded = $forInheritance ? array_diff(self::EXCLUDED, ['igep']) : self::EXCLUDED;
        $tree = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file) => !in_array($file->getFilename(), self::CONFIG_FILES, true)
                && !$file->isLink() && !str_starts_with($file->getFilename(), '.')
                && !in_array($file->getFilename(), $excluded, true)
        );
        foreach (new RecursiveIteratorIterator($tree) as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                yield $file->getPathname();
            }
        }
    }

    /** Sonar xml:S125. Excluye las variantes de configuración y los XML que PHP podría interpretar como código. */
    public static function excludedXml(): Generator
    {
        foreach (self::paths('xml') as $path) {
            if (stripos(basename($path), 'gvHidraConfig') !== false || ini_get('short_open_tag')
                || preg_match('/<\?(?:php\b|=)/i', file_get_contents($path))) {
                yield $path;
            }
        }
    }
}

// Sonar php:S1172. Elimina parámetros finales sin uso y sus argumentos posicionales sin efectos.
final class RemoveUnusedTrailingParameterRector extends AbstractRector
{
    use LocalVariableSafety;

    private ?array $signatures = null;

    // Sonar php:S1172. Referencias y firmas que no permiten eliminar un parámetro de manera local.
    private array $definitions = [];
    private array $localCalls = [];
    private array $staticCalls = [];
    private array $indirect = [];
    private bool $indexed = false;

    /** Sonar php:S1172. Selecciona declaraciones y llamadas cuyos argumentos se pueden sincronizar. */
    public function getNodeTypes(): array
    {
        return [
            If_::class, Class_::class, Function_::class, FuncCall::class,
            Node\Expr\StaticCall::class, Node\Expr\MethodCall::class,
        ];
    }

    /** Sonar php:S1172. Recorta parámetros finales sin uso, sus etiquetas @param y los argumentos correspondientes. */
    public function refactor(Node $node): ?Node
    {
        $this->signatures ??= $this->collectSignatures();
        if ($node instanceof If_) {
            return $this->indexed && $this->trimFallback($node) ? $node : null;
        }
        if ($node instanceof Node\Expr\CallLike) {
            $owner = $node->getAttribute(AttributeKey::SCOPE)?->getClassReflection()?->getName();
            $key = $this->callKey($node, $owner);
            $limit = $this->signatures[$key] ?? null;
            if ($limit === null || count($node->args) <= $limit || !$this->canTrim($node, $limit)) {
                return null;
            }
            $node->args = array_slice($node->args, 0, $limit);

            return $node;
        }

        if ($node instanceof Class_ && ($node->extends || $node->implements || $node->getTraitUses())) {
            return null;
        }
        $changed = $this->indexed && $node instanceof Class_ && $this->trimForwardedParameters($node);
        foreach ($node instanceof Class_ ? $node->getMethods() : [$node] as $function) {
            $key = strtolower(($node instanceof Class_ ? $this->getName($node) . '::' : '') . $function->name);
            $limit = $this->signatures[$key] ?? null;
            if ($limit === null || $this->unusedFrom($function) !== $limit) {
                continue;
            }

            $removed = array_splice($function->params, $limit);
            $doc = $function->getDocComment();
            if ($doc !== null) {
                $text = $doc->getText();
                foreach ($removed as $param) {
                    $name = preg_quote($param->var->name, '~');
                    $tag = '@param\h+[^$\r\n]*\$' . $name . '\b[^\r\n]*';
                    $text = preg_replace('~^\h*\*\h+' . $tag . '\R~m', '', $text);
                    $text = preg_replace('~^/\*\*\h+' . $tag . '\*/$~D', '', $text);
                }
                if ($text === '' || preg_match('~^/\*\*\s*\*/$~D', $text)) {
                    $function->setAttribute('comments', array_values(array_filter(
                        $function->getComments(),
                        static fn ($comment) => $comment !== $doc
                    )));
                } elseif ($text !== $doc->getText()) {
                    $function->setDocComment(new Doc($text));
                }
            }
            $changed = true;
        }

        return $changed ? $node : null;
    }

    /** Sonar php:S1172. Conserva las llamadas a la implementación real y simplifica solo el sustituto sin efectos. */
    private function trimFallback(If_ $if): bool
    {
        if (!$if->cond instanceof Node\Expr\BooleanNot || count($if->stmts) !== 1) {
            return false;
        }
        $test = $if->cond->expr;
        $class = $if->stmts[0];
        if (
            !$test instanceof FuncCall || !$this->isName($test, 'class_exists')
            || !(($test->args[0]->value ?? null) instanceof String_)
            || !$class instanceof Class_ || !$class->name || $class->extends || $class->implements
            || $class->getTraitUses() || $class->attrGroups
            || strcasecmp(ltrim($test->args[0]->value->value, '\\'), (string) $this->getName($class)) !== 0
        ) {
            return false;
        }
        $changed = false;
        foreach ($class->getMethods() as $method) {
            $name = strtolower($method->name->toString());
            if (
                !$method->isPublic() || !$method->isStatic() || $method->byRef || $method->getDocComment()
                || isset($this->indirect[$name]) || count($method->stmts ?? []) !== 1
                || !$method->stmts[0] instanceof Nop || !$method->stmts[0]->getComments()
                || $this->unusedFrom($method) !== 0
            ) {
                continue;
            }
            // PHP admite argumentos posicionales extra en funciones de usuario. Los nombrados exigen la firma.
            $method->params = [];
            $changed = true;
        }

        return $changed;
    }

    /** Sonar php:S1172. Propaga la retirada por cadenas de llamadas locales con el mismo tipo ya comprobado. */
    private function trimForwardedParameters(Class_ $class): bool
    {
        if ($class->isAnonymous() || $class->getMethod('__call') || $class->getMethod('__callStatic')) {
            return false;
        }
        $changed = false;
        $finder = new PhpParser\NodeFinder();
        do {
            $repeat = false;
            foreach ($class->getMethods() as $method) {
                $name = strtolower($method->name->toString());
                $parameter = $method->params[0] ?? null;
                if (
                    count($method->params) !== 1 || !$parameter->type instanceof Node\Identifier
                    || $parameter->default || $method->isStatic() || $method->byRef
                    || preg_match('/@(?:[a-z-]+-)?param\b/i', (string) $method->getDocComment())
                    || isset($this->staticCalls[$name])
                    || ($this->definitions[$name] ?? 0) !== 1 || isset($this->indirect[$name])
                    || empty($this->localCalls[$name]) || $this->unusedFrom($method, true) !== 0
                ) {
                    continue;
                }
                $calls = [];
                foreach ($class->getMethods() as $caller) {
                    foreach ($finder->findInstanceOf($caller, Node\Expr\MethodCall::class) as $call) {
                        if (!$call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== $name) {
                            continue;
                        }
                        if (!$this->isTypedForward($caller, $call, $parameter)) {
                            continue 3;
                        }
                        $calls[] = $call;
                    }
                }
                if (count($calls) !== $this->localCalls[$name]) {
                    continue;
                }
                foreach ($calls as $call) {
                    $call->args = [];
                }
                $method->params = [];
                $changed = $repeat = true;
            }
        } while ($repeat);

        return $changed;
    }

    /** Sonar php:S1172. Comprueba que se reenvíe un parámetro sin reasignaciones, capturas ni efectos. */
    private function isTypedForward(ClassMethod $caller, Node\Expr\MethodCall $call, Node\Param $parameter): bool
    {
        $arg = $call->args[0] ?? null;
        if (
            count($call->args) !== 1 || !$arg instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef
            || !$arg->value instanceof Variable || !is_string($arg->value->name) || $arg->getComments()
            || !$call->var instanceof Variable || $call->var->name !== 'this'
        ) {
            return false;
        }
        $name = $arg->value->name;
        foreach ($caller->params as $source) {
            if (
                $source->var->name !== $name || $source->byRef || $source->variadic || $source->default
                || !$this->nodeComparator->areNodesEqual($source->type, $parameter->type)
            ) {
                continue;
            }
            return !(new PhpParser\NodeFinder())->findFirst($caller->stmts, function (Node $part) use ($name): bool {
                return $part instanceof FunctionLike || $part instanceof ClassLike || $this->usesDynamicVariables($part)
                    || $part instanceof Node\Expr\AssignRef || $part instanceof Node\Stmt\Global_
                    || ($part instanceof Node\Expr\Assign && $part->var instanceof Variable
                        && $part->var->name === $name)
                    || $part instanceof Node\Expr\AssignOp || $part instanceof Node\Stmt\Unset_
                    || $part instanceof Node\Expr\PreInc || $part instanceof Node\Expr\PostInc
                    || $part instanceof Node\Expr\PreDec || $part instanceof Node\Expr\PostDec
                    || ($part instanceof Node\Stmt\Catch_ && $part->var?->name === $name)
                    || $part instanceof Node\Stmt\Foreach_ || $part instanceof Node\Stmt\Static_;
            });
        }

        return false;
    }

    /** Sonar php:S1172. Indexa usos posicionales, llamadas indirectas y posibles sobrescrituras de métodos. */
    private function indexMethodUses(array $nodes, PhpParser\NodeFinder $finder): void
    {
        foreach ($finder->findInstanceOf($nodes, ClassMethod::class) as $method) {
            $name = strtolower($method->name->toString());
            $this->definitions[$name] = ($this->definitions[$name] ?? 0) + 1;
        }
        foreach ($finder->findInstanceOf($nodes, String_::class) as $string) {
            // Sonar php:S1172. Indexa solo identificadores de callbacks, sin retener textos o consultas completos.
            if (preg_match('/(?:^|::)([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\z/', $string->value, $match)) {
                $this->indirect[strtolower($match[1])] = true;
            }
        }
        foreach ($finder->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
            if (!(($call->name ?? null) instanceof Node\Identifier)) {
                continue;
            }
            $name = strtolower($call->name->toString());
            if (
                $call instanceof Node\Expr\MethodCall && $call->var instanceof Variable && $call->var->name === 'this'
            ) {
                $this->localCalls[$name] = ($this->localCalls[$name] ?? 0) + 1;
            } elseif (!$call instanceof Node\Expr\StaticCall) {
                $this->indirect[$name] = true;
            } else {
                $this->staticCalls[$name] = true;
            }
            foreach ($call->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->name || $arg->unpack || $arg->byRef) {
                    $this->indirect[$name] = true;
                }
            }
        }
    }

    /** Sonar php:S1172. Cruza declaraciones y llamadas del proyecto para descartar firmas ambiguas o heredadas. */
    private function collectSignatures(): array
    {
        $parser = (new PhpParser\ParserFactory())->createForHostVersion();
        $finder = new PhpParser\NodeFinder();
        $limits = $calls = $blocked = $seen = $unknown = [];
        foreach (ProjectSourceFiles::paths() as $path) {
            try {
                $nodes = $parser->parse(file_get_contents($path)) ?? [];
            } catch (PhpParser\Error) {
                // Sin un índice completo no se pueden descartar llamadas con argumentos nombrados.
                return [];
            }
            $this->indexMethodUses($nodes, $finder);
            foreach ($nodes as $node) {
                $class = $node instanceof Class_ ? $node->name->toString() : null;
                foreach ($finder->findInstanceOf($node, Node\Expr\CallLike::class) as $call) {
                    $key = $this->callKey($call, $class);
                    if ($key !== null) {
                        $calls[$key][] = $call;
                    } elseif (($call->name ?? null) instanceof Node\Identifier) {
                        $unknown[strtolower($call->name->toString())] = true;
                    }
                }
                if ($node instanceof Class_ && $node->extends !== null) {
                    $blocked[strtolower($node->extends->toString())] = true;
                }
                if (!$node instanceof Function_ && !$node instanceof Class_) {
                    continue;
                }
                $owner = $node instanceof Class_ ? strtolower($node->name->toString()) . '::' : '';
                foreach ($node instanceof Class_ ? $node->getMethods() : [$node] as $function) {
                    $key = $owner . strtolower($function->name->toString());
                    if (isset($seen[$key])) {
                        unset($limits[$key]);

                        continue;
                    }
                    $seen[$key] = true;
                    if ($node instanceof Class_ && ($node->extends || $node->implements || $node->getTraitUses())) {
                        continue;
                    }
                    $limit = $this->unusedFrom($function);
                    if ($limit !== null) {
                        $limits[$key] = $limit;
                    }
                }
            }
        }
        foreach ($limits as $key => $limit) {
            // Exigir una llamada directa conocida. Los callbacks y la herencia requieren revisión específica.
            $parts = explode('::', $key);
            if (!isset($calls[$key]) || isset($blocked[$parts[0]]) || isset($unknown[end($parts)])) {
                unset($limits[$key]);

                continue;
            }
            foreach ($calls[$key] as $call) {
                if (!$this->canTrim($call, $limit)) {
                    unset($limits[$key]);

                    break;
                }
            }
        }

        $this->indexed = true;

        return $limits;
    }

    /** Sonar php:S1172. Calcula el primer parámetro final prescindible y devuelve null si no puede eliminar ninguno. */
    private function unusedFrom(ClassMethod|Function_ $function, bool $verifiedType = false): ?int
    {
        if (!$function->params || !$function->stmts || $function->attrGroups
            || str_starts_with($function->name->toString(), '__')) {
            return null;
        }
        $used = [];
        $finder = new PhpParser\NodeFinder();
        $unsafe = $finder->findFirst($function->stmts, function (Node $part) use (&$used): bool {
            if ($part instanceof Variable && is_string($part->name)) {
                $used[$part->name] = true;
            }

            return $this->usesDynamicVariables($part)
                || ($part instanceof FuncCall
                    && $this->isNames($part, ['func_get_arg', 'func_get_args', 'func_num_args']));
        });
        if ($unsafe !== null) {
            return null;
        }

        $limit = count($function->params);
        foreach (array_reverse($function->params) as $param) {
            $name = $param->var->name;
            if (
                !is_string($name) || isset($used[$name]) || (!$verifiedType && $param->type)
                || $param->flags || $param->attrGroups || $param->getComments()
                || $param->variadic || $param->byRef
                || ($param->default !== null && !$param->default instanceof Node\Scalar
                    && !$param->default instanceof Node\Expr\ConstFetch)
            ) {
                break;
            }
            --$limit;
        }

        return $limit < count($function->params) ? $limit : null;
    }

    /** Sonar php:S1172. Identifica la función o el método llamado cuando se puede determinar su propietario. */
    private function callKey(Node\Expr\CallLike $call, ?string $owner): ?string
    {
        if ($call instanceof FuncCall && $call->name instanceof Node\Name) {
            return strtolower($call->name->toString());
        }
        if (!(($call->name ?? null) instanceof Node\Identifier)) {
            return null;
        }
        if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name) {
            $owner = $this->isNames($call->class, ['self', 'static']) ? $owner : $call->class->toString();
        } elseif ($call instanceof Node\Expr\MethodCall && $call->var instanceof New_
            && $call->var->class instanceof Node\Name) {
            $owner = $call->var->class->toString();
        } elseif (!$call instanceof Node\Expr\MethodCall || !$call->var instanceof Variable
            || $call->var->name !== 'this') {
            return null;
        }

        return $owner === null ? null : strtolower($owner . '::' . $call->name);
    }

    /**
     * Sonar php:S1172. Comprueba que los argumentos sean posicionales y que retirarlos conserve los efectos de la
     * llamada.
     */
    private function canTrim(Node\Expr\CallLike $call, int $limit): bool
    {
        if ($call->isFirstClassCallable()) {
            return false;
        }
        foreach ($call->args as $index => $arg) {
            if ($arg->unpack || $arg->name || $arg->byRef) {
                return false;
            }
            $value = $arg->value;
            if ($index < $limit || $value instanceof String_ || $value instanceof Int_
                || $value instanceof Node\Scalar\Float_ || ($value instanceof Variable && is_string($value->name))) {
                continue;
            }
            if ($value instanceof Node\Expr\ConstFetch && $this->isNames($value, ['true', 'false', 'null'])) {
                continue;
            }
            if (
                !$value instanceof FuncCall || !$this->isName($value, 'get_class') || count($value->args) !== 1
                || !(($value->args[0]->value ?? null) instanceof Variable) || $value->args[0]->value->name !== 'this'
            ) {
                return false;
            }
        }

        return true;
    }
}

// Sonar php:S112, php:S116, php:S1185 y php:S1854. Resuelve declaraciones y alias sin ejecutar código.
trait ProjectClassLookup
{
    private ?array $classFiles = null;

    private array $classDeclarations = [];

    /**
     * Sonar php:S112, php:S116, php:S1185 y php:S1854. Excluye dobles y archivos de prueba del índice de producción.
     */
    private function isTestFile(string $path): bool
    {
        $relative = str_starts_with($path, __DIR__) ? substr($path, strlen(__DIR__)) : $path;

        return (bool) preg_match('~(?:^|/)(?:tests?|fixtures|stubs|mocks)/~i', str_replace('\\', '/', $relative));
    }

    /**
     * Sonar php:S112, php:S116, php:S1185 y php:S1854. Indexa las declaraciones por nombre corto.
     */
    private function indexClassFiles(): array
    {
        $files = [];
        foreach (ProjectSourceFiles::paths('php', forInheritance: true) as $path) {
            if ($this->isTestFile($path) || !is_readable($path)) {
                continue;
            }
            $afterClass = false;
            foreach (PhpToken::tokenize(file_get_contents($path)) as $token) {
                if ($token->isIgnorable()) {
                    continue;
                }
                if ($afterClass && $token->id === T_STRING) {
                    $files[strtolower($token->text)][$path] = true;
                }
                $afterClass = in_array($token->id, [T_CLASS, T_INTERFACE], true);
            }
        }

        return $files;
    }

    /**
     * Sonar php:S112, php:S116, php:S1185 y php:S1854. Rechaza clases condicionales, duplicadas o ilegibles.
     */
    private function findClass(string $name): ?Class_
    {
        $declaration = $this->findDeclaration($name);

        return $declaration instanceof Class_ ? $declaration : null;
    }

    /** Sonar php:S112, php:S116, php:S1185 y php:S1854. Resuelve clases e interfaces sin cargar la aplicación. */
    private function findDeclaration(string $name): ?ClassLike
    {
        if ($name === '') {
            return null;
        }
        $name = strtolower($name);
        if (array_key_exists($name, $this->classDeclarations)) {
            return $this->classDeclarations[$name];
        }
        // Confirmar el nombre completo y resolver alias sin cargar ni ejecutar los archivos.
        $this->classFiles ??= $this->indexClassFiles();
        $short = (new Node\Name($name))->getLast();
        $parser = (new PhpParser\ParserFactory())->createForHostVersion();
        $match = null;
        foreach (array_keys($this->classFiles[$short] ?? []) as $path) {
            try {
                $nodes = $parser->parse(file_get_contents($path)) ?? [];
                $traverser = new PhpParser\NodeTraverser(
                    new NodeVisitor\NameResolver(),
                    new NodeVisitor\ParentConnectingVisitor(true)
                );
                $nodes = $traverser->traverse($nodes);
            } catch (PhpParser\Error) {
                return $this->classDeclarations[$name] = null;
            }
            foreach ((new PhpParser\NodeFinder())->findInstanceOf($nodes, ClassLike::class) as $class) {
                if ($class->namespacedName?->toLowerString() !== $name) {
                    continue;
                }
                // Una declaración condicional o duplicada no identifica con certeza la clase en ejecución.
                $container = $class->getAttribute('weak_parent')?->get();
                if ($match !== null || ($container !== null && !$container instanceof Node\Stmt\Namespace_)) {
                    return $this->classDeclarations[$name] = null;
                }
                $match = $class;
            }
        }

        return $this->classDeclarations[$name] = $match;
    }
}

// Sonar php:S116. Retira declaraciones públicas redundantes sin renombrar la propiedad heredada ni sus usos.
final class RemoveRedundantInheritedPropertyRector extends AbstractRector
{
    use ProjectClassLookup;

    /** Sonar php:S116. Selecciona clases para comparar sus propiedades con las heredadas. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S116. Retira declaraciones públicas iniciales que repiten una propiedad heredada equivalente. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->extends || $node->isAnonymous() || $node->getTraitUses() || $node->isReadonly()
            || $this->isTestFile($this->file->getFilePath())) {
            return null;
        }

        $changed = false;
        // Solo se revisa el bloque inicial de propiedades generadas.
        foreach ($node->stmts as $index => $property) {
            if ($property instanceof Nop) {
                continue;
            }
            if (!$property instanceof Property) {
                break;
            }
            if ($property->flags !== Modifiers::PUBLIC || !$this->isPlainProperty($property)
                || $property->getComments() || $property->props[0]->getComments()) {
                continue;
            }
            $name = $property->props[0]->name->toString();
            if ($this->isInherited($node, $name)) {
                unset($node->stmts[$index]);
                // Retirar solo separadores generados, sin comentarios ni posición en el original.
                $next = $node->stmts[$index + 1] ?? null;
                if ($next instanceof Nop && $next->getStartTokenPos() === -1 && !$next->getComments()) {
                    unset($node->stmts[$index + 1]);
                }
                $changed = true;
            }
        }
        if (!$changed) {
            return null;
        }
        $node->stmts = array_values($node->stmts);

        return $node;
    }

    /** Sonar php:S116. Exige una sola propiedad pública sin tipo, atributos, accesores ni valor inicial. */
    private function isPlainProperty(Property $property): bool
    {
        // El modificador 0 corresponde a la declaración pública clásica con var.
        return in_array($property->flags, [0, Modifiers::PUBLIC], true)
            && !$property->type && !$property->attrGroups && !$property->hooks
            && count($property->props) === 1 && $property->props[0]->default === null;
    }

    /** Sonar php:S116. Recorre los antecesores hasta confirmar la propiedad o encontrar una ambigüedad. */
    private function isInherited(Class_ $class, string $name): bool
    {
        $seen = [strtolower($this->getName($class) ?? '') => true];
        while ($class->extends) {
            $parent = strtolower($this->getName($class->extends) ?? '');
            if ($parent === '' || isset($seen[$parent])) {
                return false;
            }
            $seen[$parent] = true;
            $class = $this->findClass($parent);
            if (!$class || $class->isReadonly() || $class->getTraitUses()) {
                return false;
            }
            foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
                if ($param->isPromoted() && $param->var->name === $name) {
                    return false;
                }
            }
            $property = $class->getProperty($name);
            if ($property) {
                return $this->isPlainProperty($property);
            }
        }

        return false;
    }
}

// Sonar php:S116. Renombra propiedades internas sin alterar contratos de herencia o interfaces.
final class CamelCasePropertyRector extends AbstractRector
{
    use CamelCaseName;
    use ProjectClassLookup;

    /**
     * Sonar php:S116. Solo se renombran propiedades estáticas públicas tras revisar sus usos externos.
     * Cada clave es un nombre de clase completo y su valor es la lista de propiedades autorizadas.
     *
     * @var array<string, list<string>>
     */
    private const PUBLIC_PROPERTIES = [];

    /** Sonar php:S116. Clases con descendientes conocidos, incluidos alias y clases anónimas. */
    private ?array $extendedClasses = null;

    /** Sonar php:S116. Selecciona clases y accesos estáticos que pueden aparecer en otros archivos. */
    public function getNodeTypes(): array
    {
        return [Class_::class, Node\Expr\StaticPropertyFetch::class];
    }

    /** Sonar php:S116. Actualiza declaraciones, accesos y PHPDoc de las propiedades cuyo cambio se ha validado. */
    public function refactor(Node $node): ?Node
    {
        if ($node instanceof Node\Expr\StaticPropertyFetch) {
            if (!$node->class instanceof Node\Name || !$node->name instanceof Node\VarLikeIdentifier) {
                return null;
            }
            $owner = $this->getName($node->class);
            $old = $node->name->toString();
            if (!in_array($old, self::PUBLIC_PROPERTIES[$owner] ?? [], true)) {
                return null;
            }
            $new = $this->toCamelCase($old);
            $class = $this->findClass($owner);
            if ($class === null) {
                return null;
            }
            // Otro proceso de Rector puede haber actualizado ya la declaración.
            if ($class->getProperty($old) !== null ? !isset($this->renames($class)[$old])
                : !$class->getProperty($new)?->isStatic()) {
                return null;
            }
            $node->name = new Node\VarLikeIdentifier($new);

            return $node;
        }

        $names = $this->renames($node);
        if (!$names) {
            return null;
        }
        $this->updatePropertyDoc($node, $names);
        foreach ($node->getProperties() as $property) {
            $this->updatePropertyDoc($property, $names);
            foreach ($property->props as $item) {
                $name = $item->name->toString();
                if (isset($names[$name])) {
                    $item->name = new Node\VarLikeIdentifier($names[$name]);
                }
            }
        }
        $this->traverseNodesWithCallable($node, function (Node $part) use ($node, $names) {
            if ($part !== $node && $part instanceof ClassLike) {
                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }
            if ($part instanceof Node\Expr\StaticPropertyFetch && $part->class instanceof Node\Name
                && $this->isNames($part->class, ['self', 'static', $this->getName($node)])
                && $part->name instanceof Node\VarLikeIdentifier && isset($names[$part->name->name])) {
                $part->name = new Node\VarLikeIdentifier($names[$part->name->name]);
            } elseif ($part instanceof Node\Expr\PropertyFetch && $part->var instanceof Variable
                && $part->var->name === 'this' && $part->name instanceof Node\Identifier
                && isset($names[$part->name->name])) {
                $part->name = new Node\Identifier($names[$part->name->name]);
            }

            return null;
        });

        return $node;
    }

    /** Sonar php:S116. Sincroniza los nombres de las propiedades en las etiquetas @var y @property. */
    private function updatePropertyDoc(Node $node, array $names): void
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            return;
        }
        $text = preg_replace_callback(
            '/(@(?:var|property(?:-read|-write)?)\h+[^$\r\n]*\$)(\w+)/',
            static fn ($m) => $m[1] . ($names[$m[2]] ?? $m[2]),
            $doc->getText()
        );
        if ($text !== $doc->getText()) {
            $node->setDocComment(new Doc($text));
        }
    }

    /** Sonar php:S116. Inspecciona también contratos de propiedades de interfaces heredadas en PHP 8.4. */
    private function hasPropertyContract(Class_ $class): bool
    {
        $pending = $class->implements;
        $seen = [];
        while ($pending) {
            $name = strtolower((string) $this->getName(array_pop($pending)));
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $interface = $this->findDeclaration($name);
            if (!$interface instanceof Node\Stmt\Interface_ || $interface->getProperties()) {
                return true;
            }
            array_push($pending, ...$interface->extends);
        }

        return false;
    }

    /** Sonar php:S116. Busca subclases antes de renombrar una propiedad protegida. */
    private function hasDescendants(string $owner): bool
    {
        if ($this->extendedClasses === null) {
            $this->extendedClasses = [];
            $parser = (new PhpParser\ParserFactory())->createForHostVersion();
            $finder = new PhpParser\NodeFinder();
            foreach (ProjectSourceFiles::paths() as $path) {
                $source = file_get_contents($path);
                if ($source === false) {
                    $this->extendedClasses['*'] = true;
                    break;
                }
                if (stripos($source, 'extends') === false) {
                    continue;
                }
                try {
                    $nodes = (new PhpParser\NodeTraverser(new NodeVisitor\NameResolver()))
                        ->traverse($parser->parse($source) ?? []);
                } catch (PhpParser\Error) {
                    $this->extendedClasses['*'] = true;
                    break;
                }
                foreach ($finder->findInstanceOf($nodes, Class_::class) as $child) {
                    if ($child->extends) {
                        $this->extendedClasses[$child->extends->toLowerString()] = true;
                    }
                }
            }
        }

        return isset($this->extendedClasses['*']) || isset($this->extendedClasses[strtolower($owner)]);
    }

    /** Sonar php:S116. Descarta nombres en conflicto, accesos dinámicos y propiedades públicas sin autorización. */
    private function renames(Class_ $class): array
    {
        if ($class->isAnonymous() || $class->getTraitUses()) {
            return [];
        }
        $owner = ($class->namespacedName ?? $class->name)->toString();
        $names = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $old = $item->name->toString();
                $approved = $property->isPublic() && $property->isStatic()
                    && in_array($old, self::PUBLIC_PROPERTIES[$owner] ?? [], true);
                if (preg_match(self::VALID_NAME, $old) || $property->hooks || $property->attrGroups) {
                    continue;
                }
                if (!$approved && (
                    $class->extends || $property->isPublic()
                    || ($property->isProtected() && ($property->isStatic() || $this->hasDescendants($owner)))
                    || $this->hasPropertyContract($class)
                )) {
                    continue;
                }
                $new = $this->toCamelCase($old);
                if (preg_match(self::VALID_NAME, $new) && !$class->getProperty($new)) {
                    $names[$old] = $new;
                }
            }
        }
        if (!$names) {
            return [];
        }
        $hooks = ['__get', '__set', '__isset', '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize'];
        foreach ($hooks as $hook) {
            if ($class->getMethod($hook)) {
                return [];
            }
        }
        $counts = array_count_values($names);
        $finder = new PhpParser\NodeFinder();
        foreach ($finder->findInstanceOf($class, Node\Param::class) as $param) {
            if ($param->flags && is_string($param->var->name)) {
                $counts[$param->var->name] = 2;
            }
        }
        $dynamic = $finder->findFirst($class, static function (Node $part) use ($names, $class): bool {
            if ($part instanceof Node\Expr\PropertyFetch || $part instanceof Node\Expr\NullsafePropertyFetch) {
                return $part->name instanceof Node\Expr || in_array($part->name->name, $names, true)
                    || (isset($names[$part->name->name])
                    && (!$part instanceof Node\Expr\PropertyFetch || !$part->var instanceof Variable
                        || $part->var->name !== 'this'));
            }
            if ($part instanceof Node\Expr\StaticPropertyFetch) {
                return $part->name instanceof Node\Expr || !$part->class instanceof Node\Name;
            }

            return ($part instanceof String_ && (isset($names[$part->value]) || in_array($part->value, $names, true)))
                || $part instanceof Eval_ || $part instanceof Include_
                || ($part instanceof ClassLike && $part !== $class);
        });

        return $dynamic ? [] : array_filter($names, static fn ($new) => $counts[$new] === 1);
    }
}

// Sonar php:S1264. Convierte for (; condición ;) en while si no hay inicialización ni actualización.
final class ConditionOnlyForToWhileRector extends AbstractRector
{
    /** Sonar php:S1264. Selecciona los bucles for. */
    public function getNodeTypes(): array
    {
        return [Node\Stmt\For_::class];
    }

    /** Sonar php:S1264. Convierte en while los for con una sola condición y sin comentarios en la cabecera. */
    public function refactor(Node $node): ?Node
    {
        if ($node->init || $node->loop || count($node->cond) !== 1 || $node->getStartTokenPos() < 0) {
            return null;
        }

        // El AST no conserva la posición de los comentarios entre los puntos y coma de la cabecera.
        $tokens = $this->file->getOldTokens();
        $end = isset($node->stmts[0]) ? $node->stmts[0]->getStartTokenPos() : $node->getEndTokenPos();
        for ($i = $node->getStartTokenPos(); $i < $end; ++$i) {
            if ($i > $node->cond[0]->getEndTokenPos() && $tokens[$i]->text === '{') {
                break;
            }
            if (in_array($tokens[$i]->id, [T_COMMENT, T_DOC_COMMENT], true)) {
                return null;
            }
        }

        $while = new Node\Stmt\While_($node->cond[0], $node->stmts);
        $this->mirrorComments($while, $node);

        return $while;
    }
}

// Sonar php:S5361. Sustituye preg_replace por str_replace solo para búsquedas y reemplazos literales.
final class LiteralPregReplaceRector extends AbstractRector
{
    /** Sonar php:S5361. Recibe el servicio de reflexión que distingue la función nativa de una función homónima. */
    public function __construct(private readonly PHPStan\Reflection\ReflectionProvider $reflectionProvider)
    {
    }

    /** Sonar php:S5361. Selecciona llamadas a funciones para localizar preg_replace. */
    public function getNodeTypes(): array
    {
        return [FuncCall::class];
    }

    /**
     * Sonar php:S5361. Usa str_replace cuando la búsqueda y el reemplazo son literales y no se consulta el estado de
     * PCRE.
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node->name instanceof Node\Name || !$this->isName($node->name, 'preg_replace')
            || count($node->args) !== 3 || $node->isFirstClassCallable()) {
            return null;
        }
        foreach ($node->args as $arg) {
            if ($arg->name !== null || $arg->unpack) {
                return null;
            }
        }
        [$pattern, $replacement, $subject] = $node->args;
        if (!$pattern->value instanceof String_ || !$replacement->value instanceof String_
            || strpbrk($replacement->value->value, '$\\') !== false) {
            return null;
        }

        // Excluir patrones vacíos, modificadores, escapes, metacaracteres y delimitadores internos.
        $regex = $pattern->value->value;
        if (strlen($regex) < 3 || !str_contains('/#~%!@', $regex[0]) || $regex[0] !== substr($regex, -1)) {
            return null;
        }
        $literal = substr($regex, 1, -1);
        if (strpbrk($literal, '\\.^$|?*+()[]{}' . $regex[0]) !== false) {
            return null;
        }

        // Respetar funciones del mismo nombre en otros espacios de nombres y el estado observable de PCRE.
        $scope = ScopeFetcher::fetch($node);
        if (!$scope->getNativeType($subject->value)->isString()->yes()
            || !$this->reflectionProvider->hasFunction($node->name, $scope)
            || !$this->reflectionProvider->getFunction($node->name, $scope)->isBuiltin()
            || stripos($this->file->getFileContent(), 'preg_last_error') !== false) {
            return null;
        }

        $node->name = new FullyQualified('str_replace');
        $pattern->value->value = $literal;

        return $node;
    }
}

// Sonar php:S1656. Retira solo autoasignaciones independientes de variables simples ya definidas.
final class RemoveSimpleSelfAssignmentRector extends AbstractRector
{
    use LocalVariableSafety;

    /** Sonar php:S1656. Selecciona bloques que contienen listas de sentencias. */
    public function getNodeTypes(): array
    {
        return NodeGroup::STMTS_AWARE;
    }

    /** Sonar php:S1656. Retira autoasignaciones redundantes sin dejar vacío el bloque. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->stmts || count($node->stmts) < 2) {
            return null;
        }
        $keep = array_filter($node->stmts, fn (Node $stmt): bool => !$this->isRedundant($stmt));
        // No dejar un método o una rama vacíos (php:S1186 y php:S108).
        if (!$keep || count($keep) === count($node->stmts)) {
            return null;
        }
        $node->stmts = array_values($keep);

        return $node;
    }

    /** Sonar php:S1656. Verifica que se asigna a sí misma una variable simple ya definida. */
    private function isRedundant(Node $node): bool
    {
        if (!$node instanceof Expression || $node->getComments() || $node->getStartTokenPos() < 0) {
            return false;
        }
        $assign = $node->expr;
        if (!$assign instanceof Node\Expr\Assign || !$assign->var instanceof Variable
            || !$assign->expr instanceof Variable || !is_string($assign->var->name)
            || $assign->var->name !== $assign->expr->name || in_array($assign->var->name, self::RESERVED, true)) {
            return false;
        }
        $tokens = $this->file->getOldTokens();
        for ($i = $node->getStartTokenPos(); $i <= $node->getEndTokenPos(); ++$i) {
            if (in_array($tokens[$i]->id, [T_COMMENT, T_DOC_COMMENT], true)) {
                return false;
            }
        }

        // La primera lectura de una variable no definida emitiría un aviso y la asignación la inicializaría.
        $scope = $node->getAttribute(AttributeKey::SCOPE);

        return $scope?->hasVariableType($assign->var->name)->yes() ?? false;
    }
}

// Sonar php:S1854. Elimina un valor por defecto sobrescrito antes de su primera lectura.
final class RemoveOverwrittenDefaultRector extends AbstractRector
{
    use LocalVariableSafety;

    /** Sonar php:S1854. Selecciona funciones y métodos con asignaciones locales. */
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class];
    }

    /** Sonar php:S1854. Descarta valores por defecto sobrescritos antes de su primera lectura. */
    public function refactor(Node $node): ?Node
    {
        $finder = new PhpParser\NodeFinder();
        if ($finder->findFirst($node, function (Node $part) use ($node): bool {
            return $this->usesDynamicVariables($part) || $part instanceof Node\Expr\AssignRef
                || $part instanceof Global_ || $part instanceof Node\Stmt\Static_ || $part instanceof Node\Stmt\TryCatch
                || ($part !== $node && $part instanceof FunctionLike) || ($part->byRef ?? false);
        })) {
            return null;
        }
        $changed = false;
        $this->traverseNodesWithCallable($node, function (Node $block) use (&$changed) {
            if (!isset($block->stmts) || count($block->stmts) < 2) {
                return null;
            }
            $stmts = array_values($block->stmts);
            foreach ($stmts as $i => $if) {
                if (
                    !$if instanceof If_ || !$if->cond instanceof Node\Expr\Empty_ || $if->else || $if->elseifs
                    || count($if->stmts) !== 1 || !$if->cond->expr instanceof Variable || $if->getComments()
                ) {
                    continue;
                }
                $name = $if->cond->expr->name;
                $default = $this->assignment($if->stmts[0]);
                $next = $this->assignment($stmts[$i + 1] ?? null);
                if (
                    !$default || !$next || $default->var->name !== $name || $if->stmts[0]->getComments()
                    || !($default->expr instanceof String_ || $default->expr instanceof Int_)
                ) {
                    continue;
                }
                if ($next->var->name === $name && ($next->expr instanceof String_ || $next->expr instanceof Int_)) {
                    unset($stmts[$i]);
                } elseif ($this->repeatsSessionLookup($stmts, $i, $name, $next)) {
                    // Conservar una lectura de sesión, el ternario y el valor por defecto posterior.
                    unset($stmts[$i - 2], $stmts[$i - 1], $stmts[$i]);
                } else {
                    continue;
                }
                $block->stmts = array_values($stmts);
                $changed = true;
            }

            return null;
        });

        return $changed ? $node : null;
    }

    /** Sonar php:S1854. Extrae la asignación directa a una variable simple, si existe. */
    private function assignment(?Node $statement): ?Node\Expr\Assign
    {
        return $statement instanceof Expression && $statement->expr instanceof Node\Expr\Assign
            && $statement->expr->var instanceof Variable ? $statement->expr : null;
    }

    /** Sonar php:S1854. Comprueba si la segunda lectura de sesión sustituye la primera y su valor por defecto. */
    private function repeatsSessionLookup(array $stmts, int $i, string $name, Node\Expr\Assign $next): bool
    {
        $first = $this->assignment($stmts[$i - 2] ?? null);
        $read = $this->assignment($stmts[$i - 1] ?? null);
        $last = $this->assignment($stmts[$i + 2] ?? null);
        if (
            !$first || !$read || !$last || $stmts[$i - 2]->getComments() || $stmts[$i - 1]->getComments()
            || !$this->nodeComparator->areNodesEqual($first, $next) || $next->var->name === $name
            || !$next->expr instanceof Node\Expr\StaticCall || !$next->expr->class instanceof Node\Name
            || !$this->isName($next->expr->class, 'IgepSession') || !$next->expr->name instanceof Node\Identifier
            || !$this->isName($next->expr->name, 'dameDatosUsuario')
            || $next->expr->args || $read->var->name !== $name || $last->var->name !== $name
        ) {
            return false;
        }
        $field = $read->expr;
        $value = $last->expr;

        return $field instanceof Node\Expr\ArrayDimFetch && $field->dim instanceof String_
            && $this->nodeComparator->areNodesEqual($field->var, $next->var)
            && $value instanceof Node\Expr\Ternary && $value->cond instanceof Node\Expr\Empty_
            && $this->nodeComparator->areNodesEqual($field, $value->cond->expr)
            && $this->nodeComparator->areNodesEqual($field, $value->else)
            && $value->if instanceof Node\Expr\MethodCall && $value->if->var instanceof Variable
            && $value->if->var->name !== $name && $value->if->name instanceof Node\Identifier && !$value->if->args;
    }
}

// Sonar php:S1854. Sigue escrituras locales descartadas por otra asignación o por la salida de una rama.
final class RemoveDeadBranchAssignmentRector extends AbstractRector
{
    use LocalVariableSafety;
    use ProjectClassLookup;

    /** Sonar php:S1854. Se necesita la declaración de las propiedades para distinguir lecturas de accesores. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S1854. Excluye ámbitos dinámicos, alias, saltos arbitrarios y manejadores de excepciones. */
    public function refactor(Node $node): ?Node
    {
        $changed = false;
        $finder = new PhpParser\NodeFinder();
        foreach ($node->getMethods() as $method) {
            if (!$method->stmts || $method->byRef || $finder->findFirst($method, function (Node $part) use ($method) {
                return $this->usesDynamicVariables($part) || $part instanceof Node\Expr\AssignRef
                    || $part instanceof Global_ || $part instanceof Node\Stmt\Static_ || $part instanceof Goto_
                    || $part instanceof Node\Stmt\TryCatch || $part instanceof ClassLike || ($part->byRef ?? false)
                    || ($part instanceof FunctionLike && $part !== $method);
            })) {
                continue;
            }
            $reserved = self::RESERVED;
            foreach ($method->params as $param) {
                $reserved[] = $param->var->name;
            }
            $locals = $reserved;
            foreach ($finder->findInstanceOf($method, Node\Arg::class) as $argument) {
                if ($argument->value instanceof Variable) {
                    $reserved[] = $argument->value->name;
                }
            }
            $changed = $this->scanBlock($method->stmts, [], $reserved) || $changed;
            foreach ($method->stmts as $i => $statement) {
                if ($statement instanceof Switch_) {
                    $tail = array_slice($method->stmts, $i + 1);
                    $before = [...array_slice($method->stmts, 0, $i), $statement->cond];
                    $protected = $locals;
                    foreach ($finder->findInstanceOf($before, Variable::class) as $variable) {
                        $protected[] = $variable->name;
                    }
                    $changed = $this->scanCases($node, $statement, $tail, $protected) || $changed;
                }
            }
        }

        return $changed ? $node : null;
    }

    /** Sonar php:S1854. Reconoce solo escrituras directas a locales que no escapan por referencia. */
    private function localName(Node $stmt, array $reserved): ?string
    {
        if (
            !$stmt instanceof Expression || !$stmt->expr instanceof Node\Expr\Assign
            || !$stmt->expr->var instanceof Variable || !is_string($stmt->expr->var->name)
            || in_array($stmt->expr->var->name, $reserved, true)
        ) {
            return null;
        }

        return $stmt->expr->var->name;
    }

    /** Sonar php:S1854. Recorre el bloque hacia atrás. Solo una escritura incondicional garantiza el reemplazo. */
    private function scanBlock(array &$statements, array $overwritten, array $reserved): bool
    {
        $changed = false;
        $finder = new PhpParser\NodeFinder();
        foreach (array_reverse($statements, true) as $index => $statement) {
            $name = $this->localName($statement, $reserved);
            if ($name !== null) {
                $value = $statement->expr->expr;
                if (isset($overwritten[$name]) && !$statement->getComments() && !$value->getComments()) {
                    if ($value instanceof Node\Expr\MethodCall && !$value->isFirstClassCallable()) {
                        // La llamada puede validar datos, registrar información o lanzar una excepción.
                        $statement->expr = $value;
                        $changed = true;
                    } elseif (
                        count($statements) > 1 && ($value instanceof String_ || $value instanceof Int_
                            || ($value instanceof New_ && $this->isPlainConstruction($value)))
                    ) {
                        unset($statements[$index]);
                        $changed = true;
                    }
                }
                $overwritten[$name] = true;
                $reads = $value;
            } elseif ($statement instanceof If_) {
                $arms = [$statement, ...$statement->elseifs, ...($statement->else ? [$statement->else] : [])];
                foreach ($arms as $arm) {
                    $changed = $this->scanBlock($arm->stmts, $overwritten, $reserved) || $changed;
                }
                $reads = $statement;
            } else {
                // Un bucle, switch o salto puede alcanzar otra lectura sin pasar por la escritura posterior.
                if (!$statement instanceof Expression && !$statement instanceof Nop) {
                    $overwritten = [];
                }
                $reads = $statement;
            }
            if (!$overwritten) {
                continue;
            }
            foreach ($finder->findInstanceOf($reads, Variable::class) as $variable) {
                unset($overwritten[$variable->name]);
            }
        }
        if ($changed) {
            $statements = array_values($statements);
        }

        return $changed;
    }

    /** Sonar php:S1854. Trata por separado el paso a throw y las ramas con break sin lecturas posteriores. */
    private function scanCases(Class_ $class, Switch_ $switch, array $tail, array $reserved): bool
    {
        $changed = false;
        $finder = new PhpParser\NodeFinder();
        foreach ($switch->cases as $i => $case) {
            if (!$case->stmts) {
                continue;
            }
            $last = $case->stmts[array_key_last($case->stmts)];
            $next = $switch->cases[$i + 1]->stmts[0] ?? null;
            if ($last instanceof Nop && count($case->stmts) > 1) {
                $last = $case->stmts[count($case->stmts) - 2];
            }
            $name = $this->localName($last, $reserved);
            if (
                $name !== null && $next instanceof Expression && $next->expr instanceof Throw_
                && $last->expr->expr instanceof Node\Expr\MethodCall && !$last->expr->expr->isFirstClassCallable()
                && !$finder->findFirst($next, static fn (Node $v): bool => $v instanceof Variable && $v->name === $name)
            ) {
                $last->expr = $last->expr->expr;
                $changed = true;
            }
            if (!$last instanceof Break_ || $last->num || count($case->stmts) < 3) {
                continue;
            }
            $uses = [];
            foreach ($finder->findInstanceOf([...$case->stmts, ...$tail], Variable::class) as $var) {
                $uses[$var->name] = ($uses[$var->name] ?? 0) + 1;
            }
            foreach ($case->stmts as $index => $stmt) {
                $name = $this->localName($stmt, $reserved);
                if ($name === null || $uses[$name] !== 1 || $stmt->getComments()) {
                    continue;
                }
                $value = $stmt->expr->expr;
                if (
                    !$value instanceof Node\Expr\PropertyFetch || !$value->var instanceof Variable
                    || $value->var->name !== 'this' || !$value->name instanceof Node\Identifier
                    || $class->getMethod('__get') || $class->getTraitUses()
                ) {
                    continue;
                }
                $property = $class->getProperty($value->name->toString());
                if ($property && !$property->type && !$property->hooks && !$property->isStatic()) {
                    unset($case->stmts[$index]);
                    $changed = true;
                }
            }
            $case->stmts = array_values($case->stmts);
        }

        return $changed;
    }

    /** Sonar php:S1854. Solo elimina construcciones de datos con argumentos literales y sin destructor heredado. */
    private function isPlainConstruction(New_ $new): bool
    {
        if (!$new->class instanceof Node\Name || $new->isFirstClassCallable()) {
            return false;
        }
        foreach ($new->args as $arg) {
            if ($arg->name || $arg->unpack || $arg->byRef || !$arg->value instanceof String_) {
                return false;
            }
        }
        $class = $this->findClass($this->getName($new->class) ?? '');
        $ctor = $class?->getMethod('__construct');
        if (
            !$ctor || !$ctor->isPublic() || !$ctor->stmts || $class->isAbstract()
            || count($new->args) > count($ctor->params)
        ) {
            return false;
        }
        $seen = [];
        for ($parent = $class; $parent; $parent = $ancestor) {
            $id = spl_object_id($parent);
            if (isset($seen[$id]) || $parent->getTraitUses() || $parent->getMethod('__destruct')) {
                return false;
            }
            $seen[$id] = true;
            $ancestor = $parent->extends ? $this->findClass($parent->extends->toString()) : null;
            if ($parent->extends && !$ancestor) {
                return false;
            }
        }
        foreach ($ctor->params as $i => $param) {
            if (
                $param->type || $param->byRef || $param->variadic || $param->flags
                || (!isset($new->args[$i]) && !($param->default instanceof Node\Expr\ConstFetch
                    && $this->isName($param->default, 'null')))
            ) {
                return false;
            }
        }

        return $this->onlyInitializesFields($class, $ctor);
    }

    /** Sonar php:S1854. Verifica escrituras locales, inicialización de campos y setters simples del propio objeto. */
    private function onlyInitializesFields(Class_ $class, ClassMethod $method): bool
    {
        $constructor = $method->name->toLowerString() === '__construct';
        foreach ((new PhpParser\NodeFinder())->find($method->stmts, static fn (Node $n): bool => true) as $part) {
            if ($part instanceof Node\Expr\PropertyFetch) {
                if (
                    !$part->var instanceof Variable || $part->var->name !== 'this'
                    || !$part->name instanceof Node\Identifier
                ) {
                    return false;
                }
                $field = $class->getProperty($part->name->toString());
                if (!$field || $field->hooks || $field->type || $field->isStatic() || $field->isReadonly()) {
                    return false;
                }
            } elseif ($part instanceof Node\Expr\MethodCall) {
                if (
                    !$constructor || !$part->var instanceof Variable || $part->var->name !== 'this'
                    || !$part->name instanceof Node\Identifier || count($part->args) !== 1
                    || !$part->args[0] instanceof Node\Arg || $part->args[0]->name || $part->args[0]->unpack
                ) {
                    return false;
                }
                $setter = $class->getMethod($part->name->toString());
                if (
                    !$setter || $setter === $method || $setter->isStatic() || count($setter->stmts ?? []) !== 1
                    || $setter->returnType || $setter->byRef || count($setter->params) !== 1
                    || $setter->params[0]->variadic || $setter->params[0]->type || $setter->params[0]->byRef
                    || !$this->onlyInitializesFields($class, $setter)
                ) {
                    return false;
                }
            } elseif ($part instanceof Variable) {
                if (
                    !is_string($part->name) || ($part->name !== 'this' && in_array($part->name, self::RESERVED, true))
                ) {
                    return false;
                }
            } elseif (
                $part instanceof FuncCall && $this->isName($part, 'is_null') && count($part->args) === 1
                && $part->args[0] instanceof Node\Arg && !$part->args[0]->name && !$part->args[0]->unpack
            ) {
                continue;
            } elseif (
                !$part instanceof Expression && !$part instanceof If_ && !$part instanceof Node\Expr\Assign
                && !$part instanceof Node\Expr\ArrayDimFetch && !$part instanceof Node\Expr\ConstFetch
                && !$part instanceof Node\Expr\Array_ && !$part instanceof Node\Arg && !$part instanceof Node\Name
                && !$part instanceof Node\Identifier && !$part instanceof String_ && !$part instanceof Int_
            ) {
                return false;
            }
        }

        return true;
    }
}

// Sonar php:S1125. Simplifica las comparaciones de variables y llamadas con true o false mediante == o !=.
final class SimplifyLooseBooleanComparisonRector extends AbstractRector
{
    /** Sonar php:S1125. Selecciona comparaciones de igualdad y desigualdad no estrictas. */
    public function getNodeTypes(): array
    {
        return [Equal::class, Node\Expr\BinaryOp\NotEqual::class];
    }

    /** Sonar php:S1125. Sustituye la comparación con true o false por una conversión booleana o una negación. */
    public function refactor(Node $node): ?Node
    {
        foreach ([$node->left, $node->right] as $literal) {
            if (
                !$literal instanceof Node\Expr\ConstFetch || $literal->name->isRelative()
                || $literal->getComments() !== []
            ) {
                continue;
            }
            $name = strtolower($literal->name->toString());
            if (!in_array($name, ['true', 'false'], true)) {
                continue;
            }
            $value = $literal === $node->left ? $node->right : $node->left;
            // Una negación delante de una expresión compuesta puede cambiar la precedencia al imprimirla.
            if (!$value instanceof Variable && !$value instanceof Node\Expr\CallLike) {
                continue;
            }
            $negate = ($node instanceof Equal) === ($name === 'false');

            return $negate ? new Node\Expr\BooleanNot($value) : new Node\Expr\Cast\Bool_($value);
        }

        return null;
    }
}

// Sonar php:S1481. Elimina asignaciones múltiples a variables locales que nunca se leen y conserva las llamadas.
final class RemoveWriteOnlyLocalRector extends AbstractRector
{
    use LocalVariableSafety;

    /** Sonar php:S1481. Selecciona métodos y funciones para analizar lecturas y escrituras locales. */
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class];
    }

    /** Sonar php:S1481. Elimina escrituras repetidas sin lecturas y conserva las llamadas con efectos observables. */
    public function refactor(Node $node): ?Node
    {
        $protected = array_fill_keys(self::RESERVED, true);
        $writes = [];
        $targets = [];
        $unsafe = false;
        $this->traverseNodesWithCallable($node, function (Node $part) use (
            $node,
            &$protected,
            &$writes,
            &$targets,
            &$unsafe
        ) {
            if (
                $this->usesDynamicVariables($part)
                || ($part !== $node && ($part instanceof FunctionLike || $part instanceof ClassLike))
            ) {
                $unsafe = true;

                return NodeVisitor::STOP_TRAVERSAL;
            }
            // Evitar que el único efecto de una rama desaparezca y deje un bloque vacío.
            if ($part !== $node && isset($part->stmts) && count($part->stmts) === 1) {
                $only = $part->stmts[array_key_first($part->stmts)];
                if (
                    $only instanceof Expression && $only->expr instanceof Node\Expr\Assign
                    && $only->expr->var instanceof Variable && is_string($only->expr->var->name)
                    && !$only->expr->expr instanceof Node\Expr\MethodCall
                ) {
                    $protected[$only->expr->var->name] = true;
                }
            }
            if ($part instanceof Expression && $part->expr instanceof Node\Expr\Assign) {
                $assign = $part->expr;
                if ($assign->var instanceof Variable && is_string($assign->var->name)) {
                    $writes[$assign->var->name][] = $part;
                    $targets[spl_object_id($assign->var)] = true;
                }
            }
            // Cualquier otra aparición protege también parámetros, globales, referencias y lecturas anteriores.
            if ($part instanceof Variable && !isset($targets[spl_object_id($part)])) {
                $protected[$part->name] = true;
            }

            return null;
        });
        if ($unsafe) {
            return null;
        }

        $remove = [];
        foreach (array_diff_key($writes, $protected) as $assignments) {
            if (count($assignments) < 2) {
                continue;
            }
            foreach ($assignments as $statement) {
                $value = $statement->expr->expr;
                if (!$value instanceof String_ && !$value instanceof Int_ && !$this->isScalarCall($value, $writes)) {
                    continue 2;
                }
            }
            foreach ($assignments as $statement) {
                $remove[spl_object_id($statement)] = true;
            }
        }
        if ($remove === []) {
            return null;
        }

        $this->traverseNodesWithCallable($node, static function (Node $part) use ($remove) {
            if (!isset($remove[spl_object_id($part)])) {
                return null;
            }
            // Mantener la llamada dentro de su rama, incluidos sus posibles efectos y excepciones.
            if ($part->expr->expr instanceof Node\Expr\MethodCall) {
                $part->expr = $part->expr->expr;

                return $part;
            }

            return NodeVisitor::REMOVE_NODE;
        });

        return $node;
    }

    /** Sonar php:S1481. Confirma que descartar el resultado de una llamada no adelanta la destrucción de un objeto. */
    private function isScalarCall(Node\Expr $value, array $writes): bool
    {
        // Descartar antes de tiempo un objeto podría adelantar su destructor.
        if (!$value instanceof Node\Expr\MethodCall || $value->isFirstClassCallable()) {
            return false;
        }
        if ($this->getType($value)->isScalar()->yes()) {
            return true;
        }

        // igep está excluido del análisis. ConfigFramework::getLanguage() devuelve un string.
        if (
            !$this->isName($value->name, 'getLanguage') || $value->args !== []
            || !$value->var instanceof Variable || !is_string($value->var->name)
        ) {
            return false;
        }
        $receivers = $writes[$value->var->name] ?? [];
        if (count($receivers) !== 1) {
            return false;
        }
        $factory = $receivers[0]->expr->expr;

        return $factory instanceof Node\Expr\StaticCall
            && $this->isName($factory->class, 'ConfigFramework') && $this->isName($factory->name, 'getConfig');
    }
}

// Sonar php:S1185. Elimina delegaciones directas cuya firma pública coincide con la del padre.
final class RemoveParentDelegationRector extends AbstractRector
{
    use ProjectClassLookup;

    /** Sonar php:S1185. Selecciona clases que pueden sobrescribir métodos heredados. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S1185. Retira la delegación solo si puede verificar la firma en la declaración del padre directo. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->extends || $node->isAnonymous() || $node->getTraitUses()
            || $this->isTestFile($this->file->getFilePath())) {
            return null;
        }

        $changed = false;
        foreach ($node->stmts as $index => $method) {
            if (!$method instanceof ClassMethod || !$this->onlyDelegates($method)) {
                continue;
            }

            $parent = $this->findClass($this->getName($node->extends) ?? '');
            $inherited = $parent?->getMethod($method->name->toString());
            if (!$inherited || !$this->sameSignature($method, $inherited)) {
                continue;
            }

            unset($node->stmts[$index]);
            $changed = true;
        }

        if (!$changed) {
            return null;
        }
        $node->stmts = array_values($node->stmts);

        return $node;
    }

    /**
     * Sonar php:S1185. Exige una única llamada al mismo método del padre con todos los argumentos en el orden original.
     */
    private function onlyDelegates(ClassMethod $method): bool
    {
        if ($method->flags !== Modifiers::PUBLIC || $method->byRef || $method->attrGroups
            || $method->returnType || $method->getComments() || str_starts_with($method->name->toString(), '__')
            || count($method->stmts ?? []) !== 1 || !$method->stmts[0] instanceof Return_) {
            return false;
        }

        $call = $method->stmts[0]->expr;
        if (!$call instanceof Node\Expr\StaticCall || !$call->class instanceof Node\Name
            || !$this->isName($call->class, 'parent') || !$call->name instanceof Node\Identifier
            || $call->name->toString() !== $method->name->toString() || $call->isFirstClassCallable()
            || count($call->args) !== count($method->params)) {
            return false;
        }

        foreach ($method->params as $index => $param) {
            $arg = $call->args[$index];
            if ($param->byRef || $param->variadic || $param->type || $param->default || $param->attrGroups
                || $arg->name || $arg->unpack || $arg->byRef || !$arg->value instanceof Variable
                || $arg->value->name !== $param->var->name) {
                return false;
            }
        }

        return !(new PhpParser\NodeFinder())->findFirst(
            $method,
            static fn (Node $part): bool => $part->getComments() !== []
        );
    }

    /** Sonar php:S1185. Verifica los nombres de los parámetros y si el padre observa argumentos adicionales. */
    private function sameSignature(ClassMethod $method, ClassMethod $parent): bool
    {
        if ($parent->flags !== Modifiers::PUBLIC || $parent->byRef || $parent->attrGroups
            || $parent->returnType || $parent->stmts === null || $parent->getDocComment()
            || $parent->name->toString() !== $method->name->toString()
            || !$this->nodeComparator->areNodesEqual($method->params, $parent->params)) {
            return false;
        }

        // Una delegación explícita filtra los argumentos extra que el padre recibiría al heredar el método.
        return !(new PhpParser\NodeFinder())->findFirst(
            $parent->stmts,
            static fn (Node $part): bool => $part instanceof FuncCall && $part->name instanceof Node\Name
                && in_array(strtolower($part->name->getLast()), [
                    'func_get_arg', 'func_get_args', 'func_num_args', 'debug_backtrace', 'debug_print_backtrace',
                ], true)
        );
    }
}

// Sonar php:S1301. Convierte un switch con un case y un default en un if y conserva el flujo entre ramas.
final class SingleCaseSwitchToIfElseRector extends AbstractRector
{
    /** Sonar php:S1301, php:S108. Selecciona sentencias switch para revisar sus ramas. */
    public function getNodeTypes(): array
    {
        return [Switch_::class];
    }

    /**
     * Sonar php:S1301, php:S108. Convierte un case y un default en un condicional sin alterar la comparación ni el
     * flujo entre ramas.
     *
     * @return Node[]|null
     */
    public function refactor(Node $node): ?array
    {
        if (!$node instanceof Switch_) {
            return null;
        }

        // Necesitamos exactamente 2 cases: 1 case + 1 default
        if (count($node->cases) !== 2) {
            return null;
        }

        [$case, $default] = $node->cases;

        // El primero debe ser case, el segundo default
        if ($case->cond === null || $default->cond !== null) {
            return null;
        }

        // Sólo se elimina el break que sale de este switch, nunca break 2 o superior.
        $caseStmts = $case->stmts;
        $defaultStmts = $default->stmts;
        $lastCaseStmt = end($caseStmts);
        $caseBreak = $this->removeFinalBreak($caseStmts);
        $this->removeFinalBreak($defaultStmts);

        // Sonar php:S108. Evita crear un if vacío al retirar el único break del case.
        if ($caseStmts === [] || $this->hasControlFlowJump($caseStmts) || $this->hasControlFlowJump($defaultStmts)) {
            return null;
        }

        // switch utiliza comparación no estricta.
        $condition = new Equal($node->cond, $case->cond);

        // Crear IF
        $if = new If_($condition, [
            'stmts' => $caseStmts,
        ], [
            'comments' => array_merge($node->getComments(), $case->getComments()),
        ]);

        if (!$caseBreak && !$this->isTerminating($lastCaseStmt)) {
            // Sin break, default también se ejecuta después de un case coincidente.
            if ($default->getComments() !== []) {
                array_unshift($defaultStmts, new Nop(['comments' => $default->getComments()]));
            }

            return array_merge([$if], $defaultStmts);
        }

        // Sonar php:S108. Omite el else vacío si no hay comentarios que conservar.
        if ($defaultStmts !== [] || $default->getComments() !== []) {
            $if->else = new Else_($defaultStmts, ['comments' => $default->getComments()]);
        }

        return [$if];
    }

    /** Sonar php:S1301. Retira solo el break que sale del switch actual y conserva sus comentarios. */
    private function removeFinalBreak(array &$statements): bool
    {
        $last = end($statements);
        if (
            !$last instanceof Break_
            || ($last->num !== null && (!$last->num instanceof Int_ || $last->num->value !== 1))
        ) {
            return false;
        }

        array_pop($statements);
        if ($last->getComments() !== []) {
            $statements[] = new Nop(['comments' => $last->getComments()]);
        }

        return true;
    }

    /** Sonar php:S1301. Detecta saltos que podrían cambiar de destino al eliminar el switch. */
    private function hasControlFlowJump(array $statements): bool
    {
        $hasJump = false;
        $this->traverseNodesWithCallable($statements, function (Node $node) use (&$hasJump) {
            if ($node instanceof FunctionLike || $node instanceof ClassLike) {
                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            if ($node instanceof Break_ || $node instanceof Continue_ || $node instanceof Goto_ || $node instanceof Label) {
                $hasJump = true;
            }

            return null;
        });

        return $hasJump;
    }

    /** Sonar php:S1301. Comprueba si la rama acaba en return, throw o exit antes de alcanzar el default. */
    private function isTerminating($statement): bool
    {
        return $statement instanceof Return_
            || ($statement instanceof Expression
                && ($statement->expr instanceof Throw_ || $statement->expr instanceof Exit_));
    }
}

// Sonar php:S131. Añade un default con un break comentado a los switch que carecen de él.
final class AddMissingSwitchDefaultRector extends AbstractRector
{
    /** Sonar php:S131. Selecciona sentencias switch para comprobar si tienen una rama default. */
    public function getNodeTypes(): array
    {
        return [Switch_::class];
    }

    /** Sonar php:S131. Añade un default con un break comentado cuando falta esa rama. */
    public function refactor(Node $node): ?Node
    {
        foreach ($node->cases as $case) {
            if ($case->cond === null) {
                return null;
            }
        }

        $node->cases[] = new Case_(null, [
            new Break_(null, ['comments' => [new Comment('// Los demás valores no requieren ninguna acción.')]]),
        ]);

        return $node;
    }
}

// Sonar php:S4524. Adelanta default cuando comparte el primer bloque con etiquetas vacías.
final class MoveLeadingSharedDefaultRector extends AbstractRector
{
    /** Sonar php:S4524. Selecciona switch para localizar un default compartido con etiquetas iniciales vacías. */
    public function getNodeTypes(): array
    {
        return [Switch_::class];
    }

    /** Sonar php:S4524. Adelanta default conservando el bloque compartido y el flujo entre etiquetas. */
    public function refactor(Node $node): ?Node
    {
        foreach ($node->cases as $index => $case) {
            if ($case->cond === null) {
                if ($index === 0 || $index === count($node->cases) - 1) {
                    return null;
                }
                // Mantener las sentencias en el mismo grupo de etiquetas, sin alterar los saltos.
                $node->cases[$index - 1]->stmts = $case->stmts;
                $case->stmts = [];
                array_splice($node->cases, $index, 1);
                array_unshift($node->cases, $case);

                return $node;
            }
            if ($case->stmts !== []) {
                return null;
            }
        }

        return null;
    }
}

// Sonar php:S1488. Evita return_assignment cuando el temporal puede ser observable desde otro ámbito.
final class ReturnLocalExpressionRector extends AbstractRector
{
    use LocalVariableSafety;

    /** Sonar php:S1488. Inspecciona la función entera para descartar referencias y lecturas indirectas. */
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class];
    }

    /** Sonar php:S1488, php:S1481 y php:S1854. Devuelve la expresión sin dejar arrays iniciales sin uso. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->stmts || $node->byRef) {
            return null;
        }
        $finder = new PhpParser\NodeFinder();
        if ($finder->findFirst($node, function (Node $part) use ($node): bool {
            return $this->usesDynamicVariables($part) || $part instanceof Node\Expr\AssignRef
                || $part instanceof Global_ || $part instanceof Node\Stmt\Static_ || $part instanceof Node\Stmt\Finally_
                || ($part instanceof FunctionLike && $part !== $node) || ($part->byRef ?? false);
        })) {
            return null;
        }
        $reserved = self::RESERVED;
        foreach ($node->params as $param) {
            $reserved[] = $param->var->name;
        }
        $changed = false;
        // Sonar php:S1488. Un argumento puede quedar vinculado por referencia en la función llamada.
        foreach ($finder->findInstanceOf($node, Node\Arg::class) as $argument) {
            if ($argument->value instanceof Variable) {
                $reserved[] = $argument->value->name;
            }
        }
        $this->traverseNodesWithCallable($node, function (Node $block) use ($node, $finder, $reserved, &$changed) {
            if (!isset($block->stmts) || count($block->stmts) < 2) {
                return null;
            }
            $stmts = array_values($block->stmts);
            foreach ($stmts as $i => $return) {
                $previous = $stmts[$i - 1] ?? null;
                if (
                    !$return instanceof Return_ || !$return->expr instanceof Variable || $return->getComments()
                    || !$previous instanceof Expression || !$previous->expr instanceof Node\Expr\Assign
                    || !$previous->expr->var instanceof Variable || $previous->getDocComment()
                ) {
                    continue;
                }
                $name = $return->expr->name;
                if ($previous->expr->var->name !== $name || in_array($name, $reserved, true)) {
                    continue;
                }
                // Sonar php:S1481 y php:S1854. Quitar el array inicial solo si estas son sus únicas tres apariciones.
                $first = $stmts[0] ?? null;
                if (
                    $block === $node && $i > 1 && $first instanceof Expression && !$first->getComments()
                    && $first->expr instanceof Node\Expr\Assign && $first->expr->var instanceof Variable
                    && $first->expr->var->name === $name && $first->expr->expr instanceof Node\Expr\Array_
                    && !$first->expr->expr->items
                    && count($finder->find($node, static fn (Node $part): bool =>
                        $part instanceof Variable && $part->name === $name)) === 3
                ) {
                    unset($stmts[0]);
                }
                $stmts[$i - 1] = new Return_($previous->expr->expr, ['comments' => $previous->getComments()]);
                unset($stmts[$i]);
                $changed = true;
            }
            $block->stmts = array_values($stmts);

            return null;
        });

        return $changed ? $node : null;
    }
}

// Sonar php:S1871. Agrupa ramas consecutivas con el mismo cuerpo mediante cortocircuito.
final class MergeAdjacentBranchesRector extends AbstractRector
{
    /** Sonar php:S1871. Examina la cadena if/elseif completa sin cambiar el else. */
    public function getNodeTypes(): array
    {
        return [If_::class];
    }

    /** Sonar php:S1871. Conserva el orden de las condiciones y descarta cuerpos con estado propio o comentarios. */
    public function refactor(Node $node): ?Node
    {
        $previous = $node;
        $changed = false;
        foreach ($node->elseifs as $index => $branch) {
            if (
                !$branch->stmts || !$this->nodeComparator->areNodesEqual($previous->stmts, $branch->stmts)
                || (new PhpParser\NodeFinder())->findFirst($branch, static fn (Node $part): bool =>
                    $part->getComments() || $part instanceof FunctionLike || $part instanceof ClassLike
                    || $part instanceof Node\Stmt\Static_ || $part instanceof Node\Scalar\MagicConst\Line
                    || $part instanceof Label || $part instanceof Goto_ || $part instanceof Node\Expr\Yield_
                    || $part instanceof Node\Expr\YieldFrom)
            ) {
                $previous = $branch;
                continue;
            }
            $previous->cond = new Node\Expr\BinaryOp\BooleanOr($previous->cond, $branch->cond);
            unset($node->elseifs[$index]);
            $changed = true;
        }
        $node->elseifs = array_values($node->elseifs);

        return $changed ? $node : null;
    }
}

// Sonar php:S3801 y php:S3626. Distingue las funciones que devuelven un valor de las que terminan sin resultado.
final class NormalizeLocalReturnsRector extends AbstractRector
{
    /** Sonar php:S3801 y php:S3626. Procesa cada ámbito de función por separado. */
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class, Closure::class];
    }

    /** Sonar php:S3801, php:S3626 y php:S1186. Explicita null o retira el retorno final sin vaciar la función. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->stmts || $node->byRef) {
            return null;
        }
        $bare = [];
        $hasValue = $generator = false;
        $this->traverseNodesWithCallable($node->stmts, static function (Node $part) use (
            &$bare,
            &$hasValue,
            &$generator
        ) {
            if ($part instanceof FunctionLike || $part instanceof ClassLike) {
                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }
            if ($part instanceof Node\Expr\Yield_ || $part instanceof Node\Expr\YieldFrom) {
                $generator = true;
            }
            if ($part instanceof Return_) {
                if ($part->expr === null) {
                    $bare[] = $part;
                } else {
                    $hasValue = true;
                }
            }

            return null;
        });
        if (!$bare || $generator) {
            return null;
        }
        if ($hasValue && $node->returnType === null) {
            foreach ($bare as $return) {
                $return->expr = new Node\Expr\ConstFetch(new Node\Name('null'));
            }

            return $node;
        }

        $last = $node->stmts[array_key_last($node->stmts)];
        if ($hasValue || !$last instanceof Return_ || $last->getComments() || count($node->stmts) < 2) {
            return null;
        }
        array_pop($node->stmts);

        return $node;
    }
}

// Sonar php:S3626 y php:S1186. Conserva la API de clases de respaldo declaradas si falta la implementación.
final class DocumentFallbackMethodRector extends AbstractRector
{
    /** Sonar php:S3626 y php:S1186. Busca una declaración condicional protegida por class_exists. */
    public function getNodeTypes(): array
    {
        return [If_::class];
    }

    /** Sonar php:S3626 y php:S1186. Sustituye el único return por la razón de conservar el método público. */
    public function refactor(Node $node): ?Node
    {
        if (!$node->cond instanceof Node\Expr\BooleanNot) {
            return null;
        }
        $test = $node->cond->expr;
        if (
            !$test instanceof FuncCall || !$this->isName($test, 'class_exists')
            || !(($test->args[0]->value ?? null) instanceof String_)
        ) {
            return null;
        }
        $changed = false;
        foreach ($node->stmts as $class) {
            if (
                !$class instanceof Class_ || !$class->name
                || strcasecmp(ltrim($test->args[0]->value->value, '\\'), (string) $this->getName($class)) !== 0
            ) {
                continue;
            }
            foreach ($class->getMethods() as $method) {
                if (
                    !$method->isPublic() || $method->byRef || count($method->stmts ?? []) !== 1
                    || !$method->stmts[0] instanceof Return_ || $method->stmts[0]->expr !== null
                    || $method->stmts[0]->getComments()
                ) {
                    continue;
                }
                $method->stmts = [new Nop(['comments' => [
                    new Comment('// Conserva la API sin ejecutar acciones cuando falta la implementación original.'),
                ]])];
                $changed = true;
            }
        }

        return $changed ? $node : null;
    }
}

// Sonar php:S3626. Un continue simple al final de la última rama del bucle ya es implícito.
final class RemoveTrailingContinueRector extends AbstractRector
{
    /** Sonar php:S3626. Selecciona solo bucles y evita confundir switch con un bucle. */
    public function getNodeTypes(): array
    {
        return [Node\Stmt\Foreach_::class, Node\Stmt\For_::class, Node\Stmt\While_::class, Node\Stmt\Do_::class];
    }

    /** Sonar php:S3626. Sigue únicamente ramas terminales y conserva saltos de varios niveles y bloques vacíos. */
    public function refactor(Node $node): ?Node
    {
        $changed = false;
        $blocks = [$node];
        while ($blocks) {
            $block = array_pop($blocks);
            if (!$block->stmts) {
                continue;
            }
            $last = $block->stmts[array_key_last($block->stmts)];
            if ($last instanceof If_) {
                $blocks[] = $last;
                array_push($blocks, ...$last->elseifs);
                if ($last->else) {
                    $blocks[] = $last->else;
                }
            } elseif (
                $last instanceof Continue_ && $last->num === null && !$last->getComments()
                && count($block->stmts) > 1
            ) {
                array_pop($block->stmts);
                $changed = true;
            }
        }

        return $changed ? $node : null;
    }
}

// Sonar php:S1186. Explica los constructores vacíos sin eliminar firmas ni puntos de extensión.
final class DocumentEmptyConstructorRector extends AbstractRector
{
    /** Sonar php:S1186. Selecciona clases para comprobar la visibilidad y la inicialización de sus constructores. */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /** Sonar php:S1186. Explica constructores vacíos cuyo propósito puede deducirse sin modificar su firma. */
    public function refactor(Node $node): ?Node
    {
        $constructor = $node->getMethod('__construct');
        if (
            $constructor === null || $constructor->stmts !== [] || $constructor->params !== []
            || $constructor->attrGroups
        ) {
            return null;
        }

        if ($constructor->isPrivate()) {
            $reason = '// Impide instanciar la clase desde el exterior.';
        } else {
            if (!$constructor->isPublic() || $node->extends || $node->implements || $node->getTraitUses()) {
                return null;
            }
            $properties = [];
            foreach ($node->getProperties() as $property) {
                if (!$property->isStatic()) {
                    $properties = array_merge($properties, $property->props);
                }
            }
            foreach ($properties as $property) {
                if ($property->default === null) {
                    return null;
                }
            }
            $reason = $properties === []
                ? '// No hay propiedades de instancia que inicializar; se conserva la firma del constructor.'
                : '// Las propiedades ya tienen valores iniciales; se conserva la firma del constructor.';
        }
        $constructor->stmts[] = new Nop(['comments' => [new Comment($reason)]]);

        return $node;
    }
}

// Sonar php:S1192. Extrae literales repetidos a constantes de clase o globales según su ámbito.
final class ExtractRepeatedStringRector extends AbstractRector
{
    // Sonar php:S1192. Ajustar ambos límites si el perfil usa otros umbrales.
    private const MIN_OCCURRENCES = 4;

    private const MIN_LENGTH = 5;

    /** Sonar php:S1192. Selecciona clases y ámbitos globales mediante FileNode y Namespace_. */
    public function getNodeTypes(): array
    {
        return [Class_::class, FileNode::class, Node\Stmt\Namespace_::class];
    }

    /** Sonar php:S1192. Reutiliza o crea constantes para los literales que alcanzan ambos umbrales. */
    public function refactor(Node $node): ?Node
    {
        // Sonar php:S1192. Cada namespace se procesa en su propio nodo, sin repetir el ámbito del archivo.
        if ($node instanceof FileNode && $node->isNamespaced()) {
            return null;
        }
        if (!$node instanceof Class_) {
            return $this->refactorGlobal($node);
        }
        if ($node->isAnonymous()) {
            return null;
        }

        $counts = [];
        $this->visitStrings($node, static function (String_ $string) use (&$counts): void {
            $value = $string->value;
            if (
                preg_match('/^[\p{L}\p{N}_.-]+$/uD', $value)
                || preg_match('/^#[a-zA-Z0-9_]+$/D', $value)
                || preg_match('/^(?:min|max|size|between|email|regex|unique|exists|in):/i', $value)
                || preg_match_all('/./us', $value) < self::MIN_LENGTH
            ) {
                return;
            }

            $counts[$value] = ($counts[$value] ?? 0) + 1;
        });
        $counts = array_filter($counts, static function (int $count): bool {
            return $count >= self::MIN_OCCURRENCES;
        });
        if ($counts === []) {
            return null;
        }

        $reflection = ScopeFetcher::fetch($node)->getClassReflection();
        $used = [];
        $names = [];
        foreach ($node->getConstants() as $declaration) {
            foreach ($declaration->consts as $constant) {
                $name = $constant->name->toString();
                $used[$name] = true;
                if ($constant->value instanceof String_ && isset($counts[$constant->value->value])) {
                    $names[$constant->value->value] = $name;
                }
            }
        }

        $constants = [];
        foreach (array_keys($counts) as $value) {
            if (isset($names[$value])) {
                continue;
            }

            $base = $this->constantName($value);
            $name = $base;
            $suffix = 2;
            while (isset($used[$name]) || ($reflection !== null && $reflection->hasConstant($name))) {
                $name = $base . '_' . $suffix++;
            }

            $used[$name] = true;
            $names[$value] = $name;
            $declaration = new ClassConst([new Node\Const_($name, new String_($value))], Modifiers::PRIVATE);
            $constants[] = $declaration;
            $constants[] = new Nop();
        }

        $this->visitStrings($node, static function (String_ $string) use ($names): ?Node {
            if (!isset($names[$string->value])) {
                return null;
            }

            return new Node\Expr\ClassConstFetch(
                new Node\Name('self'),
                $names[$string->value],
                ['comments' => $string->getComments()]
            );
        });
        $node->stmts = array_merge($constants, $node->stmts);

        return $node;
    }

    /** Sonar php:S1192. Comparte literales globales mediante constantes protegidas frente a inclusiones repetidas. */
    private function refactorGlobal(Node $node): ?Node
    {
        $counts = [];
        $this->visitGlobalStrings($node, static function (String_ $string) use (&$counts): void {
            $value = $string->value;
            if (
                preg_match('/^[\p{L}\p{N}_.-]+$/uD', $value)
                || preg_match('/^#[a-zA-Z0-9_]+$/D', $value)
                || preg_match('/^(?:min|max|size|between|email|regex|unique|exists|in):/i', $value)
                || preg_match_all('/./us', $value) < self::MIN_LENGTH
            ) {
                return;
            }
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        });
        $counts = array_filter($counts, static fn (int $count): bool => $count >= self::MIN_OCCURRENCES);
        if ($counts === []) {
            return null;
        }

        $namespace = $node instanceof Node\Stmt\Namespace_ && $node->name !== null
            ? $node->name->toString() . '\\' : '';
        $names = [];
        $declarations = [];
        foreach (array_keys($counts) as $value) {
            // El sufijo depende del valor, nunca del nombre ni de la ubicación de la aplicación.
            $name = $namespace . substr($this->constantName($value), 0, 24)
                . '_' . strtoupper(substr(hash('sha256', $value), 0, 12));
            $names[$value] = $name;
            $defined = new FuncCall(new FullyQualified('defined'), [new Node\Arg(new String_($name))]);
            $define = new FuncCall(new FullyQualified('define'), [
                new Node\Arg(new String_($name)), new Node\Arg(new String_($value)),
            ]);
            $declarations[] = new If_(new Node\Expr\BooleanNot($defined), ['stmts' => [new Expression($define)]]);
        }
        $this->visitGlobalStrings($node, static function (String_ $string) use ($names): ?Node {
            return isset($names[$string->value])
                ? new Node\Expr\ConstFetch(new FullyQualified($names[$string->value]), [
                    'comments' => $string->getComments(),
                ]) : null;
        });

        // strict_types debe seguir siendo la primera sentencia; conservar también las importaciones.
        $position = 0;
        foreach ($node->stmts as $statement) {
            if (
                !$statement instanceof Node\Stmt\Declare_ && !$statement instanceof Node\Stmt\Use_
                && !$statement instanceof Node\Stmt\GroupUse && !$statement instanceof Nop
            ) {
                break;
            }
            ++$position;
        }
        array_splice($node->stmts, $position, 0, $declarations);

        return $node;
    }

    /** Sonar php:S1192. Visita literales globales sin entrar en clases, funciones ni declaraciones de constantes. */
    private function visitGlobalStrings(Node $scope, callable $visit): void
    {
        $this->traverseNodesWithCallable($scope->stmts, static function (Node $child) use ($visit) {
            if (
                $child instanceof ClassLike || $child instanceof FunctionLike
                || $child instanceof Node\Stmt\Namespace_ || $child instanceof Node\Stmt\Const_
                || $child instanceof Node\Stmt\Declare_ || $child instanceof Node\Scalar\InterpolatedString
                || ($child instanceof FuncCall && $child->name instanceof Node\Name
                    && in_array(strtolower($child->name->toString()), ['define', 'defined'], true))
            ) {
                return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            return $child instanceof String_ ? $visit($child) : null;
        });
    }

    /** Sonar php:S1192. Visita literales de los métodos sin entrar en otros ámbitos ni en cadenas interpoladas. */
    private function visitStrings(Class_ $class, callable $visit): void
    {
        foreach ($class->getMethods() as $method) {
            $this->traverseNodesWithCallable($method->stmts ?? [], static function (Node $child) use ($visit) {
                // No trasladar referencias a self a otro ámbito ni alterar cadenas interpoladas.
                if (
                    $child instanceof ClassLike || $child instanceof FunctionLike
                    || $child instanceof Node\Scalar\InterpolatedString
                ) {
                    return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
                }

                return $child instanceof String_ ? $visit($child) : null;
            });
        }
    }

    /** Sonar php:S1192. Propone un nombre de constante a partir de la vista, el operador SQL o el texto del literal. */
    private function constantName(string $value): string
    {
        if (preg_match('~/p_([a-zA-Z0-9_]+)\.php(?:&panel=([a-zA-Z0-9_]+))?$~D', $value, $match)) {
            $view = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $match[1]);

            return isset($match[2]) ? strtoupper($view . '_' . $match[2]) : 'VISTA_' . strtoupper($view);
        }

        if (in_array($value, [' AND ', ' OR '], true)) {
            return 'SQL_' . trim($value);
        }

        $words = trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $value), '_');

        return 'LITERAL_' . ($words === '' ? 'TEXTO' : strtoupper(substr($words, 0, 48)));
    }
}

// Sonar php:S112. Sustituye excepciones genéricas cuando la condición o el mensaje permiten inferir el tipo.
final class ContextualExceptionRector extends AbstractRector
{
    use ProjectClassLookup;

    /** Sonar php:S112. Selecciona métodos y funciones para identificar el contexto de cada excepción. */
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class];
    }

    /**
     * Sonar php:S112. Identifica los parámetros y el posible selector de acciones antes de analizar las excepciones.
     */
    public function refactor(Node $node): ?Node
    {
        $parameters = [];
        foreach ($node->getParams() as $parameter) {
            $parameters[] = $parameter->var->name;
        }

        $isDispatcher = $node instanceof ClassMethod && strcasecmp($node->name->toString(), 'accionesParticulares') === 0;
        $action = $isDispatcher ? ($parameters[0] ?? null) : null;

        return $this->classifyStatements($node->stmts ?? [], $parameters, $action) ? $node : null;
    }

    /** Sonar php:S112. Recorre las ramas y conserva el contexto de validación mientras siga siendo aplicable. */
    private function classifyStatements(
        array $statements,
        array $parameters,
        ?string $action,
        ?string $guard = null
    ): bool {
        $changed = false;
        $previous = null;
        foreach ($statements as $index => $statement) {
            if ($statement instanceof Node\Stmt\TryCatch) {
                // Una captura específica anterior a Exception podría interceptar el nuevo subtipo.
                if ($this->hasGeneralHandlerFirst($statement)) {
                    $changed = $this->classifyStatements($statement->stmts, $parameters, $action) || $changed;
                }
            } elseif ($statement instanceof Expression && $statement->expr instanceof Node\Expr\Assign) {
                $target = $statement->expr->var;
                if ($target instanceof Variable && is_string($target->name)) {
                    // Tras reasignar un parámetro ya no sabemos si se valida la entrada original.
                    $parameters = array_diff($parameters, [$target->name]);
                    if ($target->name === $action) {
                        $action = null;
                    }
                }
            } elseif ($statement instanceof If_) {
                foreach (array_merge([$statement], $statement->elseifs) as $branch) {
                    $before = $branch === $statement ? $previous : null;
                    $type = $this->runtimeGuard($branch, $before)
                        ?? $this->guardType($branch->cond, $parameters, $before);
                    $changed = $this->classifyStatements($branch->stmts, $parameters, $action, $type) || $changed;
                }

                if ($statement->else !== null) {
                    $changed = $this->classifyStatements($statement->else->stmts, $parameters, $action) || $changed;
                }
            } elseif (
                $action !== null && $statement instanceof Switch_
                && $statement->cond instanceof Variable && $statement->cond->name === $action
            ) {
                $canFallThrough = false;
                foreach ($statement->cases as $case) {
                    $type = $case->cond === null && !$canFallThrough && count($statement->cases) > 1
                        && count($case->stmts) === 1 ? InvalidArgumentException::class : null;
                    $changed = $this->classifyStatements($case->stmts, $parameters, $action, $type) || $changed;

                    $last = $case->stmts[array_key_last($case->stmts)] ?? null;
                    $canFallThrough = !$last instanceof Break_ && !$last instanceof Return_
                        && !($last instanceof Expression && $last->expr instanceof Throw_);
                }
            } elseif ($statement instanceof Expression && $statement->expr instanceof Throw_) {
                // El tipo de la condición solo corresponde al lanzamiento final de su propia rama.
                $type = $index === array_key_last($statements) ? $guard : null;
                $changed = $this->replaceThrow($statement->expr, $type, $action) || $changed;
            }

            $previous = $statement;
        }

        return $changed;
    }

    /** Sonar php:S112. Comprueba si una captura específica podría alterar el tratamiento de la nueva excepción. */
    private function hasGeneralHandlerFirst(Node\Stmt\TryCatch $try): bool
    {
        if ($try->catches === []) {
            return true;
        }

        foreach ($try->catches[0]->types as $type) {
            if ($this->isNames($type, [Exception::class, Throwable::class])) {
                return true;
            }
        }

        return false;
    }

    /** Sonar php:S112. Especializa fallos de ejecución conservando la jerarquía de RuntimeException. */
    private function runtimeGuard(If_|Node\Stmt\ElseIf_ $branch, ?Node $previous): ?string
    {
        $statement = $branch->stmts[0] ?? null;
        if (
            count($branch->stmts) !== 1 || !$statement instanceof Expression || !$statement->expr instanceof Throw_
            || !$statement->expr->expr instanceof New_ || !$statement->expr->expr->class instanceof Node\Name
            || !$this->isName($statement->expr->expr->class, RuntimeException::class)
        ) {
            return null;
        }
        $condition = $branch->cond;
        $type = null;
        if ($condition instanceof Node\Expr\BinaryOp\BooleanOr) {
            $left = $condition->left;
            $right = $condition->right;
            if (
                $left instanceof Node\Expr\BooleanNot && $left->expr instanceof Node\Expr\Isset_
                && count($left->expr->vars) === 1 && $left->expr->vars[0] instanceof Node\Expr\ArrayDimFetch
                && $this->isNegativeArrayTest($right, $left->expr->vars[0])
            ) {
                $type = OutOfBoundsException::class;
            } elseif (
                $previous instanceof Expression && $previous->expr instanceof Node\Expr\Assign
                && $previous->expr->expr instanceof Node\Expr\CallLike
                && $previous->expr->var instanceof Variable
                && $this->rejectsResult($left, $right, $previous->expr->var)
            ) {
                $type = UnexpectedValueException::class;
            }
        }
        if ($condition instanceof Node\Expr\BooleanNot) {
            $test = $condition->expr;
            if ($test instanceof Node\Expr\Isset_ && count($test->vars) > 1) {
                foreach ($test->vars as $field) {
                    if (!$field instanceof Node\Expr\ArrayDimFetch) {
                        return null;
                    }
                }
                $type = OutOfBoundsException::class;
            } elseif (
                $test instanceof FuncCall && $this->isNames($test, ['class_exists', 'interface_exists', 'is_callable'])
                && count($test->args) === 1 && $test->args[0] instanceof Node\Arg
                && ($test->args[0]->value instanceof Variable || $test->args[0]->value instanceof Node\Expr\Array_)
            ) {
                $type = UnexpectedValueException::class;
            } elseif ($test instanceof Node\Expr\MethodCall && $this->isPatternValidator($test)) {
                $type = UnexpectedValueException::class;
            }
        }
        if ($this->checksEmptyStrings($condition)) {
            $type = UnexpectedValueException::class;
        }
        // Una captura más específica en otro método del mismo fichero podría cambiar la respuesta al llamador.
        if ($type && preg_match('~\bcatch\s*\([^)]*\b' . $type . '\b~i', $this->file->getFileContent())) {
            return null;
        }

        return $type;
    }

    /** Sonar php:S112. Reconoce resultados vacíos o códigos negativos rechazados junto con un valor falso. */
    private function rejectsResult(Node\Expr $left, Node\Expr $right, Variable $result): bool
    {
        if ($right instanceof Node\Expr\BinaryOp\Identical) {
            return $right->right instanceof Node\Expr\Array_ && !$right->right->items
                && $this->nodeComparator->areNodesEqual($result, $right->left)
                && $this->isNegativeArrayTest($left, $result);
        }

        return ($left instanceof Equal || $left instanceof Node\Expr\BinaryOp\Identical)
            && $left->right instanceof Node\Expr\UnaryMinus && $left->right->expr instanceof Int_
            && $left->right->expr->value > 0 && $right instanceof Node\Expr\BooleanNot
            && $this->nodeComparator->areNodesEqual($left->left, $result)
            && $this->nodeComparator->areNodesEqual($right->expr, $result);
    }

    /** Sonar php:S112. Comprueba que ambas partes de la disyunción validan exactamente el mismo valor. */
    private function isNegativeArrayTest(Node\Expr $condition, Node\Expr $expected): bool
    {
        return $condition instanceof Node\Expr\BooleanNot && $condition->expr instanceof FuncCall
            && $this->isName($condition->expr, 'is_array') && count($condition->expr->args) === 1
            && $condition->expr->args[0] instanceof Node\Arg
            && $this->nodeComparator->areNodesEqual($condition->expr->args[0]->value, $expected);
    }

    /** Sonar php:S112. Reconoce validaciones de valores vacíos, también tras trim y en grupos de campos. */
    private function checksEmptyStrings(Node\Expr $condition): bool
    {
        if ($condition instanceof Node\Expr\BinaryOp\BooleanOr) {
            return $this->checksEmptyStrings($condition->left) && $this->checksEmptyStrings($condition->right);
        }

        return $condition instanceof Node\Expr\BinaryOp\Identical && $condition->right instanceof String_
            && $condition->right->value === ''
            && ($condition->left instanceof Variable || $condition->left instanceof Node\Expr\CallLike
                || $condition->left instanceof Node\Expr\ArrayDimFetch);
    }

    /** Sonar php:S112. Identifica validadores privados por sus retornos de preg_match, sin inferir por nombre. */
    private function isPatternValidator(Node\Expr\MethodCall $call): bool
    {
        if (
            !$call->var instanceof Variable || $call->var->name !== 'this' || !$call->name instanceof Node\Identifier
            || count($call->args) !== 1 || !(($call->args[0]->value ?? null) instanceof Variable)
        ) {
            return false;
        }
        $owner = ScopeFetcher::fetch($call)->getClassReflection()?->getName();
        $method = $owner ? $this->findClass($owner)?->getMethod($call->name->toString()) : null;
        if (!$method || !$method->isPrivate() || count($method->params) !== 1 || !$method->stmts) {
            return false;
        }
        $matched = false;
        foreach ((new PhpParser\NodeFinder())->findInstanceOf($method->stmts, Return_::class) as $return) {
            $value = $return->expr;
            if ($value instanceof Node\Expr\ConstFetch && $this->isName($value, 'false')) {
                continue;
            }
            if (
                !$value instanceof Node\Expr\BinaryOp\Identical || !$value->left instanceof FuncCall
                || !$this->isName($value->left, 'preg_match') || !$value->right instanceof Int_
                || $value->right->value !== 1
                || !$this->nodeComparator->areNodesEqual($value->left->args[1]->value ?? null, $method->params[0]->var)
            ) {
                return false;
            }
            $matched = true;
        }

        return $matched;
    }

    /** Sonar php:S112. Deduce el tipo de excepción a partir de la condición y de la asignación anterior. */
    private function guardType(Node\Expr $condition, array $parameters, ?Node $previous): ?string
    {
        if ($condition instanceof Node\Expr\BooleanNot && $condition->expr instanceof Node\Expr\Isset_) {
            $fields = $condition->expr->vars;
            if (count($fields) !== 1 || !$fields[0] instanceof Node\Expr\ArrayDimFetch) {
                return null;
            }

            $root = $fields[0];
            while ($root instanceof Node\Expr\ArrayDimFetch) {
                $root = $root->var;
            }

            return $root instanceof Variable && in_array($root->name, $parameters, true)
                ? InvalidArgumentException::class : null;
        }

        if ($condition instanceof Node\Expr\Empty_) {
            $value = $condition->expr;
        } elseif (
            ($condition instanceof Node\Expr\BinaryOp\NotEqual || $condition instanceof Node\Expr\BinaryOp\NotIdentical)
            && $condition->right instanceof Node\Expr\ConstFetch && $this->isName($condition->right, 'true')
        ) {
            $value = $condition->left;
        } elseif ($condition instanceof Node\Expr\BooleanNot && $condition->expr instanceof Node\Expr\Instanceof_) {
            $value = $condition->expr->expr;
        } elseif ($condition instanceof Node\Expr\BooleanNot && $condition->expr instanceof FuncCall) {
            $check = $condition->expr;
            $value = $check->args[0]->value ?? null;
            if ($this->isName($check, 'in_array') && $value instanceof Variable) {
                $allowed = $check->args[1]->value ?? null;
                if (!in_array($value->name, $parameters, true) || !$allowed instanceof Node\Expr\Array_) {
                    return null;
                }

                foreach ($allowed->items as $item) {
                    if ($item === null || $item->unpack || !$item->value instanceof Node\Scalar) {
                        return null;
                    }
                }

                return $allowed->items !== [] ? DomainException::class : null;
            }

            if (!$this->isNames($check, [
                'is_array', 'is_bool', 'is_float', 'is_int', 'is_numeric', 'is_object', 'is_string', 'is_callable',
            ])) {
                return null;
            }
        } elseif (
            $condition instanceof Node\Expr\BinaryOp\Identical
            && $condition->right instanceof Node\Expr\ConstFetch
            && $this->isNames($condition->right, ['null', 'false'])
        ) {
            $value = $condition->left;
        } else {
            return null;
        }

        if ($value instanceof Node\Expr\CallLike) {
            return UnexpectedValueException::class;
        }

        if (!$value instanceof Variable || !is_string($value->name)) {
            return null;
        }

        // Sólo se atribuye el resultado a una llamada si la asignación es inmediatamente anterior.
        if (
            $previous instanceof Expression && $previous->expr instanceof Node\Expr\Assign
            && $previous->expr->var instanceof Variable && $previous->expr->var->name === $value->name
            && $this->isCallResult($previous->expr->expr, $condition)
        ) {
            return UnexpectedValueException::class;
        }

        // Un indicador booleano a false puede señalar un fallo operativo o de permisos.
        if (
            $condition instanceof Node\Expr\Empty_
            || $condition instanceof Node\Expr\BinaryOp\NotEqual
            || $condition instanceof Node\Expr\BinaryOp\NotIdentical
            || ($condition instanceof Node\Expr\BinaryOp\Identical && $this->isName($condition->right, 'false'))
        ) {
            return null;
        }

        return in_array($value->name, $parameters, true) ? InvalidArgumentException::class : null;
    }

    /** Sonar php:S112. Comprueba si la condición evalúa el resultado de una llamada y no un valor ambiguo. */
    private function isCallResult(Node\Expr $expression, Node\Expr $condition): bool
    {
        if ($expression instanceof Node\Expr\CallLike) {
            return true;
        }

        if (
            !$expression instanceof Node\Expr\Ternary || $expression->if === null
            || !$condition instanceof Node\Expr\BinaryOp\Identical || !$condition->right instanceof Node\Expr\ConstFetch
        ) {
            return false;
        }

        // El valor que dispara la excepción debe proceder inequívocamente de una llamada.
        $hasCall = false;
        foreach ([$expression->if, $expression->else] as $branch) {
            if ($branch instanceof Node\Expr\CallLike) {
                $hasCall = true;

                continue;
            }

            if ($branch instanceof Node\Expr\ConstFetch && $this->isNames($branch, ['true', 'false', 'null'])) {
                if ($this->isName($branch, $condition->right->name->toString())) {
                    return false;
                }
            } elseif (!$branch instanceof String_ && !$branch instanceof Int_ && !$branch instanceof Node\Scalar\Float_) {
                return false;
            }
        }

        return $hasCall;
    }

    /** Sonar php:S112 y php:S103. Sustituye tipos compatibles y mide las líneas con el nuevo nombre. */
    private function replaceThrow(Throw_ $throw, ?string $type, ?string $action): bool
    {
        $new = $throw->expr;
        if (
            !$new instanceof New_ || !$new->class instanceof Node\Name
            || !$this->isNames($new->class, [Exception::class, RuntimeException::class, ErrorException::class])
        ) {
            return false;
        }

        $isErrorException = $this->isName($new->class, ErrorException::class);
        $message = null;
        foreach ($new->args as $index => $argument) {
            if ($argument->unpack) {
                return false;
            }

            // En ErrorException el tercer argumento posicional es la gravedad, no la excepción previa.
            if ($isErrorException && ($argument->name === null
                ? $index >= 2
                : !in_array($argument->name->toString(), ['message', 'code', 'previous'], true))) {
                return false;
            }

            if ($argument->name === null ? $index === 0 : $argument->name->toString() === 'message') {
                $message = $argument->value;
            }
        }

        if ($action !== null && $message !== null) {
            $actionType = $this->actionType($message);
            if ($actionType !== null && $type !== null && $actionType !== $type) {
                return false;
            }

            $type = $actionType ?? $type;
        }

        if ($type === null) {
            return false;
        }

        // Sonar php:S103. El formateador de expresiones usa los tokens originales en esta misma pasada.
        $position = $new->class->getStartTokenPos();
        $tokens = $this->file->getOldTokens();
        if (
            isset($tokens[$position]) && $position === $new->class->getEndTokenPos()
            && in_array($tokens[$position]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
        ) {
            $tokens[$position]->text = '\\' . $type;
        }
        $new->class = new FullyQualified($type);

        return true;
    }

    /** Sonar php:S112. Distingue una acción desconocida de un uso incorrecto del mecanismo de navegación. */
    private function actionType(Node $message): ?string
    {
        $text = $this->messageText($message);
        if (preg_match('/\b(?:ejecutarse\s+(?:mediante|desde|en)|usar|utilizar)\s+saltoDeVentana\b/i', $text)) {
            return LogicException::class;
        }

        $unknownAction = '/\bacci[óo]n\b.*\b(?:no (?:est[áa] )?(?:programada|definida|v[áa]lida)|desconocida)\b/iu';
        if (preg_match($unknownAction, $text)) {
            return InvalidArgumentException::class;
        }

        return null;
    }

    /** Sonar php:S112. Extrae las partes literales del mensaje sin evaluar sus expresiones. */
    private function messageText(Node $expression): string
    {
        if ($expression instanceof String_ || $expression instanceof Node\InterpolatedStringPart) {
            return $expression->value;
        }

        if ($expression instanceof Concat) {
            return $this->messageText($expression->left) . $this->messageText($expression->right);
        }

        if ($expression instanceof Node\Scalar\InterpolatedString) {
            return implode('', array_map([$this, 'messageText'], $expression->parts));
        }

        if (
            $expression instanceof FuncCall && $this->isName($expression, 'sprintf')
            && isset($expression->args[0]->value)
        ) {
            return $this->messageText($expression->args[0]->value);
        }

        return ' ';
    }
}

// Sonar php:S125. Comprueba el bloque completo como PHP antes de retirar un comentario.
final class RemoveCommentedPhpRector extends AbstractRector
{
    private ?PhpParser\Parser $parser = null;

    /** Sonar php:S125. Selecciona el archivo completo para agrupar comentarios contiguos. */
    public function getNodeTypes(): array
    {
        return [Rector\PhpParser\Node\FileNode::class];
    }

    /** Sonar php:S125. Retira los bloques identificados como código PHP y conserva la separación entre sentencias. */
    public function refactor(Node $node): ?Node
    {
        if (!str_ends_with($this->file->getFilePath(), '.php')) {
            return null;
        }
        $tokens = $this->file->getOldTokens();
        $changed = false;
        foreach ($this->blocks($tokens) as $block) {
            if (!$this->isCode(implode('', $block))) {
                continue;
            }

            foreach (array_keys($block) as $i) {
                $before = $tokens[$i - 1] ?? null;
                $after = $tokens[$i + 1] ?? null;
                if ($after === null || $after->text === '' || preg_match('/^\h*\R/', $after->text)) {
                    if ($before?->id === T_WHITESPACE) {
                        $before->text = preg_replace('/(?:\R)?\h*\z/', '', $before->text);
                    }
                    $tokens[$i]->text = '';
                } else {
                    // No unir dos tokens de PHP separados por un comentario en línea.
                    $tokens[$i]->text = ' ';
                }
            }
            $changed = true;
        }

        return $changed ? $node : null;
    }

    /** Sonar php:S125. Agrupa líneas contiguas con el mismo prefijo para analizar cada comentario completo. */
    private function blocks(array $tokens): Generator
    {
        $lines = [];
        $previous = null;
        foreach ($tokens as $i => $token) {
            if (!in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) || trim($token->text) === '') {
                continue;
            }
            $text = $token->text;
            $multi = str_starts_with($text, '/*');
            if ($lines && ($multi || $token->line !== $previous->line + 1 || $text[0] !== $previous->text[0])) {
                yield $lines;
                $lines = [];
            }
            if ($multi) {
                yield [$i => preg_replace('~^/\*\*?|\n\s*\*(?!/)|\*/$~', ' ', $text)];
            } else {
                $lines[$i] = substr(trim($text), $text[0] === '#' ? 1 : 2);
                $previous = $token;
            }
        }
        if ($lines) {
            yield $lines;
        }
    }

    /** Sonar php:S125. Prueba el comentario como cuerpo de método, declaración de clase o directiva de archivo. */
    private function isCode(string $code): bool
    {
        if (strpbrk($code, '{;') === false && !str_contains($code, '?>')) {
            return false;
        }
        if (preg_match('~(?:phpcs:|phpstan-|@psalm-|noinspection|NOSONAR|@formatter:|\x60{3}|<pre\b)~i', $code)) {
            return false;
        }

        // Probar los tres contextos de Sonar sin ejecutar el texto del comentario.
        $method = $this->parse('class S125 { function check() {' . $code . '}}');
        if (count($method) === 1 && $method[0] instanceof Class_ && count($method[0]->stmts) === 1) {
            $first = $method[0]->stmts[0]->stmts[0] ?? null;
            if ($first instanceof Node\Stmt) {
                // Una URL puede interpretarse como una etiqueta seguida de un comentario.
                return !$first instanceof Label && !$first instanceof Nop;
            }
        }
        $class = $this->parse('class S125 {' . $code . '}');
        if (count($class) === 1 && $class[0] instanceof Class_ && $class[0]->stmts) {
            return !$class[0]->stmts[0] instanceof Nop;
        }
        $script = $this->parse($code);

        return count($script) === 1 && ($script[0] instanceof Node\Stmt\Namespace_
            || $script[0] instanceof Node\Stmt\Use_ || $script[0] instanceof Node\Stmt\GroupUse);
    }

    /** Sonar php:S125. Analiza el fragmento PHP sin ejecutarlo y devuelve una lista vacía si la sintaxis falla. */
    private function parse(string $code): array
    {
        $this->parser ??= (new PhpParser\ParserFactory())->createForHostVersion();

        try {
            return $this->parser->parse('<?php ' . $code) ?? [];
        } catch (PhpParser\Error) {
            return [];
        }
    }
}

// Sonar xml:S125. Retira solo comentarios cuyo contenido forma elementos XML completos.
final class RemoveCommentedXmlRector extends AbstractRector
{
    /** Sonar xml:S125. Selecciona el nodo de texto que representa un XML sin código PHP. */
    public function getNodeTypes(): array
    {
        return [Node\Stmt\InlineHTML::class];
    }

    /** Sonar xml:S125. Actualiza el texto original del XML sin volver a serializar el documento. */
    public function refactor(Node $node): ?Node
    {
        if (!str_ends_with($this->file->getFilePath(), '.xml')) {
            return null;
        }
        // Un XML sin PHP se representa mediante un único token. No volver a serializar el documento.
        $token = $this->file->getOldTokens()[0] ?? null;
        if ($token === null || $token->id !== T_INLINE_HTML || $token->text !== $this->file->getOriginalFileContent()) {
            return null;
        }
        $xml = $this->clean($token->text);
        if ($xml === $token->text) {
            return null;
        }
        $token->text = $xml;

        return $node;
    }

    /** Sonar xml:S125. Retira solo comentarios con elementos XML completos y respeta las secciones CDATA. */
    private function clean(string $xml): string
    {
        // Ignorar CDATA, instrucciones de proceso y documentos con subconjuntos DTD internos.
        if (!str_contains($xml, '<!--') || preg_match('~<!DOCTYPE[^>]*\[~i', $xml)) {
            return $xml;
        }
        $pattern = '~(?:<!\[CDATA\[.*?]]> | <\?.*?\?>)(*SKIP)(*F) | <!--(.*?)-->~sx';
        if (!preg_match_all($pattern, $xml, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $xml;
        }
        $groups = [];
        $end = null;
        foreach ($matches as [$whole, $body]) {
            [$text, $start] = $whole;
            if ($end === null || trim(substr($xml, $end, $start - $end)) !== '') {
                if (!str_starts_with(ltrim($body[0]), '<')) {
                    continue;
                }
                $groups[] = [];
            }
            $end = $start + strlen($text);
            $groups[array_key_last($groups)][] = [$start, $end, $body[0]];
        }

        // Probar primero el grupo de hermanos completo y después sus sufijos, como hace Sonar.
        foreach (array_reverse($groups) as $group) {
            $last = $group[array_key_last($group)][1];
            foreach ($group as $i => [$start]) {
                $content = implode("\n", array_column(array_slice($group, $i), 2));
                if ($this->isXml(trim($content))) {
                    // Si ocupa líneas completas, retirar también su sangría y respetar los finales de línea.
                    if (preg_match('/(?:^|\n)\K\h*\z/', substr($xml, 0, $start), $indent)
                        && preg_match('/\G\h*\R/', $xml, $eol, 0, $last)) {
                        $start -= strlen($indent[0]);
                        $last += strlen($eol[0]);
                    }
                    $xml = substr_replace($xml, '', $start, $last - $start);

                    break;
                }
            }
        }

        return $xml;
    }

    /** Sonar xml:S125. Valida el fragmento como XML y aplica una comprobación restringida si falta la extensión DOM. */
    private function isXml(string $content): bool
    {
        if (!str_starts_with($content, '<') || str_contains($content, '<!') || str_contains($content, '<?')) {
            return false;
        }
        if (class_exists(DOMDocument::class)) {
            $document = new DOMDocument();
            $options = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
            if (!$document->loadXML('<s125>' . $content . '</s125>', $options)) {
                return false;
            }
            foreach ($document->documentElement->childNodes as $child) {
                if (!$child instanceof DOMElement && trim($child->textContent) !== '') {
                    return false;
                }
            }

            return $document->documentElement->childElementCount > 0;
        }

        // Sin ext-dom, limitarse a elementos emparejados, atributos entre comillas y entidades predefinidas.
        $elements = <<<'REGEX'
~\A(?(DEFINE)
    (?<entity> & (?:amp|lt|gt|quot|apos) ; )
    (?<attr> \s+ [a-zA-Z_][\w.-]* \s* = \s* (?: " (?: [^"<&]++ | (?&entity) )* " | ' (?: [^'<&]++ | (?&entity) )* ' ) )
    (?<element>
        <(?<tag>[a-zA-Z_][\w.-]*)(?&attr)*\s*
        (?: /> | > (?: [^<&]++ | (?&entity) | (?&element) )* </\k<tag>\s*> )
    )
) (?:(?&element)\s*)+ \z~xD
REGEX;

        return preg_match($elements, $content) === 1;
    }
}

// Sonar php:S103. Mide el límite de 120 caracteres por línea, incluida la sangría.
trait MeasuresSourceLines
{
    private const MAX_LENGTH = 120;

    /** Sonar php:S103. Reconstruye el texto anterior al token desde el inicio de su línea. */
    private function linePrefix(array $tokens, int $position): string
    {
        $line = '';
        for ($i = $position - 1; isset($tokens[$i]); --$i) {
            $text = $tokens[$i]->text;
            $offset = strrpos($text, "\n");
            if ($offset !== false) {
                return substr($text, $offset + 1) . $line;
            }
            $line = $text . $line;
        }

        return $line;
    }

    /** Sonar php:S103. Cuenta caracteres Unicode para medir la longitud de línea en lugar de contar bytes. */
    private function length(string $text): int
    {
        return (int) preg_match_all('/./us', $text);
    }
}

// Sonar php:S103. Divide comentarios, PHPDoc, mensajes, HTML y SQL sin añadir saltos al valor de las cadenas.
final class WrapLongTextRector extends AbstractRector
{
    use MeasuresSourceLines;

    /** Sonar php:S103. Selecciona textos completos, operandos de concatenación y constantes. */
    public function getNodeTypes(): array
    {
        return [
            FileNode::class,
            Node\Arg::class,
            Node\ArrayItem::class,
            ClassConst::class,
            Node\Stmt\Const_::class,
            Node\Expr\Assign::class,
            Node\Expr\AssignOp\Concat::class,
            Return_::class,
            Concat::class,
        ];
    }

    /** Sonar php:S103. Restringe las concatenaciones a posiciones donde conservan la precedencia. */
    public function refactor(Node $node): ?Node
    {
        $tokens = $this->file->getOldTokens();
        if ($node instanceof FileNode) {
            return $this->wrapCommentsAndStyles($tokens) ? $node : null;
        }
        $values = match (true) {
            $node instanceof Node\Arg, $node instanceof Node\ArrayItem => [$node->value],
            $node instanceof ClassConst, $node instanceof Node\Stmt\Const_ => array_column($node->consts, 'value'),
            $node instanceof Concat => [$node->left, $node->right],
            default => [$node->expr],
        };
        $changed = false;
        foreach ($values as $value) {
            if ($value instanceof String_ || $value instanceof Node\Scalar\InterpolatedString) {
                $changed = $this->wrapString($tokens, $value) || $changed;
            }
        }

        return $changed ? $node : null;
    }

    /** Sonar php:S103. Incluye comentarios finales sin nodo propio y declaraciones CSS simples en HTML estático. */
    private function wrapCommentsAndStyles(array $tokens): bool
    {
        $changed = false;
        foreach ($tokens as $pos => $token) {
            $text = $token->text;
            if ($token->id === T_COMMENT || $token->id === T_DOC_COMMENT) {
                $text = $this->wrapComment($text, $this->linePrefix($tokens, $pos));
            } elseif ($token->id === T_INLINE_HTML && stripos($text, '<style') !== false) {
                $text = preg_replace_callback(
                    '~<style\b[^>]*>[^<]*</style\s*>~i',
                    fn (array $match): string => $this->wrapStyle($match[0]),
                    $text
                ) ?? $text;
            }
            if ($text !== $token->text) {
                $token->text = $text;
                $changed = true;
            }
        }

        return $changed;
    }

    /** Sonar php:S103. Divide entre propiedades CSS, sin cadenas, comentarios, funciones ni URL. */
    private function wrapStyle(string $style): string
    {
        if (str_contains($style, '/*')) {
            return $style;
        }

        return preg_replace_callback(
            '~^(\h*)([.#]?[a-z][\w-]*\h*\{)\h*([a-z0-9:#.% ,;\h-]+;)\h*}\h*$~im',
            function (array $match): string {
                if ($this->length($match[0]) <= self::MAX_LENGTH) {
                    return $match[0];
                }
                $indent = "\n" . $match[1];
                $declarations = preg_split('/;\h*/', rtrim($match[3], ';'));

                return $match[1] . $match[2] . $indent . '    '
                    . implode(';' . $indent . '    ', $declarations) . ';' . $indent . '}';
            },
            $style
        ) ?? $style;
    }

    /** Sonar php:S103. Distribuye comentarios y PHPDoc respetando la sangría, las URL y las directivas. */
    private function wrapComment(string $text, string $prefix): string
    {
        // Conservar directivas, anotaciones de herramientas y ejemplos de código.
        if (
            preg_match('~(?:phpcs:|phpstan-|@psalm-|noinspection|NOSONAR|@formatter:|\x60{3}|\?>)~i', $text)
            || (!str_starts_with($text, '//') && preg_match('~(?<!["\x27])<pre\b~i', $text))
        ) {
            return $text;
        }
        $indent = substr($prefix, 0, strspn($prefix, " \t"));
        $lines = preg_split('/(\r?\n)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($lines as $i => $line) {
            $before = $i === 0 ? $prefix : '';
            if ($this->length($before . $line) <= self::MAX_LENGTH) {
                continue;
            }
            if (!preg_match('~^([ \t]*)(//|#|/\*\*?|\*(?!/))?([ \t]*)(.*)$~uD', $line, $match)) {
                continue;
            }
            [, $spaces, $marker, $padding, $body] = $match;
            if (str_starts_with($body, '/')) {
                continue;
            }
            $head = $spaces . $marker . $padding;
            $next = match ($marker) {
                '//', '#' => $indent . $marker . ' ',
                '/*', '/**' => $indent . ' * ',
                default => $head,
            };
            if (str_starts_with($body, '@')) {
                // Mantener juntos la etiqueta, el tipo y el nombre del parámetro.
                $tag = '/^(@(?:param\s+\S+\s+\$\w+|(?:return|throws|var)\s+\S+)\s+)(.+)$/uD';
                if (!preg_match($tag, $body, $description)) {
                    continue;
                }
                $head .= $description[1];
                $body = $description[2];
                $next .= '    ';
            } elseif (str_starts_with($body, '- ')) {
                $next .= '  ';
            }
            $parts = $this->splitAtSpaces($body, $before . $head, $next);
            $lines[$i] = $head . implode("\n" . $next, array_map('ltrim', $parts));
        }

        return implode('', $lines);
    }

    /** Sonar php:S103. Localiza los fragmentos literales y oculta las interpolaciones, incluidos índices y llamadas. */
    private function wrapString(array $tokens, Node $value): bool
    {
        $start = $value->getStartTokenPos();
        $end = $value->getEndTokenPos();
        if (!isset($tokens[$start], $tokens[$end])) {
            return false;
        }
        $first = $tokens[$start];
        $prefix = $this->linePrefix($tokens, $start);
        $indent = substr($prefix, 0, strspn($prefix, " \t")) . '    . ';
        $heredoc = $first->id === T_START_HEREDOC;
        $label = '';
        $margin = '';
        $source = $mask = '';
        $offsets = [];
        if ($heredoc) {
            $close = $tokens[$end]->text;
            if (!preg_match('/^([ \t]*)([a-z_]\w*)$/iD', $close, $match)) {
                return false;
            }
            [, $margin, $label] = $match;
            $eol = str_ends_with($first->text, "\r\n") ? "\r\n" : "\n";
            $join = $eol . $close . $eol . $indent . $first->text . $margin;
            $prefix = '';
        } else {
            $quote = $first->text[0] ?? '';
            if (!in_array($quote, ["'", '"'], true) || !str_ends_with($tokens[$end]->text, $quote)) {
                return false;
            }
            $join = $quote . "\n" . $indent . $quote;
            $prefix .= $quote;
        }

        if ($start === $end) {
            $source = $mask = substr($first->text, 1, -1);
            $offsets[$start] = -1;
        } else {
            $depth = 0;
            for ($i = $start + 1; $i < $end; ++$i) {
                $part = $tokens[$i];
                if ($part->id === T_START_HEREDOC || $part->id === T_END_HEREDOC) {
                    return false;
                }
                if (in_array($part->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, ord('{')], true)) {
                    ++$depth;
                }
                if ($depth === 0 && $part->id === T_ENCAPSED_AND_WHITESPACE) {
                    $offsets[$i] = strlen($source);
                    $mask .= $part->text;
                } else {
                    $mask .= str_repeat('x', strlen($part->text));
                }
                if ($part->id === ord('}') && $depth > 0) {
                    --$depth;
                }
                $source .= $part->text;
            }
        }
        if (!$offsets || preg_match('~://|\.php\?|www\.|(?:href|src)\s*=\s*["\x27]//~i', $source)) {
            return false;
        }

        $breaks = [];
        $lines = preg_split('/\r?\n/', $source, -1, PREG_SPLIT_OFFSET_CAPTURE);
        foreach ($lines as $index => [$line, $offset]) {
            $before = $index === 0 ? $this->length($prefix) : 0;
            $after = !$heredoc && $index === count($lines) - 1 ? 2 : 0;
            if ($before + $this->length($line) + $after <= self::MAX_LENGTH) {
                continue;
            }
            $visible = substr($mask, $offset, strlen($line));
            $next = $heredoc ? strlen($margin) : $this->length($indent) + 1;
            foreach ($this->splitLiteral($line, $visible, $before, $next, $after, $label) as $cut) {
                $breaks[] = $offset + $cut;
            }
        }
        if (!$breaks) {
            return false;
        }

        // Los offsets son de bytes. Insertar del final al principio conserva los índices de los tokens originales.
        foreach (array_reverse($offsets, true) as $i => $base) {
            while ($breaks && end($breaks) >= $base) {
                $position = array_pop($breaks) - $base;
                $tokens[$i]->text = substr_replace($tokens[$i]->text, $join, $position, 0);
            }
        }

        return true;
    }

    /** Sonar php:S103. Corta antes de espacios literales o entre etiquetas sin romper escapes ni cierres heredoc. */
    private function splitLiteral(
        string $line,
        string $mask,
        int $before,
        int $next,
        int $after,
        string $label
    ): array {
        preg_match_all('~(?<![\\\\ \t])[ \t]+(?=\S)|(?<=>)(?=<[a-z])~i', $mask, $matches, PREG_OFFSET_CAPTURE);
        $cuts = [];
        $start = 0;
        while ($before + $this->length(substr($line, $start)) + $after > self::MAX_LENGTH) {
            $best = $clause = null;
            foreach ($matches[0] as [, $offset]) {
                if ($offset <= $start || trim(substr($line, $start, $offset - $start)) === '') {
                    continue;
                }
                $width = $before + $this->length(substr($line, $start, $offset - $start)) + ($label === '' ? 1 : 0);
                if ($width > self::MAX_LENGTH) {
                    break;
                }
                $rest = substr($mask, $offset);
                if ($label !== '' && preg_match('/^\h*' . $label . '\b/', $rest)) {
                    continue;
                }
                $best = $offset;
                if (
                    $width >= 60
                    && preg_match('/^\h+(?:FROM|JOIN|WHERE|AND|OR|ON|VALUES|GROUP BY|ORDER BY)\b/i', $rest)
                ) {
                    $clause = $offset;
                }
            }
            if ($best === null) {
                break;
            }
            $start = $clause ?? $best;
            $cuts[] = $start;
            $before = $next;
        }

        return $cuts;
    }

    /** Sonar php:S103 y php:S1135. Evita convertir una palabra de la frase en una etiqueta al dividir el comentario. */
    private function splitAtSpaces(string $text, string $prefix, string $next): array
    {
        $parts = [];
        $width = self::MAX_LENGTH - $this->length($prefix);
        while ($width > 0 && $this->length($text) > $width) {
            $limit = '/^(.{1,' . $width . '})(?<![\\\\ \x27"])';
            if (!preg_match($limit . '(?= ++(?!@|\*\/|todo\b)\S)/iu', $text, $match)) {
                break;
            }
            if (trim($match[1]) === '') {
                break;
            }
            $parts[] = $match[1];
            $text = substr($text, strlen($match[1]));
            $width = self::MAX_LENGTH - $this->length($next);
        }
        $parts[] = $text;

        return $parts;
    }
}

// Sonar php:S103. Divide expresiones, condiciones y listas largas entre nodos.
// Sonar php:S1808. Separa los argumentos y parámetros multilínea para que PHP CS Fixer ajuste la sangría.
final class WrapLongExpressionsRector extends AbstractRector
{
    use MeasuresSourceLines;

    /** Sonar php:S103, php:S1808. Selecciona llamadas, firmas, listas, condiciones y expresiones que admiten saltos. */
    public function getNodeTypes(): array
    {
        return [
            Node\Expr\CallLike::class,
            FunctionLike::class,
            Node\Expr\Array_::class,
            If_::class,
            Node\Stmt\ElseIf_::class,
            Node\Stmt\While_::class,
            Concat::class,
            Node\Expr\BinaryOp\BooleanAnd::class,
            Node\Expr\BinaryOp\BooleanOr::class,
            Node\Expr\BinaryOp\LogicalAnd::class,
            Node\Expr\BinaryOp\LogicalOr::class,
            Node\Expr\Ternary::class,
        ];
    }

    /**
     * Sonar php:S103, php:S1808. Elige dónde dividir las listas y expresiones para que el formateador ajuste la
     * sangría.
     */
    public function refactor(Node $node): ?Node
    {
        $tokens = $this->file->getOldTokens();
        if ($node instanceof Node\Expr\BinaryOp) {
            $changed = $this->wrapOperator($tokens, $node->left, $node->right, $node->getOperatorSigil());
        } elseif ($node instanceof Node\Expr\Ternary) {
            if ($node->if === null) {
                return null;
            }
            // Empezar por el final para que ambos operadores conserven la misma sangría.
            $changed = $this->wrapOperator($tokens, $node->if, $node->else, ':');
            $changed = $this->wrapOperator($tokens, $node->cond, $node->if, '?', $changed) || $changed;
        } elseif ($node instanceof Node\Expr\Array_) {
            $changed = $this->wrapList($tokens, $node->items, true);
        } elseif ($node instanceof FunctionLike) {
            $changed = $this->wrapList($tokens, $node->getParams(), false);
        } elseif ($node instanceof Node\Expr\CallLike) {
            $changed = !$node->isFirstClassCallable() && $this->wrapList($tokens, $node->getArgs(), false);
        } else {
            $changed = $node->cond instanceof Node\Expr\BinaryOp && $this->wrapList($tokens, [$node->cond], false);
        }

        return $changed ? $node : null;
    }

    /**
     * Sonar php:S103, php:S1808. Separa los elementos de listas largas y los argumentos o parámetros de listas
     * multilínea.
     */
    private function wrapList(array $tokens, array $items, bool $isArray): bool
    {
        if (!$items || in_array(null, $items, true)) {
            return false;
        }

        $last = end($items);
        $wrap = false;
        $separators = [];
        $previousLine = null;
        foreach ($items as $item) {
            // Los nodos generados por otras reglas pueden carecer de posiciones originales.
            $position = ($item->getComments()[0] ?? $item)->getStartTokenPos() - 1;
            while (isset($tokens[$position]) && $tokens[$position]->id === T_WHITESPACE) {
                --$position;
            }
            $separator = trim($tokens[$position]->text ?? '');
            if (!$separators) {
                if ($separator !== '(' && !($isArray && $separator === '[')) {
                    return false;
                }
                $wrap = !$isArray && $tokens[$position]->line !== $last->getEndLine();
            } elseif ($separator !== ',') {
                return false;
            }
            // En arrays parcialmente divididos puede haber varios elementos en una línea interior.
            if (!$wrap && ($previousLine === null || $previousLine === $item->getStartLine())) {
                $wrap = $this->isLongLine($tokens, $position);
                if (!$wrap && $tokens[$position]->line === $last->getEndLine()) {
                    return false;
                }
            }
            $separators[] = $position;
            $previousLine = $item->getEndLine();
        }
        if (!$wrap) {
            return false;
        }

        $close = $last->getEndTokenPos() + 1;
        while (
            isset($tokens[$close])
            && (in_array($tokens[$close]->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
                || $tokens[$close]->text === ',')
        ) {
            ++$close;
        }
        $closing = trim($tokens[$separators[0]]->text) === '[' ? ']' : ')';
        if (trim($tokens[$close]->text ?? '') !== $closing) {
            return false;
        }

        $indent = $this->indent($tokens, $separators[0]);
        $changed = false;
        foreach ($separators as $position) {
            $changed = $this->insertBreak($tokens, $position, $indent . '    ', true) || $changed;
        }

        return $this->insertBreak($tokens, $close, $indent, false) || $changed;
    }

    /** Sonar php:S103. Localiza el operador entre sus operandos y decide si hace falta un salto. */
    private function wrapOperator(array $tokens, Node $left, Node $right, string $operator, bool $force = false): bool
    {
        $start = $left->getEndTokenPos() + 1;
        if ($start <= 0 || $right->getStartTokenPos() < $start) {
            return false;
        }
        for ($i = $start; $i < $right->getStartTokenPos(); ++$i) {
            if (strtolower(trim($tokens[$i]->text)) === $operator && ($force || $this->isLongLine($tokens, $i))) {
                $indent = $this->indent($tokens, $left->getStartTokenPos(), $operator);

                return $this->insertBreak($tokens, $i, $indent, false);
            }
        }

        return false;
    }

    /**
     * Sonar php:S103, php:S1808. Inserta un salto junto al delimitador sin sustituir comentarios ni duplicar saltos.
     */
    private function insertBreak(array $tokens, int $position, string $indent, bool $after): bool
    {
        $delimiter = $tokens[$position];
        $adjacent = $tokens[$position + ($after ? 1 : -1)];
        if (
            strpos($delimiter->text, "\n") !== false
            || ($adjacent->id === T_WHITESPACE && strpos($adjacent->text, "\n") !== false)
        ) {
            return false;
        }
        $break = "\n" . $indent;
        if ($adjacent->id === T_WHITESPACE) {
            $adjacent->text = $break;
        } elseif ($after) {
            $delimiter->text .= $break;
        } else {
            $delimiter->text = $break . $delimiter->text;
        }

        return true;
    }

    /** Sonar php:S103, php:S1808. Calcula la sangría de continuación según el prefijo de línea y el operador. */
    private function indent(array $tokens, int $position, ?string $operator = null): string
    {
        $prefix = $this->linePrefix($tokens, $position);
        $indent = substr($prefix, 0, strspn($prefix, " \t"));
        if ($operator === null || ($prefix === $indent && in_array($operator, ['&&', '||', 'and', 'or'], true))) {
            return $indent;
        }

        return $indent . '    ';
    }

    /** Sonar php:S103. Mide la línea del token teniendo en cuenta los saltos ya insertados. */
    private function isLongLine(array $tokens, int $position): bool
    {
        // Contar caracteres, incluida la sangría, teniendo en cuenta cortes de la lista exterior.
        $line = $this->linePrefix($tokens, $position);
        for ($i = $position; isset($tokens[$i]); ++$i) {
            $text = $tokens[$i]->text;
            $line .= substr($text, 0, strcspn($text, "\r\n"));
            if (strpos($text, "\n") !== false) {
                break;
            }
        }

        return preg_match('/^.{' . (self::MAX_LENGTH + 1) . '}/u', $line) === 1;
    }
}

return RectorConfig::configure()
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withFileExtensions(['php', 'xml'])
    ->withPaths([
        __DIR__,
    ])
    ->withParallel(timeoutSeconds: 900)
    ->withSkip([
        // Evitar que Rector reescriba las configuraciones de ambas herramientas.
        ...array_map(static fn (string $file) => '*/' . $file, ProjectSourceFiles::CONFIG_FILES),
        ...array_map(static fn (string $dir) => '*/' . $dir . '/*', ProjectSourceFiles::EXCLUDED),
        '*/.*',
        '*/*gvHidraConfig*.xml',
        ...ProjectSourceFiles::excludedXml(),
    ])
    // Solo reglas explícitas del perfil. Los conjuntos completos incorporan transformaciones ajenas a Sonar.
    ->withRules([
        // Sonar php:S1066. Fusiona dos condiciones anidadas sin ramas alternativas.
        CombineIfRector::class,
        // Sonar php:S2010. Sustituye and y or por && y || respetando la precedencia.
        LogicalToBooleanRector::class,

        // Sonar php:S125. Comprueba el contenido antes de eliminar código PHP comentado.
        RemoveCommentedPhpRector::class,
        // Sonar xml:S125. Elimina comentarios que contienen elementos XML completos.
        RemoveCommentedXmlRector::class,
        // Sonar php:S1172. Sincroniza llamadas, reenvíos tipados y métodos de respaldo sin uso de argumentos.
        RemoveUnusedTrailingParameterRector::class,
        // Sonar php:S116. Retira declaraciones redundantes de propiedades ya heredadas.
        RemoveRedundantInheritedPropertyRector::class,
        // Sonar php:S116. Renombra propiedades internas tras comprobar interfaces, herencia y accesos.
        CamelCasePropertyRector::class,
        // Sonar php:S1264. Convierte en while los for que solo tienen condición.
        ConditionOnlyForToWhileRector::class,
        // Sonar php:S5361. Usa str_replace para patrones y sustituciones literales.
        LiteralPregReplaceRector::class,
        // Sonar php:S1656. Retira autoasignaciones de variables simples ya definidas.
        RemoveSimpleSelfAssignmentRector::class,
        // Sonar php:S1854. Elimina valores iniciales sobrescritos antes de leerse.
        RemoveOverwrittenDefaultRector::class,
        // Sonar php:S1854. Retira escrituras muertas entre ramas y mantiene llamadas con posibles efectos.
        RemoveDeadBranchAssignmentRector::class,
        // Sonar php:S117. Renombra variables y parámetros sin colisiones y actualiza PHPDoc.
        SnakeToCamelLocalVariableRector::class,
        // Sonar php:S100. Renombra métodos privados y llamadas directas cuando no hay accesos ambiguos.
        CamelCasePrivateMethodRector::class,
        // Sonar php:S1144. Elimina métodos privados sin referencias cuando se puede descartar el uso dinámico.
        RemoveUnreferencedPrivateMethodRector::class,
        // Sonar php:S1488, php:S1481 y php:S1854. Devuelve temporales locales sin dejar arrays iniciales sin uso.
        ReturnLocalExpressionRector::class,
        // Sonar php:S1871. Combina ramas idénticas consecutivas respetando la evaluación de las condiciones.
        MergeAdjacentBranchesRector::class,
        // Sonar php:S3801, php:S3626 y php:S1186. Uniforma retornos sin dejar funciones vacías.
        NormalizeLocalReturnsRector::class,
        // Sonar php:S3626 y php:S1186. Documenta métodos de respaldo que deben seguir disponibles.
        DocumentFallbackMethodRector::class,
        // Sonar php:S3626. Quita saltos finales redundantes en bucles y sus ramas terminales.
        RemoveTrailingContinueRector::class,
        // Sonar php:S1125. Simplifica comparaciones no estrictas con literales booleanos.
        SimplifyLooseBooleanComparisonRector::class,
        // Sonar php:S1481. Elimina escrituras locales sin lecturas y conserva las llamadas.
        RemoveWriteOnlyLocalRector::class,
        // Sonar php:S1185. Quita delegaciones con la misma firma y los mismos argumentos que el padre.
        RemoveParentDelegationRector::class,
        // Sonar php:S1301 y php:S108. Convierte el switch simple sin cambiar la comparación ni crear bloques vacíos.
        SingleCaseSwitchToIfElseRector::class,
        // Sonar php:S131. Añade la rama default si falta.
        AddMissingSwitchDefaultRector::class,
        // Sonar php:S4524. Adelanta default si comparte el primer bloque con etiquetas vacías.
        MoveLeadingSharedDefaultRector::class,
        // Sonar php:S1186. Explica constructores vacíos conservando su firma y sus llamadas.
        DocumentEmptyConstructorRector::class,
        // Sonar php:S1192. Reutiliza constantes de clase o globales según el ámbito del literal.
        ExtractRepeatedStringRector::class,
        // Sonar php:S112. Especializa errores de índices, resultados, validadores y condiciones compuestas.
        ContextualExceptionRector::class,
        // Sonar php:S103 y php:S1808. Divide expresiones largas y separa argumentos de listas multilínea.
        WrapLongExpressionsRector::class,
        // Sonar php:S103. Ajusta comentarios, PHPDoc, mensajes, HTML y SQL sin dividir URL.
        WrapLongTextRector::class,
    ]);
