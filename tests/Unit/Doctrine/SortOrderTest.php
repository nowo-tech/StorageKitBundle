<?php

declare(strict_types=1);

namespace Nowo\StorageKitBundle\Tests\Unit\Doctrine;

use Doctrine\ORM\QueryBuilder;
use Nowo\StorageKitBundle\Doctrine\SortOrder;
use PHPUnit\Framework\TestCase;
use SortDirection;

/**
 * 2.2.3: the enum for a query builder that declares `\SortDirection` (doctrine/orm >= 3.7, no deprecation on 3.8), the
 * strings for one that does not (doctrine/orm 3.3 – 3.6).
 */
final class SortOrderTest extends TestCase
{
    public function testTheInstalledOrmGetsTheEnum(): void
    {
        self::assertTrue(SortOrder::acceptsEnum(QueryBuilder::class));
        self::assertSame(SortDirection::Ascending, SortOrder::ascending());
        self::assertSame(SortDirection::Descending, SortOrder::descending());
    }

    public function testAnOrmWithoutTheEnumGetsTheStrings(): void
    {
        // The `orderBy()` signature of doctrine/orm 3.3 – 3.6.
        $legacy = (new class {
            public function orderBy(string $sort, ?string $order = null): static
            {
                return $this;
            }
        })::class;

        self::assertFalse(SortOrder::acceptsEnum($legacy));
        self::assertSame('ASC', SortOrder::ascending($legacy));
        self::assertSame('DESC', SortOrder::descending($legacy));
    }

    public function testASingleNamedTypeIsRecognisedAndNoTypeIsNotTheEnum(): void
    {
        $enumOnly = (new class {
            public function orderBy(string $sort, SortDirection $order = SortDirection::Ascending): static
            {
                return $this;
            }
        })::class;
        $untyped = (new class {
            /**
             * @param mixed $order
             */
            public function orderBy(string $sort, $order = null): static
            {
                return $this;
            }
        })::class;

        self::assertTrue(SortOrder::acceptsEnum($enumOnly));
        self::assertFalse(SortOrder::acceptsEnum($untyped));
    }
}
