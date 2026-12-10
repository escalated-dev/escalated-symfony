<?php

declare(strict_types=1);

namespace Escalated\Symfony\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An AI assist provider connection (docs/ai-assist.md): a provider account
 * and a model, added by an admin.
 *
 * The API key is stored sealed ({@see \Escalated\Symfony\Security\SecretSealer},
 * context {@see self::KEY_CONTEXT}) and never serialized; the admin page
 * learns only whether one is set.
 */
#[ORM\Entity]
#[ORM\Table(name: 'escalated_ai_connections')]
#[ORM\HasLifecycleCallbacks]
class AiConnection
{
    public const DRIVER_OPENAI_COMPATIBLE = 'openai_compatible';
    public const DRIVER_ANTHROPIC = 'anthropic';
    public const DRIVERS = [self::DRIVER_OPENAI_COMPATIBLE, self::DRIVER_ANTHROPIC];

    /** SecretSealer context of the API key. */
    public const KEY_CONTEXT = 'escalated.ai_connection.api_key';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 100)]
    private string $name = '';

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $driver = self::DRIVER_OPENAI_COMPATIBLE;

    #[ORM\Column(name: 'base_url', type: Types::STRING, length: 500)]
    private string $baseUrl = '';

    /** Sealed ciphertext, so longer than any provider key. */
    #[ORM\Column(name: 'api_key', type: Types::TEXT, nullable: true)]
    private ?string $sealedApiKey = null;

    #[ORM\Column(type: Types::STRING, length: 200)]
    private string $model = '';

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function setDriver(string $driver): self
    {
        $this->driver = $driver;

        return $this;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function setBaseUrl(string $baseUrl): self
    {
        $this->baseUrl = $baseUrl;

        return $this;
    }

    /** The sealed key, only for {@see \Escalated\Symfony\Service\Ai\AiConnections}; never serialized. */
    #[Ignore]
    public function getSealedApiKey(): ?string
    {
        return $this->sealedApiKey;
    }

    public function setSealedApiKey(?string $sealedApiKey): self
    {
        $this->sealedApiKey = '' === $sealedApiKey ? null : $sealedApiKey;

        return $this;
    }

    public function hasApiKey(): bool
    {
        return null !== $this->sealedApiKey && '' !== $this->sealedApiKey;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): self
    {
        $this->model = $model;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * The shape the admin page receives. Never includes the key.
     *
     * @return array{id: int|null, name: string, driver: string, base_url: string, model: string, is_active: bool, api_key_set: bool}
     */
    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => $this->baseUrl,
            'model' => $this->model,
            'is_active' => $this->isActive,
            'api_key_set' => $this->hasApiKey(),
        ];
    }
}
