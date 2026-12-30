<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

/**
 * Reference {@see AttachmentStorageInterface} that writes to the
 * local filesystem under a configured root. Files are prefixed with
 * a UTC timestamp (with microseconds) to avoid collisions between
 * uploads with the same original filename.
 *
 * Host apps with durable cloud storage needs should implement
 * {@see AttachmentStorageInterface} themselves and inject their
 * S3 / GCS / Azure adapter into {@see AttachmentDownloader} instead
 * of using this class.
 */
final class LocalFileAttachmentStorage implements AttachmentStorageInterface
{
    private readonly string $root;

    public function __construct(string $root)
    {
        if ('' === trim($root)) {
            throw new \InvalidArgumentException('Local file storage root is required.');
        }
        if (!is_dir($root) && !mkdir($root, 0o755, true) && !is_dir($root)) {
            throw new \RuntimeException("Cannot create storage root: {$root}");
        }
        // The path is also the file's address under `storage.base_url`, so a
        // root stays as configured, except for parent segments in a full one.
        $this->root = self::isAbsolute($root) && self::hasParentSegments($root) ? (realpath($root) ?: $root) : $root;
    }

    public function name(): string
    {
        return 'local';
    }

    public function put(string $filename, string $content, string $contentType): string
    {
        // Microsecond-resolution prefix avoids collisions even under
        // rapid concurrent writes with the same original filename.
        [$usec, $sec] = explode(' ', microtime());
        $micros = (int) (((float) $usec) * 1_000_000);
        $prefix = gmdate('YmdHis', (int) $sec).'-'.str_pad((string) $micros, 6, '0', STR_PAD_LEFT);
        $storedName = "{$prefix}-{$filename}";
        $fullPath = rtrim($this->root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$storedName;

        if (false === file_put_contents($fullPath, $content)) {
            throw new \RuntimeException("Cannot write file: {$fullPath}");
        }

        return $fullPath;
    }

    /**
     * Whether an attachment's path is one put() returned, which ends in the
     * stored name with its timestamp prefix. The root is not in the database,
     * and no other path is known to be ours to delete.
     */
    public static function wrote(string $path, string $storedName): bool
    {
        $directory = substr($path, 0, -\strlen($storedName));

        return 1 === preg_match('/\A\d{14}-\d{6}-[^\/\\\\]+\z/', $storedName)
            && str_ends_with($path, $storedName)
            // A relative root may begin with parent segments.
            && !self::hasParentSegments(self::isAbsolute($path) ? $path : (string) preg_replace('/\A(?:\.\.[\/\\\\])+/', '', $path))
            && 1 === preg_match('/[\/\\\\]\z/', $directory);
    }

    public static function isAbsolute(string $path): bool
    {
        return 1 === preg_match('/\A(?:\/|\\\\|[A-Za-z]:[\/\\\\])/', $path);
    }

    private static function hasParentSegments(string $path): bool
    {
        return 1 === preg_match('/(?:\A|[\/\\\\])\.\.(?:[\/\\\\]|\z)/', $path);
    }
}
