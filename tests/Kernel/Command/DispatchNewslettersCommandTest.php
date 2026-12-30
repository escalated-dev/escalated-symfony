<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Command;

use Escalated\Symfony\Command\DispatchNewslettersCommand;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Service\Newsletter\NewsletterDispatcher;
use Escalated\Symfony\Service\Newsletter\NewsletterPlanner;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DispatchNewslettersCommandTest extends EscalatedWebTestCase
{
    public function testANewsletterIsStartedOnlyWhileItIsStillScheduled(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $ids = [];
        foreach (['First', 'Second'] as $subject) {
            $newsletter = (new Newsletter())->setSubject($subject)->setFromEmail('news@example.com')->setTargetListId(1)
                ->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour'));
            foreach (['createdAt', 'updatedAt'] as $property) {
                (new \ReflectionProperty($newsletter, $property))->setValue($newsletter, new \DateTime());
            }
            $em->persist($newsletter);
            $em->flush();
            $ids[] = (int) $newsletter->getId();
        }
        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        $db = $em->getConnection();

        // The second is taken back to draft after the command has loaded both.
        $planned = [];
        $planner = $this->createMock(NewsletterPlanner::class);
        $planner->method('plan')->willReturnCallback(static function (Newsletter $newsletter) use (&$planned, $db, $table, $ids): void {
            $planned[] = $newsletter->getId();
            $db->update($table, ['status' => 'draft'], ['id' => $ids[1]]);
        });
        $command = new DispatchNewslettersCommand($em, $planner, $this->createMock(NewsletterDispatcher::class), true);

        (new CommandTester($command))->execute([]);
        (new CommandTester($command))->execute([]);

        self::assertSame([$ids[0]], $planned);
        self::assertSame(['sending', 'draft'], $db->fetchFirstColumn("SELECT status FROM {$table} ORDER BY id"));
    }
}
