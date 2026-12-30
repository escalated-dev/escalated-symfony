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
    ) {
    }

    /** @return self::DELETED|self::FILE_LEFT|self::FAILED */
    public function remove(int $id): string
    {
        $row = $this->em->createQueryBuilder()
            ->select('a.disk AS disk', 'a.path AS path', 'a.storedFilename AS name')
            ->from(Attachment::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
        if (null === $row) {
            return self::DELETED;
        }

        $outcome = self::DELETED;
        if ('' !== $row['path'] && !$this->isShared($id, $row['disk'], $row['path'])) {
            try {
                $outcome = $this->deleteFile($row['disk'], $row['path'], $row['name']) ? self::DELETED : self::FILE_LEFT;
            } catch (\Throwable) {
                return self::FAILED;
            }
        }

        $this->em->createQueryBuilder()->delete(Attachment::class, 'a')->where('a.id = :id')->setParameter('id', $id)->getQuery()->execute();

        return $outcome;
    }

    private function isShared(int $id, string $disk, string $path): bool
    {
        $others = $this->em->createQueryBuilder()
            ->select('a.disk AS disk', 'a.path AS path')
            ->from(Attachment::class, 'a')
            ->where('a.path = :path')
            ->andWhere('a.id <> :id')
            ->setParameter('path', $path)
            ->setParameter('id', $id)
            ->getQuery()
            ->getArrayResult();

        // Compared here because a database may ignore letter case.
        return \in_array(['disk' => $disk, 'path' => $path], $others, true);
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
        if (is_file($path) && !@unlink($path)) {
            throw new \RuntimeException("Cannot delete file: {$path}");
        }

        return true;
    }
}
