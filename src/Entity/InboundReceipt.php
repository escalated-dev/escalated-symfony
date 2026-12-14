<?php

declare(strict_types=1);

namespace Escalated\Symfony\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Schema for the delivery log written through DBAL by InboundEmailService. */
#[ORM\Entity]
#[ORM\Table(name: 'escalated_inbound_receipts')]
class InboundReceipt
{
    #[ORM\Id]
    #[ORM\Column(name: 'delivery_key', length: 64)]
    private string $deliveryKey;

    #[ORM\Column(length: 32)]
    private string $outcome;

    #[ORM\Column(name: 'ticket_id', nullable: true)]
    private ?int $ticketId = null;

    #[ORM\Column(name: 'reply_id', nullable: true)]
    private ?int $replyId = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $reason = null;
}
