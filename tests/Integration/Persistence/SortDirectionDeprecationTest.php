<?php

declare(strict_types=1);

namespace Nowo\StorageKitBundle\Tests\Integration\Persistence;

use Doctrine\Deprecations\Deprecation;
use Nowo\StorageKitBundle\Command\BackfillUploaderKeysCommand;
use Nowo\StorageKitBundle\Entity\StorageProfile;
use Nowo\StorageKitBundle\PersonalData\StoredFilesPersonalDataInterface;
use Nowo\StorageKitBundle\Repository\StorageProfileRepository;
use Nowo\StorageKitBundle\Repository\StoredFileRepository;
use Nowo\StorageKitBundle\Tests\Fixtures\Users\AppUsers;
use Nowo\StorageKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\StorageKitBundle\Tests\Support\Images;
use Nowo\StorageKitBundle\Upload\ImageUploaderInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * 2.2.3: doctrine/orm 3.7+ deprecates string sort directions in `QueryBuilder::orderBy()` / `addOrderBy()`
 * (doctrine/orm#11313; hosts on 3.7.x and 3.8.x were affected); a host whose test suite fails on deprecations failed in the file purge and the GDPR erasure.
 * Every bundle query with an `ORDER BY` runs here with Doctrine deprecation tracking on, and none of them may trigger
 * that deprecation (REQ-SF-005).
 */
final class SortDirectionDeprecationTest extends KernelTestCase
{
    private const LINK = 'https://github.com/doctrine/orm/issues/11313';

    protected function setUp(): void
    {
        Deprecation::enableTrackingDeprecations();
    }

    protected function tearDown(): void
    {
        Deprecation::disable();
        parent::tearDown();
    }

    public function testNoBundleQueryPassesAStringSortDirection(): void
    {
        $kernel = $this->bootKernel(['personal_data' => ['user_provider' => AppUsers::class]], extra: static function (ContainerConfigurator $container): void {
            $container->services()->set(AppUsers::class);
        });
        $this->profile($kernel);
        $this->profile($kernel, 'acme', state: StorageProfile::STATE_RETIRED);
        $this->service($kernel, ImageUploaderInterface::class)
            ->uploadImage(new InMemoryUser('alice', null), 'board', 'b1', Images::png(4, 4), 'a.png');
        $this->entityManager($kernel)->getConnection()->executeStatement('UPDATE storage_kit_file SET uploaded_by_key = NULL');

        $profiles = $this->service($kernel, StorageProfileRepository::class);
        self::assertNotNull($profiles->activeOf(null));
        self::assertNull($profiles->targetOf(null));
        self::assertCount(1, $profiles->retiredOf('acme'));
        self::assertCount(1, $profiles->retiredUnreferenced(null, true));
        self::assertNull($profiles->configRow('missing'));

        self::assertCount(1, $this->service($kernel, StoredFileRepository::class)->uploadedBy('alice', 0, 10));

        $tester = new CommandTester((new Application($kernel))->find(BackfillUploaderKeysCommand::NAME));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        self::assertSame(1, $this->service($kernel, StoredFilesPersonalDataInterface::class)->erase('alice'));

        self::assertSame(0, Deprecation::getTriggeredDeprecations()[self::LINK] ?? 0, 'string sort direction passed to the ORM (doctrine/orm#11313)');
    }
}
