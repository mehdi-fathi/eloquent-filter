<?php

namespace eloquentFilter\QueryFilter\Queries\Eloquent;

use Closure;
use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Rejects request-controlled names that are not real Eloquent relations.
 *
 * has(), doesntHave(), and whereHas() invoke the named method on the model.
 * Builder methods such as truncate() are reachable through Model::__call, so
 * a name is accepted only when its source is a relation and does not call a
 * mutating method. Relation macros are read the same way and are not invoked
 * while checking.
 */
class RelationGuard
{
    /**
     * Relation factories whose first argument is the related model class.
     * morphTo has no related class argument.
     *
     * @var array<string, bool>
     */
    private const FACTORIES = [
        'belongsTo' => true,
        'belongsToMany' => true,
        'hasMany' => true,
        'hasManyThrough' => true,
        'hasOne' => true,
        'hasOneThrough' => true,
        'morphedByMany' => true,
        'morphMany' => true,
        'morphOne' => true,
        'morphTo' => false,
        'morphToMany' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const DANGEROUS_METHODS = [
        'create' => true,
        'decrement' => true,
        'decrementeach' => true,
        'decrementquietly' => true,
        'delete' => true,
        'deleteorfail' => true,
        'deletequietly' => true,
        'destroy' => true,
        'drop' => true,
        'firstorcreate' => true,
        'forcecreate' => true,
        'forcedelete' => true,
        'forcedeletequietly' => true,
        'increment' => true,
        'incrementeach' => true,
        'incrementquietly' => true,
        'insert' => true,
        'insertgetid' => true,
        'insertorignore' => true,
        'push' => true,
        'pushquietly' => true,
        'restore' => true,
        'restorequietly' => true,
        'save' => true,
        'saveorfail' => true,
        'savequietly' => true,
        'touch' => true,
        'touchowners' => true,
        'truncate' => true,
        'update' => true,
        'updateorcreate' => true,
        'updateorinsert' => true,
        'upsert' => true,
    ];

    /**
     * Calls that can hide a mutating method behind another function.
     *
     * @var array<string, bool>
     */
    private const UNSAFE_CALLS = [
        'assert' => true,
        'call_user_func' => true,
        'call_user_func_array' => true,
        'exec' => true,
        'passthru' => true,
        'popen' => true,
        'proc_open' => true,
        'shell_exec' => true,
        'system' => true,
    ];

    /**
     * @var array<string, bool>
     */
    private static array $frameworkFiles = [];

    /**
     * @var array<string, array{namespace: string, classes: array<string, string>}>
     */
    private static array $imports = [];

    /**
     * @param Model $model
     * @param string $relation Relation path, for example "posts" or "posts.comments".
     *
     * @throws EloquentFilterException
     */
    public static function assertRelationPath(Model $model, string $relation): void
    {
        $current = $model->newInstance();
        $segments = self::segments($relation);
        $last = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            $related = self::guardSegment($current, $segment, $index !== $last);

            if ($index !== $last) {
                $current = $related->newInstance();
            }
        }
    }

