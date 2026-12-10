<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/** A provider's HTTP response. */
final class AiResponse
{
    private mixed $decoded = null;
    private bool $isDecoded = false;

    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function json(?string $path = null): mixed
    {
        if (!$this->isDecoded) {
            try {
                $this->decoded = json_decode($this->body, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->decoded = null;
            }
            $this->isDecoded = true;
        }

        return null === $path ? $this->decoded : self::path($this->decoded, $path);
    }

    /** Laravel's data_get for arrays: `a.0.b`. */
    public static function path(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (!\is_array($data) || !\array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }

        return $data;
    }
}
