<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Laraplate\Core\Models\User as CoreUser;
use LogicException;
use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\Node\UnionType;
use PhpParser\Node\UseItem;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * Rebases the application's `User` model on Core's `User`, on the `nikic/php-parser` AST, printed with the
 * format-preserving printer so that every untouched byte of the file stays as it is.
 *
 * The model is patched when the file declares exactly one class-like, a named class that extends
 * `Illuminate\Foundation\Auth\User`. Its parent becomes Core's `User`, imported as `CoreUser`. The traits Core's `User`
 * already uses, directly or through its traits, are dropped from the model: the parent brings them, and using them
 * again would redeclare methods Core's `User` overrides with other signatures, which PHP refuses. Every other trait and
 * member is kept. The `@use` tags of the dropped traits leave the docblock of a trait use the model keeps, and an
 * import the change leaves unused is removed, from a group use too.
 *
 * It cannot be patched safely, and is left alone, when the source does not parse; when it declares no named class,
 * more than one class-like, or a class-like that is not a class; when the class extends nothing or something other
 * than Laravel's or Core's `User`; when `CoreUser` already names something else; when a trait Core's `User` uses is
 * renamed or preferred in a trait adaptation; when a trait the model keeps cannot be loaded; and when a member of the
 * model, or of a trait it keeps, could not override Core's: Core's method is final, or the member differs in being
 * static, is less visible, lacks or changes a type Core's declares, takes fewer parameters or requires more.
 */
