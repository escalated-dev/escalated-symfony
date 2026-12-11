<?php

declare(strict_types=1);

namespace Escalated\Symfony\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Escalated\Symfony\Doctrine\UserIdType;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * One AI assist request, for the admin usage table (docs/ai-assist.md).
 *
 * The prompt and the response are stored only while the admin has
 * `ai_log_content` on, and then sealed (context {@see self::CONTENT_CONTEXT}).
 * No foreign keys: a row outlives the ticket, the connection and the user it
 * names.
 */
#[ORM\Entity]
#[ORM\Table(name: 'escalated_ai_requests')]
#[ORM\Index(columns: ['created_at'])]
class AiRequest
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_ERROR = 'error';

    /** SecretSealer context of the stored prompt and response. */
    public const CONTENT_CONTEXT = 'escalated.ai_request.content';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'user_id', type: UserIdType::NAME, nullable: true)]
    private int|string|null $userId = null;

    #[ORM\Column(name: 'ticket_id', type: Types::INTEGER, nullable: true)]
    private ?int $ticketId = null;

    #[ORM\Column(name: 'ai_connection_id', type: Types::INTEGER, nullable: true)]
    private ?int $aiConnectionId = null;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $feature = '';

    #[ORM\Column(type: Types::STRING, length: 200, nullable: true)]
    private ?string $model = null;

    #[ORM\Column(name: 'input_tokens', type: Types::INTEGER, nullable: true)]
    private ?int $inputTokens = null;

    #[ORM\Column(name: 'output_tokens', type: Types::INTEGER, nullable: true)]
    private ?int $outputTokens = null;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER, nullable: true)]
    private ?int $durationMs = null;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::STATUS_SUCCESS;

    #[ORM\Column(type: Types::STRING, length: 500, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(name: 'prompt', type: Types::TEXT, nullable: true)]
    private ?string $sealedPrompt = null;

    #[ORM\Column(name: 'response', type: Types::TEXT, nullable: true)]
    private ?string $sealedResponse = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserId(): int|string|null
    {
        return $this->userId;
    }

    public function setUserId(int|string|null $userId): self
    {
        $this->userId = $userId;

        return $this;
    }

    public function getTicketId(): ?int
    {
        return $this->ticketId;
    }

    public function setTicketId(?int $ticketId): self
    {
        $this->ticketId = $ticketId;

        return $this;
    }

    public function getAiConnectionId(): ?int
    {
        return $this->aiConnectionId;
    }

    public function setAiConnectionId(?int $aiConnectionId): self
    {
        $this->aiConnectionId = $aiConnectionId;

        return $this;
    }

    public function getFeature(): string
    {
        return $this->feature;
    }

    public function setFeature(string $feature): self
    {
        $this->feature = $feature;

        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(?string $model): self
    {
        $this->model = null === $model ? null : mb_substr($model, 0, 200);

        return $this;
    }

    public function getInputTokens(): ?int
    {
        return $this->inputTokens;
    }

    public function setInputTokens(?int $inputTokens): self
    {
        $this->inputTokens = $inputTokens;

        return $this;
    }

    public function getOutputTokens(): ?int
    {
        return $this->outputTokens;
    }

    public function setOutputTokens(?int $outputTokens): self
    {
        $this->outputTokens = $outputTokens;

        return $this;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function setDurationMs(?int $durationMs): self
    {
        $this->durationMs = $durationMs;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): self
    {
        $this->error = null === $error ? null : mb_substr($error, 0, 500);

        return $this;
    }

    #[Ignore]
    public function getSealedPrompt(): ?string
    {
        return $this->sealedPrompt;
    }

    public function setSealedPrompt(?string $sealedPrompt): self
    {
        $this->sealedPrompt = $sealedPrompt;

        return $this;
    }

    #[Ignore]
    public function getSealedResponse(): ?string
    {
        return $this->sealedResponse;
    }

    public function setSealedResponse(?string $sealedResponse): self
    {
        $this->sealedResponse = $sealedResponse;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }
}
