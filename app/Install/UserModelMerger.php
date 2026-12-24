<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use PhpParser\Comment\Doc;
use PhpParser\Modifiers;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;

/**
 * Merges the members of the application's `User` model that Core's `User` also defines, so that the rebased model
 * keeps Core's values and adds its own instead of replacing them.
 *
 * A `$fillable` or `$hidden` property whose default is a non-empty list of strings becomes, or joins, a `#[Fillable]`
 * or `#[Hidden]` class attribute, which Laravel merges with the parent's property. An empty list is not merged: it
 * says that nothing is mass-assignable or hidden, and merged it would become Core's list. A `casts()` whose body is a single
 * `return [...]`, and a `$casts` property with an array default, become one `casts()` that returns
 * `[...parent::casts(), ...]`: the property's items, then the method's, so the model's own casts still win. Anything
 * else is left for the patcher to report.
 */
final readonly class UserModelMerger
{
    /**
     * The attribute class each mergeable property becomes.
     */
    public const array ATTRIBUTES = ['fillable' => Fillable::class, 'hidden' => Hidden::class];

    /**
     * Whether a `casts()` already starts from the parent's casts.
     */
    public static function startsFromParent(ClassMethod $method): bool
    {
        $array = self::returnedArray($method);
        $first = $array instanceof Array_ ? $array->items[0] ?? null : null;

        return $first instanceof ArrayItem && $first->unpack && $first->value instanceof StaticCall
            && $first->value->class instanceof Name && $first->value->class->toLowerString() === 'parent'
            && $first->value->name instanceof Identifier && $first->value->name->toLowerString() === 'casts';
    }

    /**
     * The members of the model this class can merge with Core's: `casts`, `fillable` and `hidden`, sorted.
     *
     * @param  callable(Name, string): bool  $resolvesTo  Whether a name in the source stands for the given class.
     * @return list<string>
     */
    public function mergeable(Class_ $class, callable $resolvesTo): array
    {
        $merged = [];

        if ($this->castsMergeable($class)) {
            $merged[] = 'casts';
        }

        foreach (self::ATTRIBUTES as $member => $attribute) {
            $property = self::property($class, $member);

            // An empty list says that nothing is mass-assignable, or nothing hidden: merged, it would become Core's
            // list, so it is left for the patcher to report.
            if ($property instanceof Property && ! in_array(self::columns($property), [null, []], true) && self::attributeArray($class, $attribute, $resolvesTo) !== false) {
                $merged[] = $member;
            }
        }

        return $merged;
    }

    /**
     * Merge the given members of the cloned class, as `mergeable()` named them.
     *
     * @param  list<string>  $members
     * @param  array<string, Name>  $names  The name to write for each attribute class.
     * @param  callable(Name, string): bool  $resolvesTo
     */
    public function merge(Class_ $class, array $members, array $names, callable $resolvesTo): void
    {
        foreach (self::ATTRIBUTES as $member => $attribute) {
            $property = self::property($class, $member);

            if (! in_array($member, $members, true) || ! $property instanceof Property) {
                continue;
            }

            $columns = self::columns($property) ?? [];
            $existing = self::attributeArray($class, $attribute, $resolvesTo);

            if ($existing instanceof Array_) {
                $present = array_map(static fn (ArrayItem $item): string => $item->value instanceof String_ ? $item->value->value : '', $existing->items);

                foreach (array_diff($columns, $present) as $column) {
                    $existing->items[] = new ArrayItem(new String_($column));
                }
            } else {
                $class->attrGroups[] = new AttributeGroup([new Attribute($names[$attribute], [
                    new Arg(new Array_(array_map(static fn (string $column): ArrayItem => new ArrayItem(new String_($column)), $columns), ['kind' => Array_::KIND_SHORT])),
                ])]);
            }

            $class->stmts = array_values(array_filter($class->stmts, static fn (object $statement): bool => $statement !== $property));
        }

        if (in_array('casts', $members, true)) {
            $this->mergeCasts($class);
        }
    }

    /**
     * The property statement that declares only this property, or null.
     */
    private static function property(Class_ $class, string $name): ?Property
    {
        foreach ($class->stmts as $statement) {
            if ($statement instanceof Property) {
                foreach ($statement->props as $item) {
                    if ($name === $item->name->toString()) {
                        return $statement;
                    }
                }
            }
        }

        return null;
    }

    private static function method(Class_ $class, string $name): ?ClassMethod
    {
        foreach ($class->stmts as $statement) {
            if ($statement instanceof ClassMethod && $name === $statement->name->toLowerString()) {
                return $statement;
            }
        }

        return null;
    }

    /**
     * The array literal of a property that declares it alone and is not static, or null.
     */
    private static function propertyArray(Property $property): ?Array_
    {
        $default = count($property->props) === 1 && ! $property->isStatic() && $property->hooks === [] ? $property->props[0]->default : null;

        return $default instanceof Array_ ? $default : null;
    }

    /**
     * The strings a property lists, or null when it is not a list of string literals.
     *
     * @return list<string>|null
     */
    private static function columns(Property $property): ?array
    {
        $array = self::propertyArray($property);

        return $array instanceof Array_ ? self::strings($array) : null;
    }

    /**
     * @return list<string>|null
     */
    private static function strings(Array_ $array): ?array
    {
        $strings = [];

        foreach ($array->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef || ! $item->value instanceof String_) {
                return null;
            }

            $strings[] = $item->value->value;
        }

        return $strings;
    }

    /**
     * The list the class attribute holds: null when the class has no such attribute, false when it cannot be merged
     * into: it is repeated or does not take a single list of string literals.
     *
     * @param  callable(Name, string): bool  $resolvesTo
     */
    private static function attributeArray(Class_ $class, string $attribute, callable $resolvesTo): Array_|false|null
    {
        $found = [];

        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $item) {
                if ($resolvesTo($item->name, $attribute)) {
                    $found[] = $item;
                }
            }
        }

        if ($found === []) {
            return null;
        }

        $args = count($found) === 1 ? $found[0]->args : [];
        $array = count($args) === 1 && $args[0]->name === null && ! $args[0]->unpack ? $args[0]->value : null;

        return $array instanceof Array_ && self::strings($array) !== null ? $array : false;
    }

    private static function returnedArray(ClassMethod $method): ?Array_
    {
        $statements = $method->stmts ?? [];

        return count($statements) === 1 && $statements[0] instanceof Return_ && $statements[0]->expr instanceof Array_ ? $statements[0]->expr : null;
    }

    private static function parentCasts(): ArrayItem
    {
        return new ArrayItem(new StaticCall(new Name('parent'), new Identifier('casts')), null, false, [], true);
    }

    private function castsMergeable(Class_ $class): bool
    {
        $method = self::method($class, 'casts');
        $property = self::property($class, 'casts');

        if ($property instanceof Property && ! self::propertyArray($property) instanceof Array_) {
            return false;
        }

        if ($method instanceof ClassMethod) {
            return ! self::startsFromParent($method) && self::returnedArray($method) instanceof Array_;
        }

        return $property instanceof Property;
    }

    private function mergeCasts(Class_ $class): void
    {
        $method = self::method($class, 'casts');
        $property = self::property($class, 'casts');
        $inherited = $property instanceof Property ? self::propertyArray($property)->items ?? [] : [];
        $returned = $method instanceof ClassMethod ? self::returnedArray($method) : null;

        if ($returned instanceof Array_) {
            $returned->items = [self::parentCasts(), ...$inherited, ...$returned->items];
        }

        if (! $property instanceof Property) {
            return;
        }

        $body = [];

        foreach ($class->stmts as $statement) {
            if ($statement !== $property) {
                $body[] = $statement;
            } elseif (! $method instanceof ClassMethod) {
                $body[] = new ClassMethod('casts', [
                    'flags' => Modifiers::PROTECTED,
                    'returnType' => new Identifier('array'),
                    'stmts' => [new Return_(new Array_([self::parentCasts(), ...$inherited], ['kind' => Array_::KIND_SHORT, UserModelPrinter::MULTILINE => true]))],
                ], ['comments' => [new Doc("/**\n * Get the attributes that should be cast, Core's first.\n *\n * @return array<string, string>\n */")]]);
            }
        }

        $class->stmts = $body;
    }
}
