<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/** What a provider returned for one completion. */
final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?string $model = null,
    ) {
    }
}