final readonly class UserModelPatcher
{
    /**
     * The class an application's model extends before the patch.
     */
    public const string LARAVEL_USER = 'Illuminate\Foundation\Auth\User';

    /**
     * The name Core's `User` is imported under.
     */
    public const string ALIAS = 'CoreUser';

    private const array VISIBILITY = ['private' => 1, 'protected' => 2, 'public' => 3];

    private Parser $parser;

    private NodeFinder $finder;

    private UserModelMerger $merger;

    public function __construct()
    {
        $this->parser = new ParserFactory()->createForHostVersion();
        $this->finder = new NodeFinder();
        $this->merger = new UserModelMerger();
    }

    /**
     * The model rebased on Core's `User`, or why it is left alone. It reads Core's `User` by reflection and writes
     * nothing.
     */
    public function patch(string $source): UserModelPatch
    {
        try {
            $old = $this->parser->parse($source) ?? [];
        } catch (Error $error) {
            return self::refused([], sprintf('it does not parse: %s', $error->getMessage()));
        }

        $tokens = $this->parser->getTokens();
        new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]))->traverse($old);

        $classLikes = array_values(array_filter(
            $this->finder->findInstanceOf($old, ClassLike::class),
            static fn (ClassLike $node): bool => $node->name instanceof Identifier,
        ));

        if ($classLikes === []) {
            return self::refused([], 'it declares no named class');
        }

        if (count($classLikes) > 1) {
            return self::refused([], 'it declares more than one class, interface, trait or enum');
        }

        $class = $classLikes[0];

        if (! $class instanceof Class_) {
            return self::refused([], 'it declares an interface, a trait or an enum, not a class');
        }

        $parent = $class->extends instanceof Name ? self::resolved($class->extends) : null;
        $core = new ReflectionClass(CoreUser::class);
        $coreTraits = array_change_key_case(array_flip(array_values(class_uses_recursive(CoreUser::class))));
        $check = $this->members($class, $core, $coreTraits);
        $resolvesTo = self::resolvesTo(...);
        $guarded = self::guards($class, $resolvesTo) ? ['guarded'] : [];

        // Nothing is merged into a model that already extends Core's User: every member it shares replaces Core's.
        if ($parent !== null && strcasecmp($parent, CoreUser::class) === 0) {
            return new UserModelPatch(null, self::sorted([...$check['overlaps'], ...$guarded]), true);
        }

        $merged = $this->merger->mergeable($class, $resolvesTo);
        $overlaps = self::sorted([...array_diff($check['overlaps'], $merged), ...$guarded]);

        if ($parent === null || strcasecmp($parent, self::LARAVEL_USER) !== 0) {
            return self::refused($overlaps, $parent === null
                ? sprintf('the class extends no class, not %s', self::LARAVEL_USER)
                : sprintf('the class extends %s, not %s', $parent, self::LARAVEL_USER));
        }

        $refusal = $check['refusal'] ?? $this->aliasRefusal($old, $class);

        if ($refusal !== null) {
            return self::refused($overlaps, $refusal);
        }

        $new = new NodeTraverser(new CloningVisitor())->traverse($old);
        [$patched, $inserted] = $this->rebase($old, $new, $class, $coreTraits, $merged);
        $printed = new UserModelPrinter()->printFormatPreserving($patched, $old, $tokens);

        foreach ($inserted as $line) {
            // The printer adds an import on its own line; a blank line keeps it apart from the code that follows.
            $printed = preg_replace('/^(' . preg_quote($line, '/') . '\n)(?=[^\n]*\S)(?!use )/m', "$1\n", $printed, 1) ?? $printed;
        }

        try {
            $this->parser->parse($printed);
        } catch (Error $error) {
            return self::refused($overlaps, sprintf('the patched model does not parse: %s', $error->getMessage()));
        }

        return new UserModelPatch($printed, $overlaps, true, merged: $merged);
    }

    /**
     * Whether the model decides its mass assignment with a guarded list: a `$guarded` property, or a `#[Guarded]` or
     * `#[Unguarded]` attribute. Core's `User` lists what is fillable, so the two cannot be merged.
     *
     * @param  callable(Name, string): bool  $resolvesTo
     */
    private static function guards(Class_ $class, callable $resolvesTo): bool
    {
        foreach ($class->stmts as $statement) {
            if ($statement instanceof Property) {
                foreach ($statement->props as $item) {
                    if ($item->name->toString() === 'guarded') {
                        return true;
                    }
                }
            }
        }

        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($resolvesTo($attribute->name, Guarded::class) || $resolvesTo($attribute->name, Unguarded::class)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The comments of a trait use without the `@use` tags of the traits the change dropped from it: a tag line goes,
     * and a docblock left with no text goes too, so that it keeps no import referenced.
     *
     * @param  array<Comment>  $comments
     * @param  list<Name>  $dropped
     * @return list<Comment>
     */
    private static function withoutUseTags(array $comments, array $dropped): array
    {
        $names = [];

        foreach ($dropped as $trait) {
            $names[] = preg_quote($trait->toString(), '/');
            $names[] = preg_quote(self::resolved($trait), '/');
        }

        $tag = '/@use\s+\\\\?(?:' . implode('|', array_unique($names)) . ')(?![\w\\\\]).*?(?=\s*\*\/\s*$|$)/i';
        $kept = [];

        foreach ($comments as $comment) {
            if (! $comment instanceof Doc) {
                $kept[] = $comment;

                continue;
            }

            $lines = [];

            foreach (explode("\n", $comment->getText()) as $line) {
                $stripped = (string) preg_replace($tag, '', $line, -1, $count);

                if ($count === 0 || preg_match('/^\s*\*?\s*$/', $stripped) !== 1) {
                    $lines[] = $count === 0 ? $line : mb_rtrim($stripped);
                }
            }

            // A blank line the removed tags leave before the closing line goes as well.
            while (count($lines) > 2 && preg_match('/^\s*\*\s*$/', $lines[count($lines) - 2]) === 1) {
                array_splice($lines, count($lines) - 2, 1);
            }

            $text = implode("\n", $lines);

            if (preg_match('/^\/\*\*[\s*]*\*\/$/', $text) === 1) {
                continue;
            }

            $kept[] = $text === $comment->getText() ? $comment : new Doc($text, $comment->getStartLine(), $comment->getStartFilePos(), $comment->getStartTokenPos(), $comment->getEndLine(), $comment->getEndFilePos(), $comment->getEndTokenPos());
        }

        return $kept;
    }

    /**
     * The names once each, sorted.
     *
     * @param  array<array-key, string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * @param  list<string>  $overlaps
     */
    private static function refused(array $overlaps, string $reason): UserModelPatch
    {
        return new UserModelPatch(null, $overlaps, false, $reason);
    }

    /**
     * Whether a name in the source stands for the given class.
     */
    private static function resolvesTo(Name $name, string $class): bool
    {
        return strcasecmp(self::resolved($name), $class) === 0;
    }

    /**
     * The fully qualified name a name in the source stands for.
     */
    private static function resolved(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return $resolved instanceof Name ? $resolved->toString() : $name->toString();
    }

    /**
     * Why a method with this signature could not override Core's, or null when it can.
     *
     * @param  array{static: bool, visibility: int, return: string|null, params: list<array{type: string|null, optional: bool, variadic: bool, reference: bool}>}  $method
     */
    private static function methodRefusal(string $name, array $method, ReflectionMethod $core): ?string
    {
        $coreMethod = self::reflectedMethod($core);
        $coreReturn = $coreMethod['return'];
        $reason = match (true) {
            $core->isFinal() => 'Core\'s method is final',
            $method['static'] !== $coreMethod['static'] => $coreMethod['static'] ? 'Core\'s method is static' : 'Core\'s method is not static',
            $method['visibility'] < $coreMethod['visibility'] => 'it is less visible than Core\'s',
            $coreReturn !== null && $method['return'] === null => sprintf('it declares no return type and Core\'s returns %s', $coreReturn),
            $coreReturn !== null && ! self::covariant($method['return'], $coreReturn) => sprintf('it returns %s and Core\'s returns %s', $method['return'], $coreReturn),
            default => self::parametersRefusal($method['params'], $coreMethod['params']),
        };

        return $reason === null ? null : sprintf('%s() cannot override Core\'s User: %s', $name, $reason);
    }

    /**
     * @param  list<array{type: string|null, optional: bool, variadic: bool, reference: bool}>  $params
     * @param  list<array{type: string|null, optional: bool, variadic: bool, reference: bool}>  $coreParams
     */
    private static function parametersRefusal(array $params, array $coreParams): ?string
    {
        $variadic = $params !== [] && $params[count($params) - 1]['variadic'];

        foreach ($coreParams as $index => $coreParam) {
            $param = $params[$index] ?? ($variadic ? $params[count($params) - 1] : null);

            if ($param === null) {
                return sprintf('it takes fewer parameters than Core\'s: %d of %d', count($params), count($coreParams));
            }

            if ($coreParam['optional'] && ! $param['optional']) {
                return sprintf('it requires parameter %d, which Core\'s makes optional', $index + 1);
            }

            if ($param['reference'] !== $coreParam['reference']) {
                return sprintf('parameter %d differs from Core\'s in being passed by reference', $index + 1);
            }

            if ($param['type'] !== null && ! self::same($param['type'], $coreParam['type'])) {
                return sprintf('parameter %d is %s and Core\'s is %s', $index + 1, $param['type'], $coreParam['type'] ?? 'untyped');
            }
        }

        foreach (array_slice($params, count($coreParams)) as $index => $param) {
            if (! $param['optional']) {
                return sprintf('it requires parameter %d, which Core\'s does not take', count($coreParams) + $index + 1);
            }
        }

        return null;
    }

    /**
     * Why a property declared this way could not redeclare Core's, or null when it can.
     *
     * @param  array{static: bool, visibility: int, type: string|null, readonly: bool}  $property
     */
    private static function propertyRefusal(string $name, array $property, ReflectionProperty $core): ?string
    {
        $coreProperty = self::reflectedProperty($core);
        $reason = match (true) {
            $property['static'] !== $coreProperty['static'] => $coreProperty['static'] ? 'Core\'s property is static' : 'Core\'s property is not static',
            $property['visibility'] < $coreProperty['visibility'] => 'it is less visible than Core\'s',
            ! self::same($property['type'], $coreProperty['type']) => sprintf('it is %s and Core\'s is %s', $property['type'] ?? 'untyped', $coreProperty['type'] ?? 'untyped'),
            $property['readonly'] !== $coreProperty['readonly'] => 'it differs from Core\'s in being readonly',
            default => null,
        };

        return $reason === null ? null : sprintf('$%s cannot redeclare Core\'s User property: %s', $name, $reason);
    }

    /**
     * Whether a return type may replace Core's: the same type, or a subclass of Core's single class type.
     */
    private static function covariant(string $type, string $core): bool
    {
        if (self::same($type, $core)) {
            return true;
        }

        return preg_match('/^[a-z_\\\\][a-z0-9_\\\\]*$/i', $type . $core) === 1
            && str_contains($type . $core, '\\')
            && is_subclass_of($type, $core);
    }

    /**
     * Whether two comparable type strings name the same type: PHP compares type names without case.
     */
    private static function same(?string $first, ?string $second): bool
    {
        return $first === null || $second === null ? $first === $second : strcasecmp($first, $second) === 0;
    }

    /**
     * @return array{static: bool, visibility: int, return: string|null, params: list<array{type: string|null, optional: bool, variadic: bool, reference: bool}>}
     */
    private static function astMethod(ClassMethod $method): array
    {
        $params = [];

        foreach ($method->params as $param) {
            $params[] = [
                'type' => self::astType($param->type),
                'optional' => $param->default instanceof Node\Expr || $param->variadic,
                'variadic' => $param->variadic,
                'reference' => $param->byRef,
            ];
        }

        return [
            'static' => $method->isStatic(),
            'visibility' => $method->isPrivate() ? self::VISIBILITY['private'] : ($method->isProtected() ? self::VISIBILITY['protected'] : self::VISIBILITY['public']),
            'return' => self::astType($method->returnType),
            'params' => $params,
        ];
    }

    /**
     * @return array{static: bool, visibility: int, return: string|null, params: list<array{type: string|null, optional: bool, variadic: bool, reference: bool}>}
     */
    private static function reflectedMethod(ReflectionMethod $method): array
    {
        $params = [];

        foreach ($method->getParameters() as $param) {
            $params[] = [
                'type' => self::reflectedType($param->getType()),
                'optional' => $param->isOptional(),
                'variadic' => $param->isVariadic(),
                'reference' => $param->isPassedByReference(),
            ];
        }

        return [
            'static' => $method->isStatic(),
            'visibility' => $method->isPrivate() ? self::VISIBILITY['private'] : ($method->isProtected() ? self::VISIBILITY['protected'] : self::VISIBILITY['public']),
            'return' => self::reflectedType($method->getReturnType()),
            'params' => $params,
        ];
    }

    /**
     * @return array{static: bool, visibility: int, type: string|null, readonly: bool}
     */
    private static function astProperty(Property $property): array
    {
        return [
            'static' => $property->isStatic(),
            'visibility' => $property->isPrivate() ? self::VISIBILITY['private'] : ($property->isProtected() ? self::VISIBILITY['protected'] : self::VISIBILITY['public']),
            'type' => self::astType($property->type),
            'readonly' => $property->isReadonly(),
        ];
    }

    /**
     * @return array{static: bool, visibility: int, type: string|null, readonly: bool}
     */
    private static function reflectedProperty(ReflectionProperty $property): array
    {
        return [
            'static' => $property->isStatic(),
            'visibility' => $property->isPrivate() ? self::VISIBILITY['private'] : ($property->isProtected() ? self::VISIBILITY['protected'] : self::VISIBILITY['public']),
            'type' => self::reflectedType($property->getType()),
            'readonly' => $property->isReadOnly(),
        ];
    }

    /**
     * A type as a comparable string: fully qualified, the members of a union or an intersection sorted.
     */
    private static function astType(?Node $type): ?string
    {
        return match (true) {
            $type instanceof Identifier => $type->toString(),
            $type instanceof Name => self::resolved($type),
            $type instanceof NullableType => self::joined(['null', (string) self::astType($type->type)], '|'),
            $type instanceof UnionType => self::joined(array_values(array_map(static fn (Node $part): string => self::grouped((string) self::astType($part)), $type->types)), '|'),
            $type instanceof IntersectionType => self::joined(array_values(array_map(static fn (Node $part): string => (string) self::astType($part), $type->types)), '&'),
            default => null,
        };
    }

    /**
     * The same comparable string for a reflected type.
     */
    private static function reflectedType(?ReflectionType $type): ?string
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();

            return $type->allowsNull() && ! in_array(mb_strtolower($name), ['mixed', 'null'], true) ? self::joined(['null', $name], '|') : $name;
        }

        if ($type instanceof ReflectionUnionType) {
            return self::joined(array_values(array_map(static fn (ReflectionType $part): string => self::grouped((string) self::reflectedType($part)), $type->getTypes())), '|');
        }

        if ($type instanceof ReflectionIntersectionType) {
            return self::joined(array_values(array_map(static fn (ReflectionType $part): string => (string) self::reflectedType($part), $type->getTypes())), '&');
        }

        return null;
    }

    /**
     * @param  list<string>  $parts
     */
    private static function joined(array $parts, string $separator): string
    {
        $parts = array_values(array_unique(array_merge(...array_map(static fn (string $part): array => $separator === '|' && ! str_starts_with($part, '(') ? explode('|', $part) : [$part], $parts))));
        usort($parts, strcasecmp(...));

        return implode($separator, $parts);
    }

    /**
     * An intersection inside a union, in parentheses.
     */
    private static function grouped(string $type): string
    {
        return str_contains($type, '&') ? '(' . $type . ')' : $type;
    }

    /**
     * The statements with the import of a class among the imports, in alphabetical order when they are, else after
     * the last one; before the first other statement when there is no import.
     *
     * @param  list<Stmt>  $statements
     * @return list<Stmt>
     */
    private static function withImport(array $statements, string $imported, ?string $alias = null): array
    {
        $import = new Use_([new UseItem(new Name($imported), $alias)]);
        $position = null;
        $lastImport = null;

        foreach ($statements as $index => $statement) {
            if ($statement instanceof Use_ || $statement instanceof GroupUse) {
                $lastImport = $index;
                $name = $statement instanceof Use_ ? $statement->uses[0]->name->toString() : $statement->prefix->toString();

                if ($position === null && strcasecmp($name, $imported) > 0) {
                    $position = $index;
                }
            }
        }

        if ($position === null) {
            $position = $lastImport === null ? self::firstDeclaration($statements) : $lastImport + 1;
        }

        array_splice($statements, $position, 0, [$import]);

        return $statements;
    }

    /**
     * The index of the first statement that is not a `declare`.
     *
     * @param  list<Stmt>  $statements
     */
    private static function firstDeclaration(array $statements): int
    {
        foreach ($statements as $index => $statement) {
            if (! $statement instanceof Stmt\Declare_ && ! $statement instanceof Stmt\InlineHTML) {
                return $index;
            }
        }

        return count($statements);
    }

    /**
     * The members of the model and of the traits it keeps that Core's `User` also defines, and the first reason one
     * of them could not override Core's.
     *
     * @param  ReflectionClass<CoreUser>  $core
     * @param  array<string, int>  $coreTraits  Lowercase names of the traits Core's `User` uses.
     * @return array{overlaps: list<string>, refusal: string|null}
     */
    private function members(Class_ $class, ReflectionClass $core, array $coreTraits): array
    {
        $methods = [];
        $properties = [];

        foreach ($core->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === CoreUser::class && ! $method->isPrivate()) {
                $methods[mb_strtolower($method->getName())] = $method;
            }
        }

        foreach ($core->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() === CoreUser::class && ! $property->isPrivate()) {
                $properties[$property->getName()] = $property;
            }
        }

        $overlaps = [];
        $refusals = [];

        foreach ($class->stmts as $statement) {
            if ($statement instanceof ClassMethod && isset($methods[$statement->name->toLowerString()])) {
                if ($statement->name->toLowerString() !== 'casts' || ! UserModelMerger::startsFromParent($statement)) {
                    $overlaps[] = $statement->name->toString();
                }

                $refusals[] = self::methodRefusal($statement->name->toString(), self::astMethod($statement), $methods[$statement->name->toLowerString()]);
            } elseif ($statement instanceof Property) {
                foreach ($statement->props as $item) {
                    if (isset($properties[$item->name->toString()])) {
                        $overlaps[] = $item->name->toString();
                        $refusals[] = self::propertyRefusal($item->name->toString(), self::astProperty($statement), $properties[$item->name->toString()]);
                    }
                }
            } elseif ($statement instanceof TraitUse) {
                $refusals[] = $this->traitRefusal($statement, $coreTraits, $methods, $properties, $overlaps);
            }
        }

        $overlaps = array_values(array_unique($overlaps));
        sort($overlaps);
        $refusals = array_values(array_filter($refusals, is_string(...)));

        return ['overlaps' => $overlaps, 'refusal' => $refusals[0] ?? null];
    }

    /**
     * Check the traits of one `use` that the model keeps, and record their members Core's `User` also defines.
     *
     * @param  array<string, int>  $coreTraits
     * @param  array<string, ReflectionMethod>  $methods
     * @param  array<string, ReflectionProperty>  $properties
     * @param  list<string>  $overlaps
     */
    private function traitRefusal(TraitUse $use, array $coreTraits, array $methods, array $properties, array &$overlaps): ?string
    {
        $refusal = null;

        foreach ($use->traits as $trait) {
            $name = self::resolved($trait);

            if (isset($coreTraits[mb_strtolower($name)])) {
                if ($use->adaptations !== []) {
                    $refusal ??= sprintf('the trait use of %s, which Core\'s User already uses, has adaptations', $name);
                }

                continue;
            }

            if (! trait_exists($name)) {
                $refusal ??= sprintf('the trait %s cannot be loaded, so its members cannot be checked against Core\'s User', $name);

                continue;
            }

            $reflection = new ReflectionClass($name);

            foreach ($reflection->getMethods() as $method) {
                $core = $methods[mb_strtolower($method->getName())] ?? null;

                if ($method->isAbstract() || ! $core instanceof ReflectionMethod
                    || ($core->getFileName() === $method->getFileName() && $core->getStartLine() === $method->getStartLine())) {
                    continue;
                }

                $overlaps[] = $method->getName();
                $refusal ??= self::methodRefusal($method->getName(), self::reflectedMethod($method), $core);
            }

            foreach ($reflection->getProperties() as $property) {
                $core = $properties[$property->getName()] ?? null;

                if ($core instanceof ReflectionProperty) {
                    $overlaps[] = $property->getName();
                    $refusal ??= self::propertyRefusal($property->getName(), self::reflectedProperty($property), $core);
                }
            }
        }

        return $refusal;
    }

    /**
     * Why `CoreUser` cannot be used for Core's `User`, or null when it is free or already imports it.
     *
     * @param  array<Node>  $statements
     */
    private function aliasRefusal(array $statements, Class_ $class): ?string
    {
        if ($class->name instanceof Identifier && strcasecmp($class->name->toString(), self::ALIAS) === 0) {
            return sprintf('the class is itself named %s', self::ALIAS);
        }

        foreach ($this->imports($statements) as [$item, $prefix]) {
            $name = mb_ltrim($prefix . '\\' . $item->name->toString(), '\\');

            if (strcasecmp($item->getAlias()->toString(), self::ALIAS) === 0 && strcasecmp($name, CoreUser::class) !== 0) {
                return sprintf('%s already names %s in the file', self::ALIAS, $name);
            }
        }

        return null;
    }

    /**
     * Every class import of the source with the prefix of its group: `[item, prefix]`.
     *
     * @param  array<Node>  $statements
     * @return list<array{0: UseItem, 1: string}>
     */
    private function imports(array $statements): array
    {
        $imports = [];

        foreach ($this->finder->findInstanceOf($statements, Use_::class) as $use) {
            foreach ($use->type === Use_::TYPE_NORMAL ? $use->uses : [] as $item) {
                $imports[] = [$item, ''];
            }
        }

        foreach ($this->finder->findInstanceOf($statements, GroupUse::class) as $group) {
            foreach ($group->uses as $item) {
                if (($item->type === Use_::TYPE_UNKNOWN ? $group->type : $item->type) === Use_::TYPE_NORMAL) {
                    $imports[] = [$item, $group->prefix->toString()];
                }
            }
        }

        return $imports;
    }

    /**
     * The new statements: the class extends `CoreUser`, the traits Core's `User` uses are dropped, the members the
     * merger can merge are merged, `CoreUser` and the attributes the merge adds are imported and the imports nothing
     * references any more are removed.
     *
     * @param  array<Node>  $old
     * @param  array<Node>  $new
     * @param  array<string, int>  $coreTraits
     * @param  list<string>  $merged
     * @return array{0: array<Node>, 1: list<string>} The statements, and the import lines added.
     */
    private function rebase(array $old, array $new, Class_ $original, array $coreTraits, array $merged): array
    {
        $class = $this->finder->findFirst($new, static fn (Node $node): bool => $node instanceof Class_ && $node->getStartTokenPos() === $original->getStartTokenPos());

        if (! $class instanceof Class_) {
            throw new LogicException('The cloned statements lost the model class.');
        }

        $class->extends = new Name(self::ALIAS);
        $body = [];

        foreach ($class->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $isCore = static fn (Name $trait): bool => isset($coreTraits[mb_strtolower(self::resolved($trait))]);
                $dropped = array_values(array_filter($statement->traits, $isCore));
                $statement->traits = array_values(array_filter($statement->traits, static fn (Name $trait): bool => ! $isCore($trait)));

                if ($statement->traits === []) {
                    continue;
                }

                if ($dropped !== []) {
                    $statement->setAttribute('comments', self::withoutUseTags($statement->getComments(), $dropped));
                }
            }

            $body[] = $statement;
        }

        $class->stmts = $body;
        [$names, $imports] = $this->attributeNames($old, $class, $merged);
        $this->merger->merge($class, $merged, $names, self::resolvesTo(...));
        $referencedBefore = $this->referenced($old);
        $referencedAfter = $this->referenced($new);
        $namespace = $this->finder->findFirst($new, static fn (Node $node): bool => $node instanceof Namespace_ && $node->stmts !== [] && in_array($class, (new NodeFinder())->findInstanceOf($node->stmts, Class_::class), true));
        // Top-level and namespace statements are statements; the filter only tells the type checker so.
        $statements = array_values(array_filter($namespace instanceof Namespace_ ? $namespace->stmts : $new, static fn (Node $node): bool => $node instanceof Stmt));
        $kept = [];
        $orphaned = [];
        // Comments of removed imports that open the import block stay at its top.
        $leading = [];
        $keptImport = false;
        $imported = false;

        // A class import is kept unless the change left its alias unreferenced; function and constant imports stay.
        $keep = static function (UseItem $item, int $type) use ($referencedBefore, $referencedAfter): bool {
            $alias = $item->getAlias()->toLowerString();

            return $type !== Use_::TYPE_NORMAL || ! isset($referencedBefore[$alias]) || isset($referencedAfter[$alias]);
        };
        $importsCore = static fn (UseItem $item, string $prefix): bool => strcasecmp(mb_ltrim($prefix . '\\' . $item->name->toString(), '\\'), CoreUser::class) === 0
            && $item->getAlias()->toString() === self::ALIAS;

        foreach ($statements as $statement) {
            if (($statement instanceof Use_ && $statement->type === Use_::TYPE_NORMAL) || $statement instanceof GroupUse) {
                $prefix = $statement instanceof GroupUse ? $statement->prefix->toString() : '';
                $groupType = $statement->type;
                $statement->uses = array_values(array_filter(
                    $statement->uses,
                    static fn (UseItem $item): bool => $keep($item, $item->type === Use_::TYPE_UNKNOWN ? $groupType : $item->type),
                ));
                $imported = $imported || array_filter($statement->uses, static fn (UseItem $item): bool => $importsCore($item, $prefix)) !== [];

                if ($statement->uses === []) {
                    if ($keptImport) {
                        $orphaned = [...$orphaned, ...$statement->getComments()];
                    } else {
                        $leading = [...$leading, ...$statement->getComments()];
                    }

                    continue;
                }
            }

            $keptImport = $keptImport || $statement instanceof Use_ || $statement instanceof GroupUse;

            if ($orphaned !== []) {
                $statement->setAttribute('comments', [...$orphaned, ...$statement->getComments()]);
                $orphaned = [];
            }

            $kept[] = $statement;
        }

        $inserted = [];

        if (! $imported) {
            $kept = self::withImport($kept, CoreUser::class, self::ALIAS);
            $inserted[] = 'use ' . CoreUser::class . ' as ' . self::ALIAS . ';';
        }

        foreach ($imports as $import) {
            $kept = self::withImport($kept, $import);
            $inserted[] = 'use ' . $import . ';';
        }

        foreach ($kept as $statement) {
            if ($leading !== [] && ($statement instanceof Use_ || $statement instanceof GroupUse)) {
                $statement->setAttribute('comments', [...$leading, ...$statement->getComments()]);
                $leading = [];
            }
        }

        if ($namespace instanceof Namespace_) {
            $namespace->stmts = $kept;

            return [$new, $inserted];
        }

        return [$kept, $inserted];
    }

    /**
     * The name to write for each attribute the merge adds to the class, and the attribute classes to import: the
     * alias an import already gives the class, else its short name when nothing in the file takes it, else its
     * fully qualified name.
     *
     * @param  array<Node>  $old
     * @param  list<string>  $merged
     * @return array{0: array<string, Name>, 1: list<string>}
     */
    private function attributeNames(array $old, Class_ $class, array $merged): array
    {
        $aliases = [];

        foreach ($this->imports($old) as [$item, $prefix]) {
            $aliases[$item->getAlias()->toLowerString()] = mb_ltrim($prefix . '\\' . $item->name->toString(), '\\');
        }

        $names = [];
        $imports = [];

        foreach (UserModelMerger::ATTRIBUTES as $member => $attribute) {
            $present = array_filter($class->attrGroups, static fn (Node\AttributeGroup $group): bool => array_filter($group->attrs, static fn (Node\Attribute $item): bool => self::resolvesTo($item->name, $attribute)) !== []);

            if (! in_array($member, $merged, true) || $present !== []) {
                continue;
            }

            $alias = array_search(mb_strtolower($attribute), array_map(mb_strtolower(...), $aliases), true);
            $short = class_basename($attribute);

            if (is_string($alias)) {
                $names[$attribute] = new Name($alias);
            } elseif (! isset($aliases[mb_strtolower($short)]) && strcasecmp((string) $class->name, $short) !== 0) {
                $names[$attribute] = new Name($short);
                $imports[] = $attribute;
            } else {
                $names[$attribute] = new FullyQualified($attribute);
            }
        }

        return [$names, $imports];
    }

    /**
     * The lowercase first segments of every name the code uses outside its imports, and every word of its comments.
     *
     * @param  array<Node>  $statements
     * @return array<string, true>
     */
    private function referenced(array $statements): array
    {
        $inImports = [];

        foreach ($this->finder->find($statements, static fn (Node $node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $use) {
            foreach ($this->finder->findInstanceOf([$use], Name::class) as $name) {
                $inImports[spl_object_id($name)] = true;
            }
        }

        $referenced = [];

        foreach ($this->finder->find($statements, static fn (Node $node): bool => true) as $node) {
            if ($node instanceof Name && ! isset($inImports[spl_object_id($node)]) && ! $node->isFullyQualified()) {
                $referenced[mb_strtolower($node->getFirst())] = true;
            }

            foreach ($node->getComments() as $comment) {
                /** @var Comment $comment */
                preg_match_all('/[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*/', $comment->getText(), $words);

                foreach ($words[0] as $word) {
                    $referenced[mb_strtolower($word)] = true;
                }
            }
        }

        return $referenced;
    }
}
