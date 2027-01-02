<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ui;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\SavedView;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketActivity;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Agents are stored by the host user's primary key. The user's login name,
 * here an email, is something else, and PostgreSQL refuses it in an integer
 * column.
 */
final class AgentUserKeyTest extends EscalatedWebTestCase
{
    private KernelBrowser $client;
    private TestUser $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::clientWithSchema(['escalated' => ['user_class' => TestUser::class]]);
        $em = static::entityManager();
        $this->agent = new TestUser('agent@example.com');
        $em->persist($this->agent);
        $em->flush();
        $em->persist((new AgentProfile())->setUserId((int) $this->agent->getId())->setAgentType(AgentProfile::TYPE_LIGHT));
        $em->flush();
        $this->client->loginUser($this->agent);
    }

    public function testASavedViewBelongsToTheAgentWhoMadeIt(): void
    {
        $this->client->jsonRequest('POST', '/support/agent/views', ['name' => 'Mine', 'filters' => ['status' => 'open']]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['data']['id'];
        $em = static::entityManager();
        $em->clear();
        self::assertSame($this->agent->getId(), $em->find(SavedView::class, $id)?->getUserId());

        $this->client->jsonRequest('GET', '/support/agent/views');
        self::assertSame(['Mine'], array_column($this->json()['data'], 'name'));

        $this->client->jsonRequest('PATCH', '/support/agent/views/'.$id, ['name' => 'Renamed']);
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('POST', '/support/agent/views/reorder', ['order' => [3 => $id]]);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $em->find(SavedView::class, $id)?->getPosition());

        $this->client->jsonRequest('DELETE', '/support/agent/views/'.$id);
        self::assertResponseStatusCodeSame(204);
    }

    public function testTheDocumentedUpgradeMovesViewsStoredUnderTheLoginName(): void
    {
        $em = static::entityManager();
        if (!$em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite keeps text in an integer column.');
        }
        $docs = (string) file_get_contents(\dirname(__DIR__, 3).'/docs/getting-started.md');
        self::assertSame(1, preg_match('/^#### Upgrading saved views.*?```sql\R(SELECT.*?)```.*?```sql\R(UPDATE.*?)```/ms', $docs, $sql));
        [$check, $update] = str_replace('app_user', 'test_users', \array_slice($sql, 1));
        $em->persist($view = (new SavedView())->setName('Old')->setUserId((int) $this->agent->getId()));
        $em->persist((new SavedView())->setName('New')->setUserId((int) $this->agent->getId()));
        $em->persist($other = new TestUser('1234'));
        $em->persist($numeric = (new SavedView())->setName('Numeric login')->setUserId(1234));
        // In an integer column these two logins are the same number.
        $em->persist(new TestUser('0777'));
        $em->persist(new TestUser('777'));
        $em->persist($unclear = (new SavedView())->setName('Two logins')->setUserId(777));
        $em->flush();
        $em->getConnection()->update('escalated_saved_views', ['user_id' => 'agent@example.com'], ['id' => $view->getId()]);
        $em->clear();

        self::assertSame([], $em->getConnection()->fetchAllAssociative($check));
        self::assertSame(2, $em->getConnection()->executeStatement($update));
        self::assertSame(0, $em->getConnection()->executeStatement($update));
        self::assertSame($other->getId(), $em->find(SavedView::class, $numeric->getId())?->getUserId());
        self::assertSame(777, $em->find(SavedView::class, $unclear->getId())?->getUserId());

        $this->client->jsonRequest('GET', '/support/agent/views');
        self::assertSame(['New', 'Old'], array_column($this->json()['data'], 'name'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function wrongViewFields(): iterable
    {
        yield 'name as a list' => [['name' => ['Mine']]];
        yield 'filters as text' => [['filters' => 'open']];
        yield 'department that is not an id' => [['filters' => ['department_id' => 'billing']]];
        yield 'department as a list' => [['filters' => ['department_id' => [1]]]];
        yield 'assignee no user can have' => [['filters' => ['assigned_to' => 'agent@example.com']]];
        yield 'status as a list' => [['filters' => ['status' => ['open']]]];
        yield 'open that is not yes or no' => [['filters' => ['open' => 'maybe']]];
        yield 'hours out of range' => [['filters' => ['updated_within_hours' => 99999]]];
        yield 'sort column as a list' => [['sort_by' => ['created_at']]];
        yield 'shared as a list' => [['is_shared' => ['yes']]];
        yield 'position too large' => [['position' => 99999999999]];
        yield 'colour too long' => [['color' => '#00000000']];
    }

    /** @param array<string, mixed> $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongViewFields')]
    public function testASavedViewFieldOfTheWrongTypeIsRefused(array $body): void
    {
        $this->client->jsonRequest('POST', '/support/agent/views', $body);
        self::assertResponseStatusCodeSame(422);

        $this->client->jsonRequest('POST', '/support/agent/views', ['name' => 'Mine']);
        $id = $this->json()['data']['id'];
        $this->client->jsonRequest('PATCH', '/support/agent/views/'.$id, $body);
        self::assertResponseStatusCodeSame(422);
    }

    public function testASavedViewKeepsFiltersTheListUnderstands(): void
    {
        $filters = ['status' => 'open', 'priority' => '', 'department_id' => '3', 'assigned_to' => 'me', 'open' => false, 'unassigned' => 1, 'updated_within_hours' => 24, 'search' => 'printer', 'sort_by' => 'created_at', 'ticket_type' => null, 'tags' => ['vip', 'eu']];
        $this->client->jsonRequest('POST', '/support/agent/views', ['name' => 'Mine', 'filters' => $filters]);
        self::assertResponseStatusCodeSame(201);
        $stored = static::entityManager()->find(SavedView::class, $this->json()['data']['id'])?->getFilters() ?? [];
        // MySQL sorts the keys of a JSON object.
        ksort($filters);
        ksort($stored);
        self::assertSame($filters, $stored);
    }

    public function testASavedViewBodyThatIsNotAnObjectIsRefused(): void
    {
        $this->client->jsonRequest('POST', '/support/agent/views', ['name' => 'Mine']);
        $id = $this->json()['data']['id'];
        foreach (['true', '42', '"Mine"', 'null', '[]', '["Mine"]', '{"name":', ''] as $body) {
            foreach (['POST' => '/support/agent/views', 'PATCH' => '/support/agent/views/'.$id] as $method => $url) {
                $this->client->request($method, $url, [], [], ['CONTENT_TYPE' => 'application/json'], $body);
                self::assertResponseStatusCodeSame(422, $method.' '.$body);
            }
        }
        $this->client->jsonRequest('GET', '/support/agent/views');
        self::assertSame(['Mine'], array_column($this->json()['data'], 'name'));
    }

    public function testASavedViewOrderThatIsNotAListOfIdsIsRefused(): void
    {
        foreach (['1', [[1]], ['first' => 1], [99999999999], ['99999999999'], [99999999999 => 1]] as $order) {
            $this->client->jsonRequest('POST', '/support/agent/views/reorder', ['order' => $order]);
            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testASplitIsRecordedAsTheAgentsWork(): void
    {
        $em = static::entityManager();
        $ticket = (new Ticket())->setReference('ESC-1')->setSubject('Two problems');
        $em->persist($ticket);
        $reply = (new Reply())->setTicket($ticket)->setBody('The second problem');
        $em->persist($reply);
        $em->flush();

        $this->client->request('POST', '/support/agent/tickets/ESC-1/split', ['reply_id' => $reply->getId()]);

        self::assertResponseRedirects();
        $causers = [];
        $em->clear();
        foreach ($em->getRepository(TicketActivity::class)->findAll() as $activity) {
            if (str_starts_with($activity->getType(), 'split')) {
                $causers[] = $activity->getCauserId();
            }
        }
        self::assertSame([$this->agent->getId(), $this->agent->getId()], $causers);
    }

    public function testThePagesKnowALightAgent(): void
    {
        $this->client->request('GET', '/support/agent/tickets', server: ['HTTP_X_INERTIA' => 'true']);

        self::assertResponseIsSuccessful();
        self::assertSame('light', $this->client->getRequest()->attributes->get('_escalated_shared')['agent_type']);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
