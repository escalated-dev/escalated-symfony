<?php

declare(strict_types=1);

namespace Escalated\Symfony\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'escalated_extension_codes')]
class ExtensionCode
{
    #[ORM\Column]
    public bool $used = false;

    #[ORM\Column(name: 'token_id', nullable: true)]
    public ?int $tokenId = null;

    #[ORM\Column(name: 'expires_at')]
    public \DateTimeImmutable $expiresAt;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 64)]
        public string $digest,
        #[ORM\Column(name: 'user_id')]
        public string $userId,
        #[ORM\Column(name: 'redirect_uri')]
        public string $redirectUri,
        #[ORM\Column(length: 43)]
        public string $challenge,
        #[ORM\Column(name: 'extension_id', length: 32)]
        public string $extensionId,
        #[ORM\Column(name: 'client_name', length: 64)]
        public string $clientName,
    ) {
        $this->expiresAt = new \DateTimeImmutable('+60 seconds');
    }
}
