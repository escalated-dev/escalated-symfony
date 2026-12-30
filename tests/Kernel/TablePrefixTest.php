<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel;

use Escalated\Symfony\Entity\Contact;
use Escalated\Symfony\Entity\EmailChannel;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Entity\Newsletter\NewsletterList;
use Escalated\Symfony\Entity\Newsletter\NewsletterListMember;
use Escalated\Symfony\Entity\Skill;
use Escalated\Symfony\Repository\SkillRepository;
use Escalated\Symfony\Service\AuditLogService;
use Escalated\Symfony\Service\EmailChannelService;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Hand-written SQL uses the tables of a `table_prefix` other than the default. */
final class TablePrefixTest extends EscalatedWebTestCase
{
    public function testNewslettersAreSent(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true, 'table_prefix' => 'support_']]);
        $em = static::entityManager();
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $em->persist($jane = (new Contact())->setEmail('jane@example.com'));
        $em->flush();
        $em->persist((new NewsletterListMember())->setListId((int) $list->getId())->setContactId((int) $jane->getId()));
        $em->persist((new Newsletter())->setSubject('News')->setFromEmail('news@example.com')->setBodyMarkdown('Hello')
            ->setTargetListId((int) $list->getId())->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour')));
        $em->flush();
        $em->clear();

        (new CommandTester((new Application(static::$kernel))->find('escalated:newsletters:dispatch')))->execute([]);

        self::assertSame('sent', $em->getConnection()->fetchOne('SELECT status FROM support_newsletter_deliveries'));
    }

    public function testSkillsAuditLogsAndEmailChannelsAreRead(): void
    {
        static::clientWithSchema(['escalated' => ['table_prefix' => 'support_']]);
        $em = static::entityManager();
        $em->persist($skill = (new Skill())->setName('French')->setSlug('french'));
        $em->flush();
        $skills = $em->getRepository(Skill::class);
        self::assertInstanceOf(SkillRepository::class, $skills);
        self::assertSame(
            [$skill->getId() => ['agents' => 0, 'routing_tags' => 0, 'routing_departments' => 0]],
            $skills->aggregateCountsBySkillId([(int) $skill->getId()]),
        );

        $logs = new AuditLogService($em);
        self::assertSame([], $logs->getLogsForEntity('ticket', 1));
        self::assertSame([], $logs->getLogsByPerformer('user', 1));

        $channels = new EmailChannelService($em);
        $channels->setDefault($channels->create('help@example.com'));
        self::assertSame('help@example.com', $em->getRepository(EmailChannel::class)->findOneBy(['isDefault' => true])?->getEmailAddress());
    }
}
