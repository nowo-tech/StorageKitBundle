<?php

declare(strict_types=1);

namespace Nowo\StorageKitBundle\Doctrine;

use Doctrine\ORM\QueryBuilder;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use SortDirection;

/**
 * The sort direction given to {@see QueryBuilder::orderBy()} (2.2.3): doctrine/orm 3.8 deprecates the strings `'ASC'` /
 * `'DESC'` there (doctrine/orm#11313) in favour of the PHP 8.6 `\SortDirection` enum (polyfilled by
 * symfony/polyfill-php86, which doctrine/orm requires since 3.7; 3.7 accepts the enum without deprecating the strings),
 * while doctrine/orm 3.3 – 3.6 only accept the strings. The enum is returned when the installed query builder declares
 * it, the string otherwise (REQ-SF-005 / REQ-BC-001: no deprecation on the newest ORM, no floor raise).
 *
 * Stateless (static methods only, no memo: the check is a reflection of one parameter, next to a database query).
 *
 * @internal
 */
final class SortOrder
{
    /**
     * @param class-string $builder the query builder whose `orderBy()` receives the direction (tests pass another one)
     */
    public static function ascending(string $builder = QueryBuilder::class): SortDirection|string
    {
        return self::acceptsEnum($builder) ? SortDirection::Ascending : 'ASC';
    }

    /**
     * @param class-string $builder the query builder whose `orderBy()` receives the direction (tests pass another one)
     */
    public static function descending(string $builder = QueryBuilder::class): SortDirection|string
    {
        return self::acceptsEnum($builder) ? SortDirection::Descending : 'DESC';
    }

    /**
     * Whether the second parameter of `$builder::orderBy()` declares `\SortDirection`.
     *
     * @param class-string $builder
     */
    public static function acceptsEnum(string $builder): bool
    {
        $type  = (new ReflectionParameter([$builder, 'orderBy'], 1))->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $named) {
            if ($named instanceof ReflectionNamedType && $named->getName() === SortDirection::class) {
                return true;
            }
        }

        return false;
    }
}
