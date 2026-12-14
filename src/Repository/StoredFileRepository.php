<?php

declare(strict_types=1);

namespace Nowo\StorageKitBundle\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Nowo\StorageKitBundle\Context\FileContexts;
use Nowo\StorageKitBundle\Doctrine\SortOrder;
use Nowo\StorageKitBundle\Doctrine\StorageEntityManager;
use Nowo\StorageKitBundle\Download\FileRangeDeliveryInterface;
use Nowo\StorageKitBundle\Download\FileReaderInterface;
use Nowo\StorageKitBundle\Entity\StorageProfile;
use Nowo\StorageKitBundle\Entity\StoredFile;
use Nowo\StorageKitBundle\Entity\StoredFileReference;
use Nowo\StorageKitBundle\Identifier\ExactIdentifier;
use Nowo\StorageKitBundle\PersonalData\UploaderIdentity;
use Nowo\StorageKitBundle\Upload\FileVariantWriterInterface;

use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;

/**
 * Queries of {@see StoredFile}. Every list is bounded.
 */
final readonly class StoredFileRepository
{
    /** A canonical public id (lower-case RFC 4122 UUID). */
    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** Files resolved by one {@see self::byUuids()} call at most (a text's images). */
    public const UUIDS_LIMIT = 200;

    /**
     * Dependencies and configuration.
     */
    public function __construct(
        private StorageEntityManager $entityManager,
    ) {
    }

    /**
     * A file by public id.
     */
    public function findOneByUuid(string $uuid): ?StoredFile
    {
        return $this->entityManager->manager()->getRepository(StoredFile::class)->findOneBy(['uuid' => $uuid]);
    }

    /**
     * 2.2: the file with exactly that public id (a canonical lower-case UUID), stored in exactly that context and not
     * expired; null otherwise. The context is compared on a DBAL read first and again with `===` on the loaded row
     * (REQ-SEC-006, no SQL collation decides), so a file of another context is never loaded (audit QJ-I2) and a
     * look-alike id never matches: `ABC` is not `abc`, and an upper-case UUID is not the stored one. For the ports that
     * take a context ({@see FileVariantWriterInterface}, {@see FileReaderInterface}, {@see FileRangeDeliveryInterface}).
     */
    public function findInContext(string $uuid, string $contextType, string $contextId): ?StoredFile
    {
        if (preg_match(self::UUID, $uuid) !== 1 || !FileContexts::isType($contextType) || !FileContexts::isId($contextId)) {
            return null;
        }
        $row = $this->entityManager->connection()->fetchAssociative(
            'SELECT context_type, context_id FROM ' . $this->entityManager->table(StoredFile::class) . ' WHERE uuid = ?',
            [$uuid],
        );
        if ($row === false || !ExactIdentifier::same($row['context_type'], $contextType) || !ExactIdentifier::same($row['context_id'], $contextId)) {
            return null;
        }
        $file = $this->findOneByUuid($uuid);

        return $file instanceof StoredFile && $file->getUuid() === $uuid && $file->getContextType() === $contextType && $file->getContextId() === $contextId && !$file->isExpired() ? $file : null;
    }

    /**
     * Files by public id with their profile, in one query (the first {@see self::UUIDS_LIMIT} ids).
     *
     * @param list<string> $uuids
     *
     * @return array<string, StoredFile> uuid => file
     */
    public function byUuids(array $uuids): array
    {
        $uuids = array_slice(array_values(array_unique($uuids)), 0, self::UUIDS_LIMIT);
        if ($uuids === []) {
            return [];
        }
        $files = [];
        foreach ($this->entityManager->manager()->createQueryBuilder()
            ->select('f', 'p')
            ->from(StoredFile::class, 'f')
            ->innerJoin('f.profile', 'p')
            ->andWhere('f.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids)
            ->getQuery()
            ->getResult() as $file) {
            assert($file instanceof StoredFile);
            $files[$file->getUuid()] = $file;
        }

        return $files;
    }

    /**
     * Bytes stored (originals and variants) for usage owners.
     *
     * Byte for byte since 1.5.3 (REQ-SEC-006): the rows are filtered and grouped with an exact SQL expression and each
     * group is re-checked with `===`, so `Acme`, `acmé` or `acme ` never count against `acme` on a case-, accent- or
     * trailing-space-insensitive collation.
     *
     * @param list<string> $owners
     */
    public function bytesFor(array $owners): int
    {
        $owners = array_values(array_unique(array_map(strval(...), $owners)));
        if ($owners === []) {
            return 0;
        }
        $connection = $this->entityManager->connection();
        $exact      = ExactIdentifier::sql($connection->getDatabasePlatform(), 'owner');
        $bytes      = 0;
        foreach ($connection->fetchAllAssociative(
            'SELECT ' . $exact . ' AS owner_key, COALESCE(SUM(total_bytes), 0) AS bytes FROM ' . $this->entityManager->table(StoredFile::class)
            . ' WHERE owner IN (?) AND ' . $exact . ' IN (?) GROUP BY ' . $exact,
            [$owners, $owners],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        ) as $row) {
            if (is_scalar($row['owner_key']) && in_array((string) $row['owner_key'], $owners, true)) {
                $bytes += (int) $row['bytes'];
            }
        }

        return $bytes;
    }

    /**
     * A page of the files a user uploaded (keyset by id), each with whether a text points at it.
     *
     * Without `$userKey`, the files whose stored user identifier is `$userIdentifier`. With it, the files stored with
     * that stable key plus the files stored without a key (before 1.2.0, or by a user without one) under
     * `$userIdentifier`; a file stored with another key is never matched by identifier (the identifier may have been
     * given to someone else since).
     *
     * Since 1.5.2 every row the SQL returns is matched again with `===` ({@see UploaderIdentity::matches()}): on a
     * case-, accent- or trailing-space-insensitive collation `Alice`, `álice` and `alice ` are not `alice`. A page may
     * then hold fewer than `$limit` files; it is empty only when no file after `$afterId` matches.
     *
     * @return list<array{file: StoredFile, referenced: bool}>
     */
    public function uploadedBy(string $userIdentifier, int $afterId, int $limit, ?string $userKey = null): array
    {
        $files = [];
        do {
            $rows = $this->uploaderQuery('f', $userIdentifier, $afterId, $limit, $userKey)->getQuery()->getResult();
            foreach ($rows as $row) {
                assert(is_array($row) && $row[0] instanceof StoredFile);
                $file    = $row[0];
                $afterId = (int) $file->getId();
                if (UploaderIdentity::matches($file->getUploadedBy(), $file->getUploadedByKey(), $userIdentifier, $userKey)) {
                    $files[] = ['file' => $file, 'referenced' => (int) $row['refs'] > 0];
                }
            }
            // A full page of look-alikes only: read on, an empty page would end the caller's walk.
        } while ($files === [] && count($rows) === $limit);

        return $files;
    }

    /**
     * The same page as {@see self::uploadedBy()} (same match, keyset, order and `===` re-check), as identifiers only
     * (1.5): no entity is loaded into the entity manager, for the DBAL erasure.
     *
     * @return list<array{id: int, referenced: bool}>
     */
    public function uploadedIdsBy(string $userIdentifier, int $afterId, int $limit, ?string $userKey = null): array
    {
        $files = [];
        do {
            $rows = $this->uploaderQuery('f.id AS id, f.uploadedBy AS uploadedBy, f.uploadedByKey AS uploadedByKey', $userIdentifier, $afterId, $limit, $userKey)->getQuery()->getScalarResult();
            foreach ($rows as $row) {
                assert(is_array($row));
                $afterId = (int) $row['id'];
                if (UploaderIdentity::matches($this->nullableString($row['uploadedBy']), $this->nullableString($row['uploadedByKey']), $userIdentifier, $userKey)) {
                    $files[] = ['id' => $afterId, 'referenced' => (int) $row['refs'] > 0];
                }
            }
        } while ($files === [] && count($rows) === $limit);

        return $files;
    }

    /**
     * The SQL pre-filter of {@see self::uploadedBy()} / {@see self::uploadedIdsBy()} (re-checked in PHP).
     */
    private function uploaderQuery(string $select, string $userIdentifier, int $afterId, int $limit, ?string $userKey): QueryBuilder
    {
        $query = $this->entityManager->manager()->createQueryBuilder()
            ->select($select)
            ->addSelect('(SELECT COUNT(r.id) FROM ' . StoredFileReference::class . ' r WHERE r.file = f) AS refs')
            ->from(StoredFile::class, 'f')
            ->andWhere('f.id > :after')
            ->setParameter('user', $userIdentifier)
            ->setParameter('after', $afterId)
            ->orderBy('f.id', SortOrder::ascending())
            ->setMaxResults($limit);
        if ($userKey === null || $userKey === '') {
            $query->andWhere('f.uploadedBy = :user');
        } else {
            $query->andWhere('f.uploadedByKey = :key OR (f.uploadedByKey IS NULL AND f.uploadedBy = :user)')
                ->setParameter('key', $userKey);
        }

        return $query;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * What a profile holds (Storage page usage).
     *
     * @return array{files: int, bytes: int}
     */
    public function usageOf(StorageProfile $profile): array
    {
        /** @var array{files: int|string, bytes: int|string|null} $row */
        $row = $this->entityManager->manager()->createQueryBuilder()
            ->select('COUNT(f.id) AS files', 'COALESCE(SUM(f.totalBytes), 0) AS bytes')
            ->from(StoredFile::class, 'f')
            ->andWhere('f.profile = :profile')
            ->setParameter('profile', $profile)
            ->getQuery()
            ->getSingleResult();

        return ['files' => (int) $row['files'], 'bytes' => (int) $row['bytes']];
    }
}
