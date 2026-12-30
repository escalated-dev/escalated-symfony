<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Newsletter;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Contact;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Entity\Newsletter\NewsletterDelivery;
use Escalated\Symfony\Entity\Newsletter\NewsletterTemplate;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class NewsletterDispatcher
{
    /** Retry delays in minutes, indexed by (attemptCount - 1). */
    private const BACKOFF_MINUTES = [1, 5, 30];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly NewsletterRenderer $renderer,
        private readonly bool $enabled = false,
        private readonly int $batchSize = 50,
        private readonly int $claimTimeoutMinutes = 10,
        private readonly float $autoPauseBounceRate = 0.05,
        private readonly int $autoPauseThreshold = 100,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function dispatchBatch(): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->reclaimStuckRows();

        $conn = $this->em->getConnection();
        // Only while its newsletter is being sent, so not once it is paused.
        $due = 'status = :pending AND (next_attempt_at IS NULL OR next_attempt_at <= :now)'
            .' AND newsletter_id IN (SELECT n.id FROM '.$this->em->getClassMetadata(Newsletter::class)->getTableName().' n WHERE n.status = :sending)';
        $now = static fn (): string => (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $ids = array_map('intval', $conn->fetchFirstColumn(
            'SELECT id FROM '.$this->deliveriesTable().' WHERE '.$due.' ORDER BY id ASC LIMIT '.$this->batchSize,
            ['pending' => 'pending', 'sending' => 'sending', 'now' => $now()],
        ));

        foreach ($ids as $id) {
            // Mailed only by the run that claims it, when runs overlap.
            $claimed = $conn->executeStatement(
                'UPDATE '.$this->deliveriesTable().' SET status = :queued, claimed_at = :claimed WHERE id = :id AND '.$due,
                ['queued' => 'queued', 'claimed' => $now(), 'id' => $id, 'pending' => 'pending', 'sending' => 'sending', 'now' => $now()],
            );
            if (1 !== (int) $claimed) {
                continue;
            }
            $d = $this->em->find(NewsletterDelivery::class, $id);
            if ($d) {
                // One planned in this run is still in memory as it was before the
                // claim, and putting it back to pending would save nothing.
                $this->em->refresh($d);
                $this->dispatchOne($d);
            }
        }

        $this->finalizeCompletedNewsletters();
        $this->checkAutoPause();
    }

    private function deliveriesTable(): string
    {
        return $this->em->getClassMetadata(NewsletterDelivery::class)->getTableName();
    }

    private function dispatchOne(NewsletterDelivery $delivery): void
    {
        try {
            $newsletter = $this->em->find(Newsletter::class, $delivery->getNewsletterId());
            $template = $newsletter && $newsletter->getTemplateId()
                ? $this->em->find(NewsletterTemplate::class, $newsletter->getTemplateId())
                : null;
            $templateArr = $template ? ['body_markdown' => $template->getBodyMarkdown(), 'theme' => $template->getTheme()] : null;
            $contact = $this->em->find(Contact::class, $delivery->getContactId());
            if (!$newsletter || !$contact) {
                return;
            }

            $html = $this->renderer->render($delivery, $newsletter, $contact, $templateArr);
            $unsub = $this->renderer->unsubscribeUrl($delivery);
            $host = parse_url($_ENV['APP_URL'] ?? 'http://localhost', PHP_URL_HOST) ?: 'localhost';

            // Build the From address via Mime\Address so the display name is
            // RFC-2047 encoded and the email is validated. Interpolating the
            // admin-supplied from-name straight into a "Name <email>" string
            // allowed header injection (a newline in the name could inject Bcc
            // and other headers).
            $email = (new Email())
                ->from(new Address($newsletter->getFromEmail(), $newsletter->getFromName() ?? ''))
                ->to($delivery->getEmailAtSend())
                ->subject($newsletter->getSubject())
                ->html($html);
            if ($newsletter->getReplyTo()) {
                $email->replyTo(new Address($newsletter->getReplyTo()));
            }
            $email->getHeaders()->addTextHeader('List-Unsubscribe', "<{$unsub}>");
            $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            $email->getHeaders()->addTextHeader('X-Escalated-Newsletter-Id', (string) $newsletter->getId());
            $email->getHeaders()->addIdHeader('Message-ID', "n-{$newsletter->getId()}-{$delivery->getTrackingToken()}@{$host}");

            $this->mailer->send($email);

            $delivery->setStatus('sent')->setSentAt(new \DateTimeImmutable())->setClaimedAt(null);
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->warning("Newsletter delivery {$delivery->getId()} failed: ".$e->getMessage());
            $attempts = $delivery->getAttemptCount() + 1;
            if ($attempts >= 3) {
                $delivery->setStatus('failed')->setFailureReason($e->getMessage())
                    ->setAttemptCount($attempts)->setClaimedAt(null)->setNextAttemptAt(null);
            } else {
                // Exponential-ish backoff: retry 1 / 5 / 30 minutes out, matching the
                // other backends. next_attempt_at gates re-pickup in dispatchBatch().
                $backoffMinutes = self::BACKOFF_MINUTES[$attempts - 1] ?? 30;
                $delivery->setStatus('pending')->setAttemptCount($attempts)->setClaimedAt(null)
                    ->setNextAttemptAt((new \DateTimeImmutable())->modify("+{$backoffMinutes} minutes"));
            }
            $this->em->flush();

            return;
        }

        // Apart from the above: the mail is out, whether it is counted or not.
        try {
            // In the database: another run may be mailing this newsletter too.
            $this->em->createQueryBuilder()
                ->update(Newsletter::class, 'n')
                ->set('n.summarySent', 'n.summarySent + 1')
                ->where('n.id = :id')
                ->setParameter('id', $newsletter->getId())
                ->getQuery()
                ->execute();
        } catch (\Throwable $e) {
            $this->logger->warning("Newsletter delivery {$delivery->getId()} was sent but not counted: ".$e->getMessage());
        }
    }

    private function reclaimStuckRows(): void
    {
        $cutoff = (new \DateTimeImmutable())->modify("-{$this->claimTimeoutMinutes} minutes")->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement(
            'UPDATE '.$this->deliveriesTable().' SET status = :ns, claimed_at = NULL WHERE status = :s AND claimed_at < :cutoff',
            ['ns' => 'pending', 's' => 'queued', 'cutoff' => $cutoff],
        );
    }

    private function finalizeCompletedNewsletters(): void
    {
        $sending = $this->em->getRepository(Newsletter::class)->findBy(['status' => 'sending']);
        foreach ($sending as $n) {
            $remaining = (int) $this->em->createQueryBuilder()
                ->from(NewsletterDelivery::class, 'd')
                ->select('COUNT(d.id)')
                ->where('d.newsletterId = :id AND d.status IN (:s)')
                ->setParameter('id', $n->getId())
                ->setParameter('s', ['pending', 'queued'])
                ->getQuery()->getSingleScalarResult();
            if (0 === $remaining) {
                $n->setStatus('sent');
                if (!$n->getSentAt()) {
                    $n->setSentAt(new \DateTimeImmutable());
                }
                $this->em->flush();
            }
        }
    }

    private function checkAutoPause(): void
    {
        foreach ($this->em->getRepository(Newsletter::class)->findBy(['status' => 'sending']) as $n) {
            $total = (int) $this->em->createQueryBuilder()
                ->from(NewsletterDelivery::class, 'd')->select('COUNT(d.id)')
                ->where('d.newsletterId = :id AND d.status IN (:s)')
                ->setParameter('id', $n->getId())
                ->setParameter('s', ['sent', 'bounced', 'complained', 'failed'])
                ->getQuery()->getSingleScalarResult();
            if ($total < $this->autoPauseThreshold) {
                continue;
            }
            $bounced = (int) $this->em->createQueryBuilder()
                ->from(NewsletterDelivery::class, 'd')->select('COUNT(d.id)')
                ->where('d.newsletterId = :id AND d.status = :s')
                ->setParameter('id', $n->getId())->setParameter('s', 'bounced')
                ->getQuery()->getSingleScalarResult();
            if ($total > 0 && $bounced / $total >= $this->autoPauseBounceRate) {
                $n->setStatus('paused');
                $this->em->flush();
                $this->logger->warning("Newsletter {$n->getId()} auto-paused: {$bounced}/{$total} bounced");
            }
        }
    }
}
