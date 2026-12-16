/** Exclusiones de rutas compartidas por rector.php y el selector de ficheros. */
export const RECTOR_EXCLUDED_PATHS = [
    '*/igep/*',
    '*/templates_c/*',
    '*/wscomun/*',
    '*/jasper/*',
    '*/custom/*',
    '*/doc/*',
    '*/bbdd/*',
    '*/vendor/*',
    '*/node_modules/*',
    '*/.git/*',
    '*/.svn/*',
    '*/.hg/*',
    '*/.*',
    '*/gvHidraConfig*.xml'
] as const;

/** Contenido inicial de rector.php creado desde la vista de GVHidra. */
export const RECTOR_CONFIGURATION = String.raw`<?php

declare(strict_types=1);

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
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\NodeVisitor;
use Rector\CodeQuality\Rector\Include_\AbsolutizeRequireAndIncludePathRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\EarlyReturn\Rector\Return_\ReturnBinaryOrToEarlyReturnRector;
use Rector\Php53\Rector\Ternary\TernaryToElvisRector;
use Rector\Php70\Rector\Ternary\TernaryToNullCoalescingRector;
use Rector\Rector\AbstractRector;
use Rector\ValueObject\PhpVersion;

final class SnakeToCamelLocalVariableRector extends AbstractRector
{
    private const RESERVED = [
        'this',
        'GLOBALS',
        '_SERVER',
        '_GET',
        '_POST',
        '_FILES',
        '_COOKIE',
        '_SESSION',
        '_REQUEST',
        '_ENV',
    ];

    public function getNodeTypes(): array
    {
        return [
            ClassMethod::class,
            Function_::class,
            Closure::class,
        ];
    }

    public function refactor(Node $node): ?Node
    {
        $variables = [];
        $protected = array_fill_keys(self::RESERVED, true);
        $unsafe = false;

        // Los parámetros pueden utilizarse mediante argumentos con nombre.
        foreach ($node->getParams() as $parameter) {
            if (is_string($parameter->var->name)) {
                $protected[$parameter->var->name] = true;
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

            if (
                $subNode instanceof Eval_
                || $subNode instanceof Include_
                || ($subNode instanceof Variable && !is_string($subNode->name))
                || ($subNode instanceof FuncCall && $this->isNames($subNode, [
                    'compact', 'extract', 'get_defined_vars', 'parse_str', 'mb_parse_str',
                ]))
            ) {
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

        $renames = [];
        $targets = [];
        foreach ($variables as $name => $unused) {
            if (
                isset($protected[$name])
                || strpos($name, '_') === false
                || !preg_match('/^[a-z][a-z0-9_]*$/', $name)
            ) {
                continue;
            }

            $newName = $this->snakeToCamel($name);
            if ($newName !== $name && !isset($variables[$newName])) {
                $renames[$name] = $newName;
                $targets[$newName] = ($targets[$newName] ?? 0) + 1;
            }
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

            if ($subNode instanceof Variable && is_string($subNode->name) && isset($renames[$subNode->name])) {
                $subNode->name = $renames[$subNode->name];
            }

            return null;
        });

        return $node;
    }

    private function snakeToCamel(string $name): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
    }
}

final class SingleCaseSwitchToIfElseRector extends AbstractRector
{
    public function getNodeTypes(): array
    {
        return [Switch_::class];
    }

    /**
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

        if ($this->hasControlFlowJump($caseStmts) || $this->hasControlFlowJump($defaultStmts)) {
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

        $if->else = new Else_($defaultStmts, ['comments' => $default->getComments()]);

        return [$if];
    }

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

    private function isTerminating($statement): bool
    {
        return $statement instanceof Return_
            || ($statement instanceof Expression
                && ($statement->expr instanceof Throw_ || $statement->expr instanceof Exit_));
    }
}

final class ContextualExceptionRector extends AbstractRector
{
    public function getNodeTypes(): array
    {
        return [ClassMethod::class, Function_::class];
    }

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

    private function classifyStatements(array $statements, array $parameters, ?string $action): bool
    {
        $changed = false;
        $previous = null;
        foreach ($statements as $statement) {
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
            } elseif ($statement instanceof If_ && count($statement->stmts) === 1) {
                $type = $this->guardType($statement->cond, $parameters, $previous);
                $changed = $this->replaceThrow($statement->stmts[0], $type, $action) || $changed;
            } elseif (
                $action !== null && $statement instanceof Switch_
                && $statement->cond instanceof Variable && $statement->cond->name === $action
            ) {
                $canFallThrough = false;
                foreach ($statement->cases as $case) {
                    if (count($case->stmts) === 1) {
                        $type = $case->cond === null && !$canFallThrough && count($statement->cases) > 1
                            ? InvalidArgumentException::class : null;
                        $changed = $this->replaceThrow($case->stmts[0], $type, $action) || $changed;
                    }

                    $last = $case->stmts[array_key_last($case->stmts)] ?? null;
                    $canFallThrough = !$last instanceof Break_ && !$last instanceof Return_
                        && !($last instanceof Expression && $last->expr instanceof Throw_);
                }
            } elseif ($action !== null) {
                $changed = $this->replaceThrow($statement, null, $action) || $changed;
            }

            $previous = $statement;
        }

        return $changed;
    }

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

    private function guardType(Node\Expr $condition, array $parameters, ?Node $previous): ?string
    {
        if ($condition instanceof Node\Expr\BooleanNot && $condition->expr instanceof Node\Expr\Instanceof_) {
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
            && $previous->expr->expr instanceof Node\Expr\CallLike
        ) {
            return UnexpectedValueException::class;
        }

        // Un indicador booleano a false puede señalar un fallo operativo o de permisos.
        if ($condition instanceof Node\Expr\BinaryOp\Identical && $this->isName($condition->right, 'false')) {
            return null;
        }

        return in_array($value->name, $parameters, true) ? InvalidArgumentException::class : null;
    }

    private function replaceThrow(Node $statement, ?string $type, ?string $action): bool
    {
        if (!$statement instanceof Expression || !$statement->expr instanceof Throw_) {
            return false;
        }

        $new = $statement->expr->expr;
        if (!$new instanceof New_ || !$new->class instanceof Node\Name || !$this->isName($new->class, Exception::class)) {
            return false;
        }

        $message = null;
        foreach ($new->args as $index => $argument) {
            if ($argument->unpack) {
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

        $new->class = new FullyQualified($type);

        return true;
    }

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

return RectorConfig::configure()
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withPaths([
        __DIR__ . '/fuentes',
    ])
    ->withSkip([
${RECTOR_EXCLUDED_PATHS.map(pattern => `        '${pattern}',`).join('\n')}
        AbsolutizeRequireAndIncludePathRector::class,
        // Rector 2.3.9 puede eliminar efectos laterales de condiciones como ++$count == 1.
        RemoveAlwaysTrueIfConditionRector::class,
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        naming: false,
    )
    ->withRules([
        TernaryToElvisRector::class,
        TernaryToNullCoalescingRector::class,
        ReturnBinaryOrToEarlyReturnRector::class,
        SnakeToCamelLocalVariableRector::class,
        SingleCaseSwitchToIfElseRector::class,
        ContextualExceptionRector::class,
    ]);
`;
