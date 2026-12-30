<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Attachment;
use Escalated\Symfony\Mail\Inbound\LocalFileAttachmentStorage;
use Escalated\Symfony\Mail\Inbound\RemovableAttachmentStorageInterface;

/**
 * Deletes attachments with their files. A file another attachment uses stays,
 * and so does one this bundle cannot reach: on a disk without a
 * {@see RemovableAttachmentStorageInterface}, or stored by the host itself.
 */
class AttachmentRemover
{
    public const DELETED = 'deleted';
    /** The row is gone, its file is not: no storage here can delete it. */
    public const FILE_LEFT = 'file_left';
    /** Nothing changed: deleting the file failed. */
    public const FAILED = 'failed';

    /**
     * @param iterable<RemovableAttachmentStorageInterface> $storages
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly iterable $storages = [],
        private readonly ?string $projectDir = null,
    ) {
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, self::DELETED|self::FILE_LEFT|self::FAILED> by id
     */
    public function remove(array $ids): array
    {
        $outcomes = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->rows('id', $chunk);
            // How many attachments use each file, looked up once per batch.
            // Imported attachments may have no file, so no path.
            $uses = array_count_values(array_map(
                self::file(...),
                $this->rows('path', array_values(array_diff(array_unique(array_column($rows, 'path')), ['']))),
            ));

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $file = self::file($row);
                $outcomes[$id] = self::DELETED;
                if ('' !== $row['path'] && 1 === $uses[$file]) {
                    try {
                        $outcomes[$id] = $this->deleteFile($row['disk'], $row['path'], $row['name']) ? self::DELETED : self::FILE_LEFT;
                    } catch (\Throwable) {
                        $outcomes[$id] = self::FAILED;
                        continue;
                    }
                }

                $this->em->createQueryBuilder()->delete(Attachment::class, 'a')->where('a.id = :id')->setParameter('id', $id)->getQuery()->execute();
                if ('' !== $row['path']) {
                    --$uses[$file];
                }
            }
        }

        return $outcomes;
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<array{id: int, disk: string, path: string, name: string}>
     */
    private function rows(string $field, array $values): array
    {
        if ([] === $values) {
            return [];
        }

        return $this->em->createQueryBuilder()
            ->select('a.id AS id', 'a.disk AS disk', 'a.path AS path', 'a.storedFilename AS name')
            ->from(Attachment::class, 'a')
            ->where("a.{$field} IN (:values)")
            ->setParameter('values', $values)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Compared here because a database may ignore letter case.
     *
     * @param array{disk: string, path: string} $row
     */
    private static function file(array $row): string
    {
        return $row['disk'].':'.$row['path'];
    }

    /** Whether something here could delete the file. */
    private function deleteFile(string $disk, string $path, string $storedName): bool
    {
        foreach ($this->storages as $storage) {
            if ($storage->name() === $disk) {
                $storage->delete($path);

                return true;
            }
        }

        if ('local' !== $disk || !LocalFileAttachmentStorage::wrote($path, $storedName)) {
            return false;
        }
        $path = $this->locate($path);
        if (null === $path) {
            return false;
        }
        clearstatcache(true, $path);
        if (is_file($path) ? !@unlink($path) : !self::isMissing($path)) {
            throw new \RuntimeException("Cannot delete file: {$path}");
        }

        return true;
    }

    /**
     * The full path of a stored one, or null when its directory is nowhere to
     * be found. A relative storage root is relative to where PHP ran: the
     * public directory for a web request, usually the project for a command.
     */
    private function locate(string $path): ?string
    {
        if (LocalFileAttachmentStorage::isAbsolute($path)) {
            return $path;
        }
        $directories = array_filter([(string) getcwd(), (string) $this->projectDir, null === $this->projectDir ? '' : $this->projectDir.'/public']);
        $paths = array_map(static fn (string $directory): string => $directory.'/'.$path, $directories);
        clearstatcache();
        foreach ($paths as $full) {
            if (is_file($full)) {
                return $full;
            }
        }
        foreach ($paths as $full) {
            if (is_dir(\dirname($full))) {
                return $full;
            }
        }

        return null;
    }

    /**
     * Whether the file is known to be gone, not merely out of reach: its
     * directory can be read and entered, and nothing by its name is there.
     */
    private static function isMissing(string $path): bool
    {
        $directory = \dirname($path);

        return is_readable($directory) && is_dir($directory.'/.') && !file_exists($path);
    }
}
