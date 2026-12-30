<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

/**
 * A storage that can also delete what it stored, so `escalated:purge-expired`
 * removes the files with the attachment rows. An autoconfigured service is
 * found by itself; {@see LocalFileAttachmentStorage} files need none.
 */
interface RemovableAttachmentStorageInterface extends AttachmentStorageInterface
{
    /**
     * Delete the file put() returned this path for. A file that is already
     * gone is not an error.
     *
     * @throws \Throwable when the file is still there; the purge tries again on its next run
     */
    public function delete(string $path): void;
}