    /**
     * @param string $relation
     *
     * @return array<int, string>
     *
     * @throws EloquentFilterException
     */
    private static function segments(string $relation): array
    {
        if ($relation === '' || str_contains($relation, '..')) {
            throw new EloquentFilterException('Invalid relation name.', 1);
        }

        $segments = explode('.', $relation);

        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $segment)) {
                throw new EloquentFilterException('Invalid relation name.', 1);
            }
        }

        return $segments;
    }

    /**
     * @param Model $model
     * @param string $name
     * @param bool $needRelated
     *
     * @return Model|null
     *
     * @throws EloquentFilterException
     */
    private static function guardSegment(Model $model, string $name, bool $needRelated): ?Model
    {
        // A real method wins over a relation macro, matching Model::__call.
        if (method_exists($model, $name)) {
            return self::guardMethod($model, $name, $needRelated);
        }

        if ($model->relationResolver($model::class, $name)) {
            return self::guardResolver($model, $name, $needRelated);
        }

        self::reject($model, $name);
    }

    /**
     * @param Model $model
     * @param string $name
     * @param bool $needRelated
     *
     * @return Model|null
     *
     * @throws EloquentFilterException
     */
    private static function guardMethod(Model $model, string $name, bool $needRelated): ?Model
    {
        $method = new ReflectionMethod($model, $name);
        $described = self::describeMethod($model, $method, []);

        if (!is_array($described)) {
            self::reject($model, $name);
        }

        if (!$needRelated) {
            return null;
        }

        $related = $described['related'];

        if (!is_string($related) || !is_a($related, Model::class, true)) {
            self::reject($model, $name);
        }

        return new $related;
    }

    /**
     * Read a relation macro from its source. The closure is not called, so a
     * truncate inside it cannot commit before the check fails.
     *
     * @param Model $model
     * @param string $name
     * @param bool $needRelated
     *
     * @return Model|null
     *
     * @throws EloquentFilterException
     */
    private static function guardResolver(Model $model, string $name, bool $needRelated): ?Model
    {
        $resolver = $model->relationResolver($model::class, $name);

        if (!$resolver instanceof Closure) {
            self::reject($model, $name);
        }

        $described = self::returnsFromSource($model, new ReflectionFunction($resolver), []);

        if (!is_array($described)) {
            self::reject($model, $name);
        }

        if (!$needRelated) {
            return null;
        }

        $related = $described['related'];

        if (!is_string($related) || !is_a($related, Model::class, true)) {
            self::reject($model, $name);
        }

        return new $related();
    }

    /**
     * @param Model $model
     * @param ReflectionMethod $method
     * @param array<string, true> $stack
     *
     * @return array{related: string|null}|false|null false when the body calls a mutating method
     */
    private static function describeMethod(Model $model, ReflectionMethod $method, array $stack): array|false|null
    {
        $key = $method->getDeclaringClass()->getName().'::'.$method->getName();

        if (isset($stack[$key])) {
            return null;
        }

        $stack[$key] = true;
        $name = $method->getName();
        $returnType = $method->getReturnType();
        $declaredRelation = $returnType !== null && self::typeAllowsRelation($returnType);

        if (
            !$method->isPublic()
            || $method->isStatic()
            || $method->isAbstract()
            || $method->isConstructor()
            || $method->isDestructor()
            || $method->getNumberOfRequiredParameters() > 0
            || self::isFrameworkMethod($method)
            || (isset(self::DANGEROUS_METHODS[strtolower($name)]) && !$declaredRelation)
            || ($returnType !== null && !$declaredRelation)
        ) {
            return null;
        }

        $fromSource = self::returnsFromSource($model, $method, $stack);

        if ($fromSource !== null) {
            return $fromSource;
        }

        if ($declaredRelation) {
            return ['related' => null];
        }

        return null;
    }

    /**
     * @param Model $model
     * @param ReflectionFunctionAbstract $method
     * @param array<string, true> $stack
     *
     * @return array{related: string|null}|false|null false when the body calls a mutating method
     */
    private static function returnsFromSource(Model $model, ReflectionFunctionAbstract $method, array $stack): array|false|null
    {
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();

        if (!is_string($file) || !is_readable($file) || $start === false || $end === false) {
            return null;
        }

        $lines = file($file);

        if ($lines === false) {
            return null;
        }

        $source = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        $tokens = token_get_all('<?php '.$source);
        $returns = [];
        $variables = [];
        $invalidReturn = false;
        $count = count($tokens);
        $brace = 0;
        $pendingFunction = 0;
        $methodOpened = false;
        $closures = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (self::isUnsafeCall($tokens, $i)) {
                return false;
            }

            if (self::isToken($token, T_FUNCTION) || (defined('T_FN') && self::isToken($token, T_FN))) {
                $pendingFunction++;
                continue;
            }

            // An arrow function has no brace. Its expression is the return value
            // only when the whole callable is that arrow function.
            if ($pendingFunction > 0 && self::isToken($token, T_DOUBLE_ARROW)) {
                $pendingFunction--;

                if (!$methodOpened && $closures === []) {
                    $parsed = self::parseReturnedRelation($tokens, $i + 1, $model, $method, $stack);

                    if ($parsed === false) {
                        return false;
                    }

                    if (is_array($parsed)) {
                        $returns[] = $parsed;
                    } else {
                        $invalidReturn = true;
                    }
                }

                continue;
            }

            if ($token === '{') {
                $brace++;

                if ($pendingFunction > 0) {
                    $pendingFunction--;

                    if (!$methodOpened) {
                        $methodOpened = true;
                    } else {
                        $closures[] = $brace;
                    }
                }

                continue;
            }

            if ($token === '}') {
                if ($closures !== [] && end($closures) === $brace) {
                    array_pop($closures);
                }

                $brace--;
                continue;
            }

            if (!$methodOpened || $closures !== []) {
                continue;
            }

            if (self::isVariable($token)) {
                $equals = self::skipNoise($tokens, $i + 1);

                if (($tokens[$equals] ?? null) === '=') {
                    $parsed = self::parseReturnedRelation($tokens, $equals + 1, $model, $method, $stack);
                    $name = (string) self::tokenText($token);

                    if ($parsed === false) {
                        return false;
                    }

                    if (is_array($parsed)) {
                        $variables[$name] = $parsed;
                    } else {
                        unset($variables[$name]);
                    }
                }
            }

            if (!self::isToken($token, T_RETURN)) {
                continue;
            }

            $parsed = self::parseReturnedRelation($tokens, $i + 1, $model, $method, $stack);

            if ($parsed === false) {
                return false;
            }

            if ($parsed === null) {
                $parsed = self::parseReturnedVariable($tokens, $i + 1, $variables);
            }

            if (is_array($parsed)) {
                $returns[] = $parsed;
            } else {
                $invalidReturn = true;
            }
        }

        if ($invalidReturn || $returns === []) {
            return null;
        }

        $related = $returns[0]['related'];

        foreach ($returns as $return) {
            if ($return['related'] !== $related) {
                return ['related' => null];
            }
        }

        return ['related' => $related];
    }

    /**
     * @param array<int, mixed> $tokens
     * @param array<string, array{related: string|null}> $variables
     *
     * @return array{related: string|null}|null
     */
    private static function parseReturnedVariable(array $tokens, int $index, array $variables): ?array
    {
        $index = self::skipNoise($tokens, $index);

        while (($tokens[$index] ?? null) === '(') {
            $index = self::skipNoise($tokens, $index + 1);
        }

        if (!self::isVariable($tokens[$index] ?? null)) {
            return null;
        }

        $name = (string) self::tokenText($tokens[$index]);
        $index = self::skipNoise($tokens, $index + 1);

        while (($tokens[$index] ?? null) === ')') {
            $index = self::skipNoise($tokens, $index + 1);
        }

        if (($tokens[$index] ?? null) !== ';' && $index < count($tokens)) {
            return null;
        }

        return $variables[$name] ?? null;
    }

    /**
     * @param array<int, mixed> $tokens
     * @param Model $model
     * @param array<string, true> $stack
     *
     * @return array{related: string|null}|false|null
     */
    private static function parseReturnedRelation(array $tokens, int $index, Model $model, ReflectionFunctionAbstract $method, array $stack): array|false|null
    {
        $index = self::skipNoise($tokens, $index);

        while (($tokens[$index] ?? null) === '(') {
            $index = self::skipNoise($tokens, $index + 1);
        }

        // $this->hasMany() on a model, or $model->hasMany() inside a relation macro.
        if (!self::isVariable($tokens[$index] ?? null)) {
            return null;
        }

        $index = self::skipNoise($tokens, $index + 1);

        if (!self::isObjectOperator($tokens[$index] ?? null)) {
            return null;
        }

        $index = self::skipNoise($tokens, $index + 1);
        $called = self::tokenText($tokens[$index] ?? null);

        if ($called === null || !self::isToken($tokens[$index] ?? null, T_STRING)) {
            return null;
        }

        $index = self::skipNoise($tokens, $index + 1);

        if (($tokens[$index] ?? null) !== '(') {
            return null;
        }

        if (isset(self::FACTORIES[$called])) {
            $related = null;

            if (self::FACTORIES[$called]) {
                $related = self::parseRelatedClass($tokens, $index + 1, $model, $method);
            }

            return ['related' => $related];
        }

        if (!method_exists($model, $called)) {
            return null;
        }

        return self::describeMethod($model, new ReflectionMethod($model, $called), $stack);
    }

    /**
     * @param array<int, mixed> $tokens
     * @param Model $model
     *
     * @return string|null
     */
    private static function parseRelatedClass(array $tokens, int $index, Model $model, ReflectionFunctionAbstract $method): ?string
    {
        $index = self::skipNoise($tokens, $index);
        $absolute = false;
        $parts = [];
        $token = $tokens[$index] ?? null;

        if (defined('T_NAME_FULLY_QUALIFIED') && self::isToken($token, T_NAME_FULLY_QUALIFIED)) {
            return self::qualify($model, $method, ltrim((string) self::tokenText($token), '\\'), true, $tokens, $index + 1);
        }

        if (defined('T_NAME_QUALIFIED') && self::isToken($token, T_NAME_QUALIFIED)) {
            return self::qualify($model, $method, (string) self::tokenText($token), false, $tokens, $index + 1);
        }

        if ($token === '\\' || self::isToken($token, T_NS_SEPARATOR)) {
            $absolute = true;
            $index = self::skipNoise($tokens, $index + 1);
            $token = $tokens[$index] ?? null;
        }

        if (!self::isToken($token, T_STRING)) {
            return null;
        }

        $parts[] = self::tokenText($token);
        $index = self::skipNoise($tokens, $index + 1);

        while (self::isToken($tokens[$index] ?? null, T_NS_SEPARATOR) || ($tokens[$index] ?? null) === '\\') {
            $index = self::skipNoise($tokens, $index + 1);

            if (!self::isToken($tokens[$index] ?? null, T_STRING)) {
                return null;
            }

            $parts[] = self::tokenText($tokens[$index]);
            $index = self::skipNoise($tokens, $index + 1);
        }

        return self::qualify($model, $method, implode('\\', $parts), $absolute, $tokens, $index);
    }

    /**
     * @param array<int, mixed> $tokens
     *
     * @return string|null
     */
    private static function qualify(Model $model, ReflectionFunctionAbstract $method, string $name, bool $absolute, array $tokens, int $index): ?string
    {
        $index = self::skipNoise($tokens, $index);

        if (!self::isToken($tokens[$index] ?? null, T_DOUBLE_COLON)) {
            return null;
        }

        $index = self::skipNoise($tokens, $index + 1);

        if (strtolower((string) self::tokenText($tokens[$index] ?? null)) !== 'class') {
            return null;
        }

        $scope = self::scopeClass($method);

        if ($name === 'self') {
            $class = $scope ? $scope->getName() : null;
        } elseif ($name === 'static') {
            $class = $model::class;
        } elseif ($name === 'parent') {
            $parent = $scope ? $scope->getParentClass() : false;
            $class = $parent ? $parent->getName() : null;
        } elseif ($absolute) {
            $class = $name;
        } else {
            $class = self::resolveShortName($method, $name);
        }

        if (!is_string($class) || !class_exists($class)) {
            return null;
        }

        return $class;
    }

    /**
     * @param ReflectionFunctionAbstract $method
     * @param string $name
     *
     * @return string|null
     */
    private static function resolveShortName(ReflectionFunctionAbstract $method, string $name): ?string
    {
        $imports = self::importsFor($method);
        $head = strstr($name, '\\', true) ?: $name;

        if (isset($imports['classes'][$head])) {
            return $head === $name
                ? $imports['classes'][$head]
                : $imports['classes'][$head].substr($name, strlen($head));
        }

        $namespace = $imports['namespace'];
        $candidate = $namespace === '' ? $name : $namespace.'\\'.$name;

        if (class_exists($candidate)) {
            return $candidate;
        }

        if (class_exists($name)) {
            return $name;
        }

        return null;
    }

    /**
     * @param ReflectionFunctionAbstract $method
     *
     * @return array{namespace: string, classes: array<string, string>}
     */
    private static function importsFor(ReflectionFunctionAbstract $method): array
    {
        $file = $method->getFileName();

        if (!is_string($file) || !is_readable($file)) {
            $scope = self::scopeClass($method);

            return ['namespace' => $scope ? $scope->getNamespaceName() : '', 'classes' => []];
        }

        if (isset(self::$imports[$file])) {
            return self::$imports[$file];
        }

        $tokens = token_get_all((string) file_get_contents($file));
        $namespace = '';
        $classes = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (self::isToken($tokens[$i], T_NAMESPACE)) {
                $namespace = self::readQualifiedName($tokens, $i);
                continue;
            }

            if (
                self::isToken($tokens[$i], T_CLASS)
                || self::isToken($tokens[$i], T_TRAIT)
                || self::isToken($tokens[$i], T_INTERFACE)
                || (defined('T_ENUM') && self::isToken($tokens[$i], T_ENUM))
            ) {
                break;
            }

            if (!self::isToken($tokens[$i], T_USE)) {
                continue;
            }

            $next = self::skipNoise($tokens, $i + 1);

            if (self::isToken($tokens[$next] ?? null, T_FUNCTION) || self::isToken($tokens[$next] ?? null, T_CONST)) {
                continue;
            }

            $chunk = self::readUntilSemicolon($tokens, $i + 1);
            self::rememberUses($classes, $chunk);
        }

        return self::$imports[$file] = [
            'namespace' => $namespace,
            'classes' => $classes,
        ];
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function readQualifiedName(array $tokens, int &$index): string
    {
        $index = self::skipNoise($tokens, $index + 1);
        $name = '';

        while (isset($tokens[$index]) && (
            self::isToken($tokens[$index], T_STRING)
            || self::isToken($tokens[$index], T_NS_SEPARATOR)
            || (defined('T_NAME_QUALIFIED') && self::isToken($tokens[$index], T_NAME_QUALIFIED))
        )) {
            $name .= self::tokenText($tokens[$index]);
            $index++;
        }

        return trim($name, '\\');
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function readUntilSemicolon(array $tokens, int $index): string
    {
        $chunk = '';
        $count = count($tokens);

        for ($i = $index; $i < $count; $i++) {
            if (($tokens[$i] ?? null) === ';') {
                break;
            }

            if (self::isToken($tokens[$i], T_COMMENT) || self::isToken($tokens[$i], T_DOC_COMMENT)) {
                continue;
            }

            $chunk .= self::tokenText($tokens[$i]) ?? '';
        }

        return trim($chunk);
    }

    /**
     * @param array<string, string> $classes
     */
    private static function rememberUses(array &$classes, string $chunk): void
    {
        $chunk = trim($chunk);

        if ($chunk === '' || str_starts_with($chunk, 'function ') || str_starts_with($chunk, 'const ')) {
            return;
        }

        if (preg_match('/^(.+?)\\\\\s*\{(.+)\}$/s', $chunk, $group) === 1) {
            $prefix = rtrim($group[1], '\\');

            foreach (explode(',', $group[2]) as $part) {
                $part = trim($part);

                if ($part === '') {
                    continue;
                }

                if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $part, $alias) === 1) {
                    self::rememberUse($classes, $prefix.'\\'.$alias[1], $alias[2]);
                    continue;
                }

                self::rememberUse($classes, $prefix.'\\'.$part, null);
            }

            return;
        }

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $chunk, $alias) === 1) {
            self::rememberUse($classes, $alias[1], $alias[2]);

            return;
        }

        self::rememberUse($classes, $chunk, null);
    }

    /**
     * @param array<string, string> $classes
     */
    private static function rememberUse(array &$classes, string $fqcn, ?string $alias): void
    {
        $fqcn = ltrim(trim($fqcn), '\\');
        $alias = $alias !== null ? trim($alias) : (string) substr(strrchr('\\'.$fqcn, '\\'), 1);

        if ($fqcn !== '' && $alias !== '') {
            $classes[$alias] = $fqcn;
        }
    }

    /**
     * @param ReflectionMethod $method
     *
     * @return bool
     */
    private static function isFrameworkMethod(ReflectionMethod $method): bool
    {
        $class = $method->getDeclaringClass()->getName();

        if (str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Laravel\\')) {
            return true;
        }

        $file = $method->getFileName();

        if (!is_string($file) || $file === '' || !is_readable($file)) {
            return true;
        }

        if (array_key_exists($file, self::$frameworkFiles)) {
            return self::$frameworkFiles[$file];
        }

        $header = file_get_contents($file, false, null, 0, 1024);

        if (!is_string($header) || $header === '') {
            return self::$frameworkFiles[$file] = true;
        }

        return self::$frameworkFiles[$file] = str_contains($header, 'namespace Illuminate\\')
            || str_contains($header, 'namespace Laravel\\');
    }

    /**
     * @param ReflectionType $type
     *
     * @return bool
     */
    private static function typeAllowsRelation(ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType) {
            $members = [];

            foreach ($type->getTypes() as $inner) {
                if ($inner instanceof ReflectionNamedType && strtolower($inner->getName()) === 'null') {
                    continue;
                }

                $members[] = $inner;
            }

            if ($members === []) {
                return false;
            }

            foreach ($members as $member) {
                if (!self::typeAllowsRelation($member)) {
                    return false;
                }
            }

            return true;
        }

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }

        $name = $type->getName();

        if ($name === 'static' || $name === 'self' || $name === 'parent') {
            return false;
        }

        return is_a($name, Relation::class, true);
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function skipNoise(array $tokens, int $index): int
    {
        $count = count($tokens);

        while ($index < $count && (
            self::isToken($tokens[$index], T_WHITESPACE)
            || self::isToken($tokens[$index], T_COMMENT)
            || self::isToken($tokens[$index], T_DOC_COMMENT)
        )) {
            $index++;
        }

        return $index;
    }

    /**
     * @param mixed $token
     */
    private static function isToken($token, int $kind): bool
    {
        return is_array($token) && $token[0] === $kind;
    }

    /**
     * @param mixed $token
     */
    private static function isVariable($token, ?string $name = null): bool
    {
        return self::isToken($token, T_VARIABLE)
            && ($name === null || self::tokenText($token) === '$'.$name);
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function isUnsafeCall(array $tokens, int $index): bool
    {
        $token = $tokens[$index];

        foreach ([T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE] as $kind) {
            if (self::isToken($token, $kind)) {
                return true;
            }
        }

        if (self::isObjectOperator($token)) {
            $next = $tokens[self::skipNoise($tokens, $index + 1)] ?? null;

            return self::isVariable($next) || $next === '{' || self::isToken($next, T_CURLY_OPEN);
        }

        if (!self::isToken($token, T_STRING)) {
            return false;
        }

        $name = strtolower((string) self::tokenText($token));
        $next = self::skipNoise($tokens, $index + 1);

        if (($tokens[$next] ?? null) !== '(') {
            return false;
        }

        if (isset(self::UNSAFE_CALLS[$name])) {
            return true;
        }

        if (!isset(self::DANGEROUS_METHODS[$name])) {
            return false;
        }

        $previous = self::previousMeaningful($tokens, $index);

        return $previous !== null && (
            self::isObjectOperator($tokens[$previous])
            || self::isToken($tokens[$previous], T_DOUBLE_COLON)
        );
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function previousMeaningful(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (
                !self::isToken($tokens[$i], T_WHITESPACE)
                && !self::isToken($tokens[$i], T_COMMENT)
                && !self::isToken($tokens[$i], T_DOC_COMMENT)
            ) {
                return $i;
            }
        }

        return null;
    }

    private static function scopeClass(ReflectionFunctionAbstract $method): ?ReflectionClass
    {
        if ($method instanceof ReflectionMethod) {
            return $method->getDeclaringClass();
        }

        if ($method instanceof ReflectionFunction) {
            return $method->getClosureScopeClass();
        }

        return null;
    }

    /**
     * @param mixed $token
     */
    private static function isObjectOperator($token): bool
    {
        if ($token === '->' || $token === '?->') {
            return true;
        }

        return self::isToken($token, T_OBJECT_OPERATOR)
            || (defined('T_NULLSAFE_OBJECT_OPERATOR') && self::isToken($token, T_NULLSAFE_OBJECT_OPERATOR));
    }

    /**
     * @param mixed $token
     */
    private static function tokenText($token): ?string
    {
        if (is_array($token)) {
            return $token[1];
        }

        if (is_string($token)) {
            return $token;
        }

        return null;
    }

    /**
     * @param Model $model
     * @param string $name
     *
     * @return never
     *
     * @throws EloquentFilterException
     */
    private static function reject(Model $model, string $name): void
    {
        throw new EloquentFilterException(
            sprintf('"%s" is not a relation on %s.', $name, $model::class),
            1
        );
    }
}
