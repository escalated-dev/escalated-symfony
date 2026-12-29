<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Access;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Tag;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\PermissionSeeder;
use Escalated\Symfony\Security\SecretSealer;
use Escalated\Symfony\Security\TwoFactorSession;
use Escalated\Symfony\Service\ApiTokenService;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Service\TwoFactorService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Two-factor authentication behind the install-level switch
 * (ADR 2026-10-29-configurable-access-features, "Port test checklist":
 * Switches and Two-factor), through the real HTTP stack.
 */
final class TwoFactorTest extends EscalatedWebTestCase
{
    private const CHALLENGE = '/support/two-factor/challenge';
    private const ENROL = '/support/admin/settings/two-factor';
    private const DASHBOARD = '/support/agent/dashboard';

    private KernelBrowser $client;
    private TestUser $admin;
    private TestUser $agent;

    /** @var list<string> the recovery codes of the last enrol() */
    private array $codes = [];

    // ---- Switch off (the default) -----------------------------------------

    public function testWithTheSwitchOffNobodyIsChallengedAndTheRoutesAnswer404(): void
    {
        $this->boot(['access' => []]);
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        $this->visit(self::DASHBOARD);
        $shared = $this->shared();
        self::assertFalse($shared['features']['two_factor']);
        self::assertFalse($shared['two_factor_required']);

        foreach ([['GET', self::ENROL], ['POST', self::ENROL.'/setup'], ['POST', self::ENROL.'/confirm'], ['POST', self::ENROL.'/disable'], ['GET', self::CHALLENGE], ['POST', self::CHALLENGE]] as [$method, $uri]) {
            $this->client->request($method, $uri, ['code' => '000000']);
            self::assertResponseStatusCodeSame(404, $method.' '.$uri);
        }
    }

    public function testTheRequirementIsIgnoredWhileTheSwitchIsOff(): void
    {
        $this->boot(['access' => [], 'two_factor' => ['required' => true]]);
        $this->client->loginUser($this->agent);

        $this->visit(self::DASHBOARD);
        self::assertFalse($this->shared()['two_factor_required']);
    }

    public function testTheSwitchIsNotASetting(): void
    {
        $this->boot(['access' => []]);
        $this->client->loginUser($this->admin);

        $this->client->request('POST', '/support/admin/settings', ['two_factor' => '1', 'access.two_factor' => '1', 'ESCALATED_TWO_FACTOR' => 'true']);
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', self::ENROL);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSwitchReadsTheEnvVarWhenNotConfigured(): void
    {
        $_SERVER['ESCALATED_TWO_FACTOR'] = $_ENV['ESCALATED_TWO_FACTOR'] = 'true';
        putenv('ESCALATED_TWO_FACTOR=true');
        try {
            $this->boot(['access' => []]);
            $this->client->loginUser($this->agent);

            $page = $this->visit(self::ENROL);
            self::assertSame('Escalated/Admin/Settings/TwoFactor', $page['component']);
            self::assertTrue($this->shared()['features']['two_factor']);
        } finally {
            unset($_SERVER['ESCALATED_TWO_FACTOR'], $_ENV['ESCALATED_TWO_FACTOR']);
            putenv('ESCALATED_TWO_FACTOR');
        }
    }

    // ---- Challenge (switch on) ---------------------------------------------

    public function testAnEnrolledUserIsSentToTheChallengeFromAdminAndAgentPages(): void
    {
        $this->boot();
        $this->enrol($this->admin);
        $this->client->loginUser($this->admin);

        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::CHALLENGE);
        $this->client->request('GET', '/support/admin/departments');
        self::assertResponseRedirects(self::CHALLENGE);
        $this->inertia('GET', '/support/admin/tags');
        self::assertResponseRedirects(self::CHALLENGE);

        $this->json('GET', '/support/agent/tickets');
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->body()['two_factor_required']);
    }

    public function testTheChallengeRendersTheSharedPageWithItsAction(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        $page = $this->visit(self::CHALLENGE);
        self::assertSame('Escalated/Auth/TwoFactorChallenge', $page['component']);
        self::assertSame('http://localhost/support/two-factor/challenge', $page['props']['action']);
        self::assertSame('', $page['props']['error']);
        self::assertTrue($this->shared()['features']['two_factor']);
    }

    public function testAValidCodePassesAndReturnsToTheIntendedPage(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        $this->client->request('GET', '/support/agent/tickets?status=open');
        self::assertResponseRedirects(self::CHALLENGE);
        $sessionBefore = $this->sessionId();

        $this->client->request('POST', self::CHALLENGE, ['code' => $this->code($secret)]);
        self::assertResponseRedirects('/support/agent/tickets?status=open');
        self::assertNotSame($sessionBefore, $this->sessionId(), 'passing the challenge regenerates the session ID');

        $this->visit('/support/agent/tickets?status=open');
        $this->visit('/support/admin/settings/two-factor');
    }

    public function testAWrongCodeIsAnErrorOnCode(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $wrong = $this->wrongCode($secret);

        $this->client->request('POST', self::CHALLENGE, ['code' => $wrong]);
        self::assertResponseRedirects(self::CHALLENGE);
        self::assertSame(['code' => 'That code is not valid. If you have just used it, wait for the next one.'], $this->flash('errors')[0] ?? null);

        $this->json('POST', self::CHALLENGE, ['code' => $wrong]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('code', $this->body()['errors']);

        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::CHALLENGE);
    }

    public function testACodeCannotBeUsedTwice(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $code = $this->code($secret);

        $this->client->request('POST', self::CHALLENGE, ['code' => $code]);
        self::assertResponseRedirects(self::DASHBOARD);

        $this->signIn($this->agent);
        $this->client->request('POST', self::CHALLENGE, ['code' => $code]);
        self::assertResponseRedirects(self::CHALLENGE);
        self::assertSame(['code' => 'That code is not valid. If you have just used it, wait for the next one.'], $this->flash('errors')[0] ?? null);
    }

    public function testARecoveryCodeWorksOnce(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        [$used] = $this->codes;
        $this->client->loginUser($this->agent);

        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => strtolower($used)]);
        self::assertResponseRedirects(self::DASHBOARD);
        $this->visit(self::DASHBOARD);

        $this->signIn($this->agent);
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $used]);
        self::assertResponseRedirects(self::CHALLENGE);
        self::assertSame(['recovery_code' => 'That recovery code is not valid.'], $this->flash('errors')[0] ?? null);

        static::entityManager()->clear();
        self::assertSame(\array_slice($this->codes, 1), $this->service()->recoveryCodesOf($this->enrolment($this->agent)));
    }

    public function testTheVerifyRouteIsThrottledPerUser(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('POST', self::CHALLENGE, ['code' => 'wrong']);
            self::assertResponseRedirects(self::CHALLENGE);
        }

        $this->client->request('POST', self::CHALLENGE, ['code' => $this->code($secret)]);
        self::assertResponseStatusCodeSame(429);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));

        // Another user has their own budget.
        $this->enrol($this->admin);
        $this->client->loginUser($this->admin);
        $this->client->request('POST', self::CHALLENGE, ['code' => 'wrong']);
        self::assertResponseRedirects(self::CHALLENGE);
    }

    public function testANewLoginIsChallengedAgainAndLogoutClearsThePass(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        $this->client->request('POST', self::CHALLENGE, ['code' => $this->code($secret)]);
        $this->visit(self::DASHBOARD);

        // The host signs the user in again: the session (and its attributes)
        // is migrated, but the pass is not carried over.
        $this->signIn($this->agent);
        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::CHALLENGE);

        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        $this->visit(self::DASHBOARD);
        $this->client->request('GET', '/test-logout');
        self::assertNull($this->client->getRequest()->getSession()->get(TwoFactorSession::KEY), 'logout clears the pass');
    }

    public function testAnUnchallengedSessionCannotSwitchTwoFactorOff(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        $this->client->request('POST', self::ENROL.'/disable');
        self::assertResponseRedirects(self::CHALLENGE);
        self::assertNotNull($this->enrolment($this->agent));
    }

    public function testThePassBelongsToOneUser(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $session = new Session(new MockArraySessionStorage());
        TwoFactorSession::markPassed($session, (int) $this->admin->getId());

        self::assertFalse(TwoFactorSession::passed($session, (int) $this->agent->getId()));
        self::assertTrue(TwoFactorSession::passed($session, (int) $this->admin->getId()));
    }

    public function testTheTokenApiIsNotChallenged(): void
    {
        $this->boot();
        $this->enrol($this->admin);
        $tokens = static::getContainer()->get(ApiTokenService::class);
        \assert($tokens instanceof ApiTokenService);
        $token = $tokens->createToken((int) $this->admin->getId(), 'ci', ['*'])['plainTextToken'];

        $this->client->request('GET', '/support/api/v1/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/support/api/v1/tickets', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    // ---- Enrolment ---------------------------------------------------------

    public function testAnAgentWhoIsNotAnAdminCanEnrol(): void
    {
        // Personal: no permission needed even with roles & permissions on.
        $this->boot(['access' => ['two_factor' => true, 'roles_permissions' => true]]);
        $this->client->loginUser($this->agent);

        $page = $this->visit(self::ENROL);
        self::assertSame('Escalated/Admin/Settings/TwoFactor', $page['component']);
        self::assertSame(['enabled' => false, 'pending' => false, 'required' => false, 'disable_requires_code' => true], $page['props']);

        $this->client->request('POST', self::ENROL.'/setup');
        self::assertResponseRedirects(self::ENROL);
        $setup = $this->flash('two_factor_setup')[0] ?? null;
        self::assertIsArray($setup);
        self::assertStringStartsWith('otpauth://totp/', $setup['qr_uri']);
        self::assertCount(8, $setup['recovery_codes']);
        parse_str((string) parse_url($setup['qr_uri'], \PHP_URL_QUERY), $query);
        $secret = (string) $query['secret'];
        self::assertSame(32, \strlen($secret));

        // Stored sealed, never in plain text.
        $row = static::entityManager()->getConnection()->fetchAssociative('SELECT secret, recovery_codes FROM escalated_two_factors');
        self::assertIsArray($row);
        self::assertStringNotContainsString($secret, (string) $row['secret']);
        foreach ($setup['recovery_codes'] as $recoveryCode) {
            self::assertStringNotContainsString($recoveryCode, (string) $row['recovery_codes']);
        }
        self::assertSame(['enabled' => false, 'pending' => true, 'required' => false, 'disable_requires_code' => true], $this->visit(self::ENROL)['props']);

        $this->client->request('POST', self::ENROL.'/confirm', ['code' => '12345']);
        self::assertSame(['code' => 'The code must be the six digits your authenticator app shows.'], $this->flash('errors')[0] ?? null);

        $this->client->request('POST', self::ENROL.'/confirm', ['code' => $this->code($secret)]);
        self::assertResponseRedirects(self::ENROL);
        self::assertSame(['recovery_codes' => $setup['recovery_codes']], $this->flash('two_factor_confirmed')[0] ?? null);

        // Confirming proves the second factor for this session.
        self::assertTrue($this->visit(self::ENROL)['props']['enabled']);
        $this->signIn($this->agent);
        $this->client->request('GET', self::ENROL);
        self::assertResponseRedirects(self::CHALLENGE);
    }

    public function testThePageSaysThatDisablingNeedsACode(): void
    {
        $this->bootEnrolledAndPassed();

        $props = $this->visit(self::ENROL)['props'];
        self::assertTrue($props['enabled']);
        self::assertTrue($props['disable_requires_code']);
    }

    #[DataProvider('codeFields')]
    public function testAValidCodeDisables(string $field): void
    {
        $secret = $this->bootEnrolledAndPassed();

        $this->client->request('POST', self::ENROL.'/disable', [$field => 'code' === $field ? $this->code($secret) : strtolower($this->codes[1])]);
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([], $this->flash('errors'));
        self::assertSame(['Two-factor authentication disabled.'], $this->flash('success'));
        static::entityManager()->clear();
        self::assertNull($this->enrolment($this->agent));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codeFields(): iterable
    {
        yield 'authenticator code' => ['code'];
        yield 'recovery code' => ['recovery_code'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('refusedInput')]
    public function testDisablingWithoutAValidCodeIsRefused(array $input, string $field): void
    {
        $this->bootEnrolledAndPassed();
        $before = $this->storedRecoveryCodes();

        $this->client->request('POST', self::ENROL.'/disable', $input);
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([$field], array_keys($this->flash('errors')[0] ?? []));
        self::assertSame([], $this->flash('success'));
        self::assertStringNotContainsString('REFUSED1', serialize($this->client->getRequest()->getSession()->all()).serialize($this->client->getRequest()->getSession()->getFlashBag()->peekAll()));

        $this->json('POST', self::ENROL.'/disable', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$field], array_keys($this->body()['errors']));

        static::entityManager()->clear();
        self::assertTrue($this->enrolment($this->agent)?->isConfirmed());
        self::assertSame($before, $this->storedRecoveryCodes());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedInput(): iterable
    {
        yield 'nothing' => [[], 'code'];
        yield 'empty code' => [['code' => ''], 'code'];
        yield 'not a number' => [['code' => 'REFUSED1'], 'code'];
        yield 'a list' => [['code' => ['1']], 'code'];
        yield 'a list of recovery codes' => [['recovery_code' => ['1']], 'code'];
        yield 'code too long' => [['code' => 'REFUSED1 REFUSED1'], 'code'];
        yield 'recovery code too long' => [['recovery_code' => str_repeat('REFUSED1-', 8)], 'recovery_code'];
        yield 'wrong recovery code' => [['recovery_code' => 'REFUSED1-REFUSED1'], 'recovery_code'];
    }

    public function testDisablingWithAWrongSixDigitCodeIsRefused(): void
    {
        $secret = $this->bootEnrolledAndPassed();

        $this->client->request('POST', self::ENROL.'/disable', ['code' => $this->wrongCode($secret)]);
        self::assertArrayHasKey('code', $this->flash('errors')[0] ?? []);
        static::entityManager()->clear();
        self::assertNotNull($this->enrolment($this->agent));
    }

    public function testDisablingRefusesACodeAlreadyUsed(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $code = $this->code($secret);
        $this->client->request('POST', self::CHALLENGE, ['code' => $code]);
        self::assertResponseRedirects(self::DASHBOARD);

        $this->client->request('POST', self::ENROL.'/disable', ['code' => $code]);
        self::assertArrayHasKey('code', $this->flash('errors')[0] ?? []);
        $this->client->request('POST', self::ENROL.'/disable', ['recovery_code' => $this->codes[0]]);
        static::entityManager()->clear();
        self::assertNull($this->enrolment($this->agent));
    }

    public function testDisablingSharesTheAttemptsOfTheChallenge(): void
    {
        // The challenge took the first of the five attempts.
        $this->bootEnrolledAndPassed();

        for ($i = 0; $i < 4; ++$i) {
            $this->client->request('POST', self::ENROL.'/disable', ['recovery_code' => 'wrong']);
            self::assertResponseRedirects(self::ENROL);
        }

        $this->client->request('POST', self::ENROL.'/disable', ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(429);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(429);
        static::entityManager()->clear();
        self::assertNotNull($this->enrolment($this->agent));
    }

    public function testAFailedRemovalDoesNotUseUpTheCode(): void
    {
        $this->bootEnrolledAndPassed();
        $before = $this->storedRecoveryCodes();
        $this->holdEnrolments();

        $this->client->request('POST', self::ENROL.'/disable', ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(500);
        self::assertSame($before, $this->storedRecoveryCodes());
        self::assertTrue(static::entityManager()->isOpen());
        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);
        self::assertSame($before, $twoFactor->getSealedRecoveryCodes(), 'the entity is in step too');
        self::assertEquals(2, static::entityManager()->getConnection()->fetchOne('SELECT attempts FROM escalated_two_factor_attempts'), 'the attempt stays counted, after the one of the sign-in');
        static::entityManager()->getConnection()->executeStatement('DROP TABLE test_holds');
    }

    /** The host may have changes of its own waiting for its next flush. */
    public function testCheckingACodeDoesNotSaveOtherPendingChanges(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $em = static::entityManager();
        $userId = (int) $this->agent->getId();
        $tag = (new Tag())->setName('before')->setSlug('before');
        $em->persist($tag);
        $em->flush();
        $tag->setName('after');
        $saved = static fn (): mixed => $em->getConnection()->fetchOne('SELECT name FROM escalated_tags');
        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);

        self::assertFalse($this->service()->useRecoveryCode($twoFactor, 'wrong'));
        self::assertFalse($this->service()->verifyAndConsume($twoFactor, $this->wrongCode($secret)));
        self::assertSame(['code' => 'no'], $this->service()->removeChecked($twoFactor, static fn (): array => ['code' => 'no']));
        self::assertSame('before', $saved(), 'refused');

        self::assertTrue($this->service()->useRecoveryCode($twoFactor, $this->codes[0]));
        self::assertTrue($this->service()->verifyAndConsume($twoFactor, $this->code($secret)));
        self::assertSame(\array_slice($this->codes, 1), $this->service()->recoveryCodesOf($twoFactor));
        self::assertNotNull($twoFactor->getLastUsedStep());
        self::assertNull($this->service()->removeChecked($twoFactor, static fn (): ?array => null));
        self::assertSame('before', $saved(), 'accepted');

        $em->flush();
        self::assertSame('after', $saved(), 'still pending until the host flushes');
        self::assertNull($this->enrolment($this->agent));
    }

    /** Also in the enrolment itself: only what the check stores changes there. */
    public function testCheckingACodeKeepsUnsavedChangesOfTheEnrolment(): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $em = static::entityManager();
        $em->clear();
        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);
        $twoFactor->setMethod('host');
        $saved = static fn (): mixed => $em->getConnection()->fetchOne('SELECT method FROM escalated_two_factors');

        self::assertFalse($this->service()->useRecoveryCode($twoFactor, 'wrong'));
        self::assertFalse($this->service()->verifyAndConsume($twoFactor, $this->wrongCode($secret)));
        self::assertSame(['code' => 'no'], $this->service()->removeChecked($twoFactor, static fn (): array => ['code' => 'no']));
        self::assertSame('host', $twoFactor->getMethod(), 'refused');
        self::assertTrue($this->service()->useRecoveryCode($twoFactor, $this->codes[0]));
        self::assertTrue($this->service()->verifyAndConsume($twoFactor, $this->code($secret)));
        self::assertSame('host', $twoFactor->getMethod(), 'accepted');
        self::assertSame('totp', $saved());

        // The next flush saves the host's change, not the older codes again.
        $this->asAnotherRequest(function (TwoFactorService $service, TwoFactor $other): void {
            self::assertTrue($service->useRecoveryCode($other, $this->codes[1]));
        });
        $em->flush();
        self::assertSame('host', $saved());
        $em->clear();
        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);
        self::assertSame(\array_slice($this->codes, 2), $this->service()->recoveryCodesOf($twoFactor));
    }

    /** Another request used the code, or removed the enrolment, after this one read it. */
    #[DataProvider('staleEnrolments')]
    public function testAStaleEnrolmentDoesNotAcceptACode(string $field, string $meanwhile): void
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $code = 'code' === $field ? $this->code($secret) : $this->codes[0];
        $use = fn (TwoFactor $twoFactor): bool => 'code' === $field
            ? $this->service()->verifyAndConsume($twoFactor, $code)
            : $this->service()->useRecoveryCode($twoFactor, $code);

        static::entityManager()->clear();
        $stale = $this->enrolment($this->agent);
        self::assertNotNull($stale);
        $connection = static::entityManager()->getConnection();
        $before = [$stale->getLastUsedStep(), $stale->getSealedRecoveryCodes()];
        if ('used' === $meanwhile) {
            $this->asAnotherRequest(static function (TwoFactorService $service, TwoFactor $other) use ($field, $code): void {
                self::assertTrue('code' === $field ? $service->verifyAndConsume($other, $code) : $service->useRecoveryCode($other, $code));
            });
            $now = $connection->fetchAssociative('SELECT last_used_step, recovery_codes FROM escalated_two_factors');
            self::assertNotEquals(array_values((array) $now), $before);
        } else {
            $connection->executeStatement('DELETE FROM escalated_two_factors');
        }
        $stored = $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors');
        self::assertSame($before, [$stale->getLastUsedStep(), $stale->getSealedRecoveryCodes()], 'still as it was read');

        self::assertFalse($use($stale));
        static::entityManager()->flush();
        self::assertSame($stored, $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors'), 'a later flush writes nothing');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function staleEnrolments(): iterable
    {
        foreach (['code', 'recovery_code'] as $field) {
            foreach (['used', 'removed'] as $meanwhile) {
                yield $field.', '.$meanwhile => [$field, $meanwhile];
            }
        }
    }

    /** Two sign-ins read the same enrolment and use a different code each. */
    public function testTwoRecoveryCodesUsedFromTheSameReadingBothPass(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $stale = $this->enrolment($this->agent);
        self::assertNotNull($stale);

        $this->asAnotherRequest(function (TwoFactorService $service, TwoFactor $other): void {
            self::assertTrue($service->useRecoveryCode($other, $this->codes[0]));
        });
        self::assertSame($this->codes, $this->service()->recoveryCodesOf($stale), 'still as it was read');
        self::assertTrue($this->service()->useRecoveryCode($stale, $this->codes[1]));
        static::entityManager()->clear();
        $stored = $this->enrolment($this->agent);
        self::assertNotNull($stored);
        self::assertSame(\array_slice($this->codes, 2), $this->service()->recoveryCodesOf($stored));
    }

    /** The lock is a write before the first read, and changes no visible value. */
    public function testARefusedCodeChangesNothingInTheRow(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $connection = static::entityManager()->getConnection();
        $connection->executeStatement("UPDATE escalated_two_factors SET updated_at = '2026-01-02 03:04:05'");
        $before = $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors');
        static::entityManager()->clear();

        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);
        self::assertFalse($this->service()->useRecoveryCode($twoFactor, 'wrong'));
        self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors'));
    }

    /** The enrolment changes while the code is checked. */
    public function testAStoppedRemovalKeepsTheEnrolmentAndTheCode(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $connection = static::entityManager()->getConnection();
        $before = $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors');
        $twoFactor = $this->enrolment($this->agent);
        self::assertNotNull($twoFactor);

        try {
            $this->service()->removeChecked($twoFactor, function (TwoFactor $confirmed) use ($connection): ?array {
                self::assertTrue($this->service()->useRecoveryCode($confirmed, $this->codes[0]));
                $connection->executeStatement('UPDATE escalated_two_factors SET is_enabled = false');

                return null;
            });
            self::fail('The removal went on.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('has changed', $e->getMessage());
        }
        self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM escalated_two_factors'));
        self::assertTrue($this->enrolment($this->agent)?->isConfirmed());
    }

    public function testASetupConfirmedMeanwhileIsNotRemovedWithoutACode(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $this->service()->begin($userId);
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        // Another request confirms it; the entity loaded here is out of date.
        static::entityManager()->getConnection()->executeStatement('UPDATE escalated_two_factors SET is_enabled = true');

        self::assertSame(['code' => TwoFactorService::CHANGED], $this->service()->removeChecked($pending, static fn (TwoFactor $confirmed): ?array => null));
        static::entityManager()->clear();
        self::assertNotNull($this->enrolment($this->agent));
    }

    /**
     * The setup changes after the code was accepted and before it is enabled.
     */
    #[DataProvider('setupChanges')]
    public function testASetupThatIsNoLongerPendingIsNotConfirmed(string $meanwhile): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $service = new class(static::entityManager(), static::getContainer()->get(SecretSealer::class), static::getContainer()->get(AccessFeatures::class)) extends TwoFactorService {
            public ?\Closure $meanwhile = null;

            public function confirm(TwoFactor $twoFactor): bool
            {
                ($this->meanwhile ?? static fn () => null)();

                return parent::confirm($twoFactor);
            }
        };
        static::getContainer()->set(TwoFactorService::class, $service);
        $secret = $service->begin($userId)['secret'];
        $service->meanwhile = fn () => $this->asAnotherRequest(static function (TwoFactorService $service, TwoFactor $other) use ($meanwhile, $userId): void {
            match ($meanwhile) {
                'removed' => $service->removeChecked($other, static fn (): array => ['code' => 'needed']),
                'replaced' => $service->begin($userId),
                'confirmed' => self::assertTrue($service->confirm($other)),
            };
        });
        $this->client->loginUser($this->agent);

        $this->client->request('POST', self::ENROL.'/confirm', ['code' => $this->code($secret)]);
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([['code' => 'No pending two-factor setup found.']], $this->flash('errors'));
        self::assertSame([], $this->flash('success'));
        self::assertSame([], $this->flash('two_factor_confirmed'));
        self::assertFalse(TwoFactorSession::passed($this->client->getRequest()->getSession(), $userId));
        static::entityManager()->clear();
        self::assertSame('confirmed' === $meanwhile, null !== $this->service()->confirmedFor($userId));
        self::assertSame('replaced' === $meanwhile, null !== $this->service()->pendingFor($userId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function setupChanges(): iterable
    {
        yield 'removed' => ['removed'];
        yield 'replaced by a new setup' => ['replaced'];
        yield 'confirmed by another request' => ['confirmed'];
    }

    public function testConfirmingEnablesOnlyTheEnrolment(): void
    {
        $this->boot();
        $em = static::entityManager();
        $userId = (int) $this->agent->getId();
        $codes = $this->service()->begin($userId)['recovery_codes'];
        $tag = (new Tag())->setName('before')->setSlug('before');
        $em->persist($tag);
        $em->flush();
        $tag->setName('after');
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);

        self::assertTrue($this->service()->confirm($pending));
        self::assertTrue($pending->isConfirmed());
        self::assertNotNull($pending->getVerifiedAt());
        self::assertSame($codes, $this->service()->recoveryCodesOf($pending));
        self::assertFalse($this->service()->confirm($pending), 'a second time');
        self::assertSame('before', $em->getConnection()->fetchOne('SELECT name FROM escalated_tags'));
        $em->clear();
        self::assertTrue($this->enrolment($this->agent)?->isConfirmed());
    }

    /** The earlier setup is confirmed right after the new one has read it. */
    public function testANewSetupLeavesAnEnrolmentConfirmedMeanwhile(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $this->service()->begin($userId);
        $id = $this->service()->pendingFor($userId)?->getId();
        self::assertNotNull($id);
        static::entityManager()->clear();
        $this->client->loginUser($this->agent);
        $this->onceLoaded(static fn (TwoFactor $row): bool => $id === $row->getId(), static function () use ($id): void {
            static::entityManager()->getConnection()->executeStatement('UPDATE escalated_two_factors SET is_enabled = true WHERE id = ?', [$id]);
        });

        $this->client->request('POST', self::ENROL.'/setup');
        self::assertResponseRedirects(self::ENROL);
        self::assertSame(['Two-factor authentication is already enabled. Disable it first to set it up again.'], $this->flash('error'));
        self::assertSame([], $this->flash('two_factor_setup'));
        static::entityManager()->clear();
        self::assertSame($id, $this->service()->confirmedFor($userId)?->getId());
        self::assertNull($this->service()->pendingFor($userId));
    }

    /** Another setup starts and ends while this one replaces the earlier. */
    public function testASetupReplacedByANewerOneShowsNoSecret(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $this->service()->begin($userId);
        static::entityManager()->clear();
        $this->client->loginUser($this->agent);
        $newest = '';
        $this->onceLoaded(static fn (TwoFactor $row): bool => true, static function (TwoFactorService $service) use ($userId, &$newest): void {
            $newest = $service->begin($userId)['secret'];
        });

        $this->client->request('POST', self::ENROL.'/setup');
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([['code' => 'Another two-factor setup was started at the same moment. Start again.']], $this->flash('errors'));
        self::assertSame([], $this->flash('two_factor_setup'));
        static::entityManager()->clear();
        self::assertSame(1, (int) static::entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM escalated_two_factors'));
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        self::assertSame($newest, $this->service()->secretOf($pending));
    }

    /** Two first setups: the other one is stored while this one is made. */
    public function testOnlyOneOfTwoFirstSetupsIsStored(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $em = static::entityManager();
        $tag = (new Tag())->setName('before')->setSlug('before');
        $em->persist($tag);
        $em->flush();
        $sealer = static::getContainer()->get(SecretSealer::class);
        $other = new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration()), $sealer);
        static::getContainer()->set(TwoFactorService::class, new class($em, $sealer, static::getContainer()->get(AccessFeatures::class), $other, $userId) extends TwoFactorService {
            public function __construct(EntityManagerInterface $em, SecretSealer $sealer, AccessFeatures $features, private readonly TwoFactorService $other, private readonly int $userId)
            {
                parent::__construct($em, $sealer, $features);
            }

            /** Called after the read that finds no enrolment. */
            public function generateSecret(): string
            {
                $this->other->begin($this->userId);

                return parent::generateSecret();
            }
        });
        $this->client->loginUser($this->agent);
        $tag->setName('after');

        $this->client->request('POST', self::ENROL.'/setup');
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([['code' => 'Another two-factor setup was started at the same moment. Start again.']], $this->flash('errors'));
        self::assertSame([], $this->flash('two_factor_setup'));
        self::assertEquals(1, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM escalated_two_factors'));
        self::assertSame('before', $em->getConnection()->fetchOne('SELECT name FROM escalated_tags'));
        self::assertTrue($em->isOpen());

        // Again, inside a transaction of the host: it can go on.
        $other->remove($userId);
        $em->getConnection()->beginTransaction();
        try {
            $this->service()->begin($userId);
            self::fail('Both setups were stored.');
        } catch (\DomainException) {
        }
        $em->flush();
        $em->getConnection()->commit();
        self::assertSame('after', $em->getConnection()->fetchOne('SELECT name FROM escalated_tags'));
        $pending = $other->pendingFor($userId);
        self::assertNotNull($pending);
        self::assertTrue($other->confirm($pending));
    }

    /** The row keeps its ID, so the entity of the earlier setup must not follow. */
    public function testAnEarlierReferenceDoesNotConfirmTheNewSetup(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $first = $this->service()->begin($userId)['secret'];
        $earlier = $this->service()->pendingFor($userId);
        self::assertNotNull($earlier);
        $second = $this->service()->begin($userId)['secret'];

        self::assertSame($first, $this->service()->secretOf($earlier));
        self::assertFalse($this->service()->verifyAndConsume($earlier, $this->code($second)));
        self::assertFalse($this->service()->confirm($earlier));
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        self::assertSame($second, $this->service()->secretOf($pending));
        self::assertTrue($this->service()->confirm($pending));
    }

    /** The setup is started again right after the removal has read it. */
    public function testASetupStartedAgainMeanwhileIsNotRemoved(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $this->service()->begin($userId);
        static::entityManager()->clear();
        $this->client->loginUser($this->agent);
        $newest = '';
        $this->onceLoaded(static fn (TwoFactor $row): bool => true, static function (TwoFactorService $service) use ($userId, &$newest): void {
            $newest = $service->begin($userId)['secret'];
        });

        $this->client->request('POST', self::ENROL.'/disable');
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([['code' => TwoFactorService::CHANGED]], $this->flash('errors'));
        self::assertSame([], $this->flash('success'));
        static::entityManager()->clear();
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        self::assertSame($newest, $this->service()->secretOf($pending));
    }

    public function testAnInertiaRequestOverTheLimitSaysWhenToTryAgain(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        for ($i = 0; $i < 5; ++$i) {
            $this->inertia('POST', self::CHALLENGE, ['recovery_code' => 'wrong']);
            self::assertResponseRedirects(self::CHALLENGE);
        }

        $this->inertia('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('Escalated/Error', $this->body()['component'] ?? null);
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testANewWindowAllowsAttemptsAgain(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);

        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => 'wrong']);
            self::assertResponseRedirects(self::CHALLENGE);
        }
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseStatusCodeSame(429);

        $retryAfter = (int) $this->client->getResponse()->headers->get('Retry-After');
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(60, $retryAfter);

        // The next window.
        static::entityManager()->getConnection()->executeStatement('UPDATE escalated_two_factor_attempts SET reset_at = ?', [time()]);
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseRedirects(self::DASHBOARD);
    }

    /** The host rolls each request back; the count stays. */
    #[DataProvider('codeRoutes')]
    public function testAttemptsAreLimitedWhenTheHostRollsBack(string $route): void
    {
        $this->bootWithRowLocks();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $left = 5;
        if (self::CHALLENGE !== $route) {
            --$left;
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
            self::assertResponseRedirects(self::DASHBOARD);
        }
        $this->beginBeforeTheController();

        for ($i = 0; $i <= $left; ++$i) {
            $this->client->request('POST', $route, ['recovery_code' => 'wrong']);
            self::assertResponseStatusCodeSame($i < $left ? 303 : 429);
            $this->rollBack();
        }
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertLessThanOrEqual(60, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->client->request('POST', $route, ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(429);
        $this->rollBack();
    }

    /** One limit, whether or not the host has a transaction open. */
    #[DataProvider('mixes')]
    public function testAttemptsWithAndWithoutARollbackShareTheLimit(int $kept, int $rolledBack, bool $keptFirst): void
    {
        $this->bootWithRowLocks();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $open = false;
        $this->beginBeforeTheController($open);

        $attempts = [...array_fill(0, $kept, false), ...array_fill(0, $rolledBack, true)];
        foreach ([...($keptFirst ? $attempts : array_reverse($attempts)), true, false] as $i => $open) {
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => 'wrong']);
            self::assertResponseStatusCodeSame($i < 5 ? 303 : 429, 'attempt '.($i + 1));
            $this->rollBack();
        }
    }

    /** The count changes nothing the host's transaction has read. */
    #[DataProvider('isolationLevels')]
    public function testACodeWorksInATransactionOfTheHost(string $level): void
    {
        $this->bootWithRowLocks();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $connection = static::entityManager()->getConnection();
        $connection->executeStatement(($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'SET SESSION CHARACTERISTICS AS TRANSACTION' : 'SET SESSION TRANSACTION').' ISOLATION LEVEL '.$level);
        $this->beginBeforeTheController();

        foreach ([['recovery_code' => 'wrong'], ['recovery_code' => $this->codes[0]]] as $input) {
            $this->client->request('POST', self::CHALLENGE, $input);
            self::assertResponseRedirects('wrong' === $input['recovery_code'] ? self::CHALLENGE : self::DASHBOARD);
            $connection->commit();
        }
        self::assertCount(7, $this->service()->recoveryCodesOf($this->enrolment($this->agent) ?? throw new \LogicException('No enrolment.')));
        self::assertSame(2, $this->storedAttempts());
    }

    public static function isolationLevels(): iterable
    {
        yield ['READ COMMITTED'];
        yield ['REPEATABLE READ'];
        yield ['SERIALIZABLE'];
    }

    /** A trigger can skip a row without an error. */
    #[TestWith(['INSERT', 0])]
    #[TestWith(['UPDATE', 1])]
    public function testAnAttemptThatIsNotStoredIsNotTakenForCounted(string $write, int $stored): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $connection = static::entityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('A trigger of MySQL cannot skip a row.');
        }
        for ($i = 0; $i < $stored; ++$i) {
            self::assertNull($this->service()->countAttempt($enrolment));
        }
        if ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement('CREATE FUNCTION test_skip() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$');
        }
        $connection->executeStatement("CREATE TRIGGER test_skip BEFORE {$write} ON escalated_two_factor_attempts FOR EACH ROW "
            .($platform instanceof PostgreSQLPlatform ? 'EXECUTE FUNCTION test_skip()' : 'BEGIN SELECT RAISE(IGNORE); END'));

        try {
            $this->service()->countAttempt($enrolment);
            self::fail('The attempt was taken for counted.');
        } catch (ServiceUnavailableHttpException) {
            self::assertSame($stored, $this->storedAttempts());
        } finally {
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('DROP FUNCTION test_skip CASCADE');
            }
        }
    }

    /** @return iterable<string, array{int, \Closure(Connection, string): void, int}> */
    public static function changesMeanwhile(): iterable
    {
        $table = 'escalated_two_factor_attempts';
        yield 'another first attempt is stored' => [0, static function (Connection $real, string $key) use ($table): void {
            $real->insert($table, ['user_key' => $key, 'attempts' => 1, 'reset_at' => time() + 60]);
        }, 2];
        yield 'a new window begins' => [5, static function (Connection $real, string $key) use ($table): void {
            $real->update($table, ['attempts' => 1, 'reset_at' => time() + 60], ['user_key' => $key]);
        }, 2];
        yield 'the window ends' => [5, static function (Connection $real, string $key) use ($table): void {
            $real->update($table, ['reset_at' => time() - 1], ['user_key' => $key]);
        }, 1];
    }

    /** Another request can change the count between the steps. */
    #[DataProvider('changesMeanwhile')]
    public function testAnAttemptIsCountedWhenAnotherRequestChangesTheCount(int $before, \Closure $change, int $after): void
    {
        $this->boot();
        $real = static::entityManager()->getConnection();
        $key = hash('sha256', 'raced');
        if ($before > 0) {
            $real->insert('escalated_two_factor_attempts', ['user_key' => $key, 'attempts' => $before, 'reset_at' => time() + 60]);
        }
        $raced = false;
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static fn (string $sql, array $params = []): int => (int) $real->executeStatement($sql, $params));
        $connection->method('fetchAssociative')->willReturnCallback(static function (string $sql, array $params = []) use ($real, $change, $before, $key, &$raced): array|false {
            $first = !$raced;
            $raced = true;
            if ($first && $before > 0) {
                $change($real, $key);
            }
            $row = $real->fetchAssociative($sql, $params);
            if ($first && 0 === $before) {
                $change($real, $key);
            }

            return $row;
        });

        self::assertNull((new \ReflectionMethod(TwoFactorService::class, 'count'))->invoke($this->service(), $connection, 'raced', 'escalated_two_factor_attempts'));
        self::assertSame($after, (int) $real->fetchOne('SELECT attempts FROM escalated_two_factor_attempts WHERE user_key = ?', [$key]));
    }

    /** A trigger can skip the write that begins the new window and let the next one through. */
    public function testAnAttemptIsNotCountedInAWindowThatIsOver(): void
    {
        $this->boot();
        $real = static::entityManager()->getConnection();
        $key = hash('sha256', 'over');
        $real->insert('escalated_two_factor_attempts', ['user_key' => $key, 'attempts' => 1, 'reset_at' => time() - 1]);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static fn (string $sql, array $params = []): int => str_contains($sql, 'SET attempts = 0') ? 0 : (int) $real->executeStatement($sql, $params));
        $connection->method('fetchAssociative')->willReturnCallback(static fn (string $sql, array $params = []): array|false => $real->fetchAssociative($sql, $params));

        try {
            (new \ReflectionMethod(TwoFactorService::class, 'count'))->invoke($this->service(), $connection, 'over', 'escalated_two_factor_attempts');
            self::fail('The attempt was counted in a window that is over.');
        } catch (\RuntimeException) {
            self::assertSame(1, (int) $real->fetchOne('SELECT attempts FROM escalated_two_factor_attempts WHERE user_key = ?', [$key]));
        }
    }

    /** Whatever the collation: MySQL's default one takes the two for the same. */
    public function testUserKeysThatDifferInCaseAreCountedApart(): void
    {
        $this->boot();
        $count = new \ReflectionMethod(TwoFactorService::class, 'count');
        $connection = static::entityManager()->getConnection();
        for ($i = 0; $i < 5; ++$i) {
            self::assertNull($count->invoke($this->service(), $connection, 'AgentA', 'escalated_two_factor_attempts'));
        }

        self::assertNotNull($count->invoke($this->service(), $connection, 'AgentA', 'escalated_two_factor_attempts'));
        self::assertNull($count->invoke($this->service(), $connection, 'agenta', 'escalated_two_factor_attempts'));
    }

    /** With a write-ahead log the count itself would succeed, and the check after it fail. */
    #[DataProvider('codeRoutes')]
    public function testOnSqliteACodeIsRefusedInATransactionOfTheHost(string $route): void
    {
        $this->boot();
        if (!$this->onSqlite()) {
            self::markTestSkipped('SQLite only.');
        }
        static::entityManager()->getConnection()->executeQuery('PRAGMA journal_mode = WAL')->fetchOne();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        if (self::CHALLENGE !== $route) {
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
            self::assertResponseRedirects(self::DASHBOARD);
        }
        $attempts = $this->storedAttempts();
        $this->beginBeforeTheController();

        $this->client->request('POST', $route, ['recovery_code' => $this->codes[1]]);

        self::assertResponseStatusCodeSame(503);
        $this->rollBack();
        self::assertSame($attempts, $this->storedAttempts());
    }

    /** On PostgreSQL a write that changes nothing still fails a second request under REPEATABLE READ. */
    public function testARefusedCodeDoesNotWriteTheEnrolment(): void
    {
        $this->boot();
        if (!static::entityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL only.');
        }
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $row = static fn (): mixed => static::entityManager()->getConnection()->fetchOne('SELECT ctid::text FROM escalated_two_factors');
        $before = $row();

        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => 'AAAAAAAA-AAAAAAAA']);

        self::assertSame(1, $this->storedAttempts());
        self::assertSame($before, $row());
    }

    /** From REPEATABLE READ on, PostgreSQL refuses to lock a row that changed since the transaction read it. */
    public function testASimultaneousChangeIsAnsweredWithTryAgain(): void
    {
        $this->boot();
        $connection = static::entityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL only.');
        }
        $this->enrol($this->agent);
        $connection->executeStatement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->beginTransaction();
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $other = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());
        $other->executeStatement('UPDATE escalated_two_factors SET last_used_step = 1');
        $other->close();

        try {
            $this->service()->useRecoveryCode($enrolment, $this->codes[0]);
            self::fail('The code was accepted.');
        } catch (ServiceUnavailableHttpException $e) {
            self::assertSame(TwoFactorService::CHANGED, $e->getMessage());
        } finally {
            $this->rollBack();
        }
        self::assertCount(8, $this->service()->recoveryCodesOf($this->enrolment($this->agent) ?? throw new \LogicException('No enrolment.')));
    }

    /** A host with a schema or database per tenant selects it on the connection. */
    public function testAttemptsAreCountedInTheSchemaTheHostSelected(): void
    {
        $this->bootWithRowLocks();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $connection = static::entityManager()->getConnection();
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $tenant = 'escalated_test_'.bin2hex(random_bytes(6));
        $default = $postgres ? 'public' : (string) $connection->fetchOne('SELECT DATABASE()');
        $table = '.escalated_two_factor_attempts';
        $this->administrate("CREATE SCHEMA {$tenant}");
        try {
            $connection->executeStatement("CREATE TABLE {$tenant}{$table} ".($postgres ? "(LIKE {$default}{$table} INCLUDING ALL)" : "LIKE {$default}{$table}"));
            $connection->executeStatement($postgres ? 'SET search_path = "$user", public' : "USE {$tenant}");
            $connection->beginTransaction();
            if ($postgres) {
                // "$user" is then this role, and not the one that signs in.
                $this->administrate("CREATE ROLE {$tenant}");
                $connection->executeStatement("GRANT ALL ON SCHEMA {$tenant} TO {$tenant}");
                $connection->executeStatement("GRANT {$tenant} TO CURRENT_USER");
                $connection->executeStatement("SET LOCAL ROLE {$tenant}");
            }

            self::assertNull($this->service()->countAttempt($enrolment));

            $connection->rollBack();
            self::assertSame(1, (int) $connection->fetchOne("SELECT SUM(attempts) FROM {$tenant}{$table}"));
            self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM {$default}{$table}"));
        } finally {
            $this->rollBack();
            $connection->executeStatement($postgres ? 'SET search_path = public' : "USE {$default}");
            $connection->executeStatement("DROP SCHEMA {$tenant}".($postgres ? ' CASCADE' : ''));
        }
    }

    /** The database can refuse a write because of another request, for example while it holds the row. */
    #[DataProvider('refusedWrites')]
    public function testAWriteRefusedForAnotherRequestIsAnsweredWithTryAgain(string $table, \Closure $do): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $real = static::entityManager();
        $error = self::driverError('database is locked');
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('isAutoCommit')->willReturn(true);
        $refuse = static fn (string $sql): int => str_contains($sql, $table) ? throw new LockWaitTimeoutException($error, null) : 0;
        $connection->method('executeStatement')->willReturnCallback($refuse);
        $connection->method('insert')->willReturnCallback($refuse);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getConfiguration')->willReturn($real->getConfiguration());
        $em->method('getClassMetadata')->willReturnCallback($real->getClassMetadata(...));
        $em->method('getRepository')->willReturnCallback($real->getRepository(...));
        $em->method('getUnitOfWork')->willReturn($this->createMock(UnitOfWork::class));

        $this->expectException(ServiceUnavailableHttpException::class);
        $do(new TwoFactorService($em, new SecretSealer('test')), $enrolment, (int) $this->admin->getId());
    }

    public static function refusedWrites(): iterable
    {
        yield 'the count' => ['escalated_two_factor_attempts', static fn (TwoFactorService $service, TwoFactor $enrolment): ?int => $service->countAttempt($enrolment)];
        yield 'a first setup' => ['escalated_two_factors', static fn (TwoFactorService $service, TwoFactor $enrolment, int $other): array => $service->begin($other)];
    }

    /** A collation can take `AgentA` and `agenta` for one user. */
    public function testASetupOfAUserWithASimilarKeyIsNotFound(): void
    {
        $setup = (new TwoFactor())->setUserId('AgentA')->setMethod('totp')->setSealedSecret('kept')->setSealedRecoveryCodes('kept');
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($setup);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('getUnitOfWork')->willReturn($this->createMock(UnitOfWork::class));
        $service = new TwoFactorService($em, new SecretSealer('test'));

        self::assertSame($setup, $service->enrolmentFor('AgentA'));
        self::assertNull($service->enrolmentFor('agenta'), 'it could be replaced or removed');
        $setup->setIsEnabled(true);
        self::assertSame($setup, $service->enrolmentFor('agenta'), 'without one no code would be asked for');
    }

    /** On PostgreSQL a failed statement ends the transaction, unless a savepoint is restored. */
    public function testARefusedSetupLeavesTheTransactionOfTheHostUsable(): void
    {
        $this->boot();
        $connection = static::entityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL only.');
        }
        $id = (int) $this->agent->getId();
        $other = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());
        $other->beginTransaction();
        $other->executeStatement("INSERT INTO escalated_two_factors (user_id, method, is_enabled, created_at, updated_at) VALUES ({$id}, 'totp', false, now(), now())");
        $connection->executeStatement("SET lock_timeout = '100ms'");
        $connection->beginTransaction();

        try {
            $this->service()->begin($id);
            self::fail('The setup was stored.');
        } catch (ServiceUnavailableHttpException) {
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        } finally {
            $this->rollBack();
            $other->rollBack();
            $other->close();
        }
    }

    /** A restarted setup keeps its row, and an entity manager keeps what it has read. */
    public function testAnEnrolmentReadAgainIsTheStoredOne(): void
    {
        $this->boot();
        $em = static::entityManager();
        $id = (int) $this->agent->getId();
        $this->service()->begin($id);
        $first = $this->service()->pendingFor($id);
        self::assertNotNull($first);
        self::assertSame($first, $this->service()->pendingFor($id));
        $secret = $first->getSealedSecret();
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        $other = new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()), $sealer);
        $other->begin($id);

        $second = $this->service()->pendingFor($id);
        self::assertNotNull($second);
        self::assertNotSame($secret, $second->getSealedSecret());
        self::assertSame($secret, $first->getSealedSecret());
        self::assertFalse($this->service()->confirm($first), 'the replaced setup');

        self::assertTrue($other->confirm($other->pendingFor($id) ?? throw new \LogicException('No setup.')));
        self::assertTrue($this->service()->confirmedFor($id)?->isConfirmed());
        self::assertNull($this->service()->pendingFor($id));
    }

    /** The host may have changed the entity without saving it. */
    public function testAnEnrolmentWithAnUnsavedOwnerIsReadAnew(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $id = (int) $this->agent->getId();
        $changed = $this->service()->confirmedFor($id);
        self::assertNotNull($changed);
        $changed->setUserId((int) $this->admin->getId());

        self::assertSame($id, $this->service()->confirmedFor($id)?->getUserId());
        self::assertFalse($this->service()->useRecoveryCode($changed, $this->codes[0]));
        static::entityManager()->flush();
        self::assertSame((int) $this->admin->getId(), (int) static::entityManager()->getConnection()->fetchOne('SELECT user_id FROM escalated_two_factors'), 'the change of the host is still saved');
    }

    /** Another request may have read the earlier setup, and save a change of it later. */
    public function testALateChangeOfASetupDoesNotReachTheNextOne(): void
    {
        $this->boot();
        $em = static::entityManager();
        $id = (int) $this->agent->getId();
        $this->service()->begin($id);
        $this->service()->pendingFor($id)?->setIsEnabled(true);
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        (new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()), $sealer))->begin($id);

        $em->flush();

        self::assertNotNull($this->service()->pendingFor($id));
        self::assertNull($this->service()->confirmedFor($id));
    }

    public function testAChangeOfTheHostStaysPendingWhenTheDeleteFails(): void
    {
        $this->boot();
        $id = (int) $this->agent->getId();
        $this->service()->begin($id);
        $this->holdEnrolments();
        $pending = $this->service()->pendingFor($id);
        self::assertNotNull($pending);
        $pending->setMethod('host');

        foreach ([fn () => $this->service()->begin($id), fn () => $this->service()->removeChecked($pending, static fn (): ?array => null)] as $do) {
            try {
                $do();
                self::fail('The enrolment was deleted.');
            } catch (DriverException) {
            }
        }
        static::entityManager()->flush();

        self::assertSame('host', static::entityManager()->getConnection()->fetchOne('SELECT method FROM escalated_two_factors'));
    }

    /** DBAL opens the transaction with the first statement only, so none is active before. */
    public function testAnAttemptIsNotCountedInATransactionThatIsStillToBeOpened(): void
    {
        $this->bootWithRowLocks();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $em = static::entityManager();
        $host = DriverManager::getConnection($em->getConnection()->getParams(), $em->getConnection()->getConfiguration());
        $host->setAutoCommit(false);
        self::assertFalse($host->isTransactionActive());

        try {
            self::assertNull((new TwoFactorService(new EntityManager($host, $em->getConfiguration(), $em->getEventManager()), new SecretSealer('test')))->countAttempt($enrolment));
            if ($host->isTransactionActive()) {
                $host->rollBack();
            }
        } finally {
            $host->close();
        }

        self::assertSame(1, $this->storedAttempts());
    }

    /** An integer column stores `007` as 7. */
    public function testASetupIsFoundByAnIntegerKeyWithLeadingZeros(): void
    {
        $this->boot();
        $key = '00'.$this->agent->getId();
        $this->service()->begin($key);

        $secret = $this->service()->begin($key)['secret'];

        $pending = $this->service()->pendingFor($key);
        self::assertNotNull($pending);
        self::assertSame($secret, $this->service()->secretOf($pending));
    }

    /** The service answers with a copy when the managed enrolment has an unsaved change. */
    public function testAChangeThroughACopyReachesTheManagedEnrolment(): void
    {
        $this->boot();
        $em = static::entityManager();
        $id = (int) $this->agent->getId();
        $secret = $this->service()->begin($id)['secret'];
        $managed = $this->service()->pendingFor($id);
        self::assertNotNull($managed);
        $managed->setLastUsedStep(1)->setMethod('host');
        $copy = $this->service()->pendingFor($id);
        self::assertNotNull($copy);
        self::assertNotSame($managed, $copy);

        self::assertTrue($this->service()->confirm($copy, $this->code($secret)));
        self::assertTrue($managed->isConfirmed());

        $em->flush();
        $em->clear();
        $stored = $this->enrolment($this->agent);
        self::assertTrue($stored?->isConfirmed());
        self::assertSame('host', $stored->getMethod(), 'the change of the host is still saved');
    }

    /** A code used through a copy, in a removal that is refused after all. */
    public function testARefusedRemovalOfACopyLeavesTheManagedEnrolment(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $em = static::entityManager();
        $managed = $this->enrolment($this->agent);
        self::assertNotNull($managed);
        $managed->setLastUsedStep(123);
        $copy = $this->service()->confirmedFor((int) $this->agent->getId());
        self::assertNotNull($copy);
        self::assertNotSame($managed, $copy);

        $this->service()->removeChecked($copy, function (TwoFactor $confirmed): array {
            self::assertTrue($this->service()->useRecoveryCode($confirmed, $this->codes[0]));

            return ['code' => 'Refused.'];
        });

        self::assertCount(8, $this->service()->recoveryCodesOf($managed));
        $em->flush();
        $em->clear();
        $stored = $this->enrolment($this->agent);
        self::assertNotNull($stored);
        self::assertCount(8, $this->service()->recoveryCodesOf($stored));
        self::assertSame(123, $stored->getLastUsedStep());
    }

    /** An audit trigger, for example, must not record a change for each wrong code. */
    public function testARefusedCodeDoesNotUpdateTheEnrolment(): void
    {
        $this->boot();
        $connection = static::entityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite needs a write to lock.');
        }
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $connection->executeStatement('CREATE TABLE test_audit (id INTEGER)');
        $connection->executeStatement('CREATE TRIGGER test_audit_update AFTER UPDATE ON escalated_two_factors BEGIN INSERT INTO test_audit VALUES (NEW.id); END');

        self::assertFalse($this->service()->useRecoveryCode($enrolment, 'wrong'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM test_audit'));

        self::assertTrue($this->service()->useRecoveryCode($enrolment, $this->codes[0]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM test_audit'));
    }

    /** The host cannot commit it, so the code would work again. */
    public function testNoCodeIsAcceptedInATransactionThatCanOnlyBeRolledBack(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $connection = static::entityManager()->getConnection();
        $connection->beginTransaction();
        try {
            $connection->setRollbackOnly();
            $this->service()->useRecoveryCode($enrolment, $this->codes[0]);
            self::fail('The code was accepted.');
        } catch (ServiceUnavailableHttpException) {
            self::assertCount(8, $this->service()->recoveryCodesOf($enrolment));
        } finally {
            $connection->rollBack();
        }
    }

    /** Also when the check stores something before it returns an error. */
    #[TestWith([123])]
    #[TestWith([null], 'the step of the code itself')]
    public function testARefusedRemovalUndoesTheCheck(?int $step): void
    {
        $step ??= intdiv(time(), 30);
        $this->boot();
        $this->enrol($this->agent);
        $em = static::entityManager();
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $enrolment->setLastUsedStep($step);

        $errors = $this->service()->removeChecked($enrolment, function (TwoFactor $confirmed): array {
            self::assertTrue($this->service()->useRecoveryCode($confirmed, $this->codes[0]));
            $code = $this->code((string) $this->service()->secretOf($confirmed));
            self::assertTrue($this->service()->verifyAndConsume($confirmed, $code));

            return ['code' => 'Refused.'];
        });

        self::assertSame(['code' => 'Refused.'], $errors);
        self::assertCount(8, $this->service()->recoveryCodesOf($enrolment));
        self::assertSame($step, $enrolment->getLastUsedStep());
        $em->flush();
        $em->clear();
        $stored = $this->enrolment($this->agent);
        self::assertNotNull($stored);
        self::assertCount(8, $this->service()->recoveryCodesOf($stored));
        self::assertSame($step, $stored->getLastUsedStep(), 'the change of the host is still saved');
    }

    /** Between the two reads of an enrolment that the entity manager already has. */
    public function testASetupReplacedWhileItIsReadIsStillFound(): void
    {
        $this->boot();
        $em = static::entityManager();
        $id = (int) $this->agent->getId();
        $this->service()->begin($id);
        $first = $this->service()->pendingFor($id);
        self::assertNotNull($first);
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        $replace = static fn (): array => (new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()), $sealer))->begin($id);
        $between = new class($em, $replace) extends EntityManagerDecorator {
            public ?string $secret = null;

            public function __construct(EntityManagerInterface $wrapped, private readonly \Closure $replace)
            {
                parent::__construct($wrapped);
            }

            public function createQueryBuilder(): QueryBuilder
            {
                $this->secret ??= ($this->replace)()['secret'];

                return parent::createQueryBuilder();
            }
        };
        $service = new TwoFactorService($between, $sealer);

        $found = $service->enrolmentFor($id);

        self::assertNotNull($found);
        self::assertNotNull($between->secret);
        self::assertNotSame($first->getId(), $found->getId());
        self::assertSame($between->secret, $service->secretOf($found));
    }

    public function testARemovedEnrolmentIsForgottenWhenItHadChanged(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $em = static::entityManager();
        $managed = $this->enrolment($this->agent);
        $key = $managed?->getId();
        $em->getConnection()->executeStatement('UPDATE escalated_two_factors SET last_used_step = 1');
        $read = $this->service()->confirmedFor((int) $this->agent->getId());
        self::assertNotNull($read);
        self::assertNotSame($managed, $read);

        self::assertNull($this->service()->removeChecked($read, static fn (): ?array => null));
        self::assertNull($em->find(TwoFactor::class, $key));
    }

    public function testNoCodeIsCheckedWhenTheAttemptsCannotBeStored(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        static::entityManager()->getConnection()->executeStatement('ALTER TABLE escalated_two_factor_attempts RENAME TO missing_attempts');

        try {
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        } finally {
            static::entityManager()->getConnection()->executeStatement('ALTER TABLE missing_attempts RENAME TO escalated_two_factor_attempts');
        }

        self::assertResponseStatusCodeSame(503);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        self::assertCount(8, $this->service()->recoveryCodesOf($this->enrolment($this->agent) ?? throw new \LogicException('No enrolment.')));
    }

    /** A flush saves what the host has changed, also after the new setup. */
    public function testAnUnsavedChangeOfASetupDoesNotReachTheNextOne(): void
    {
        $this->boot();
        $id = (int) $this->agent->getId();
        $this->service()->begin($id);
        $this->service()->pendingFor($id)?->setIsEnabled(true)->setUserId((int) $this->admin->getId());

        $this->service()->begin($id);
        static::entityManager()->flush();

        self::assertNotNull($this->service()->pendingFor($id));
        self::assertNull($this->service()->enrolmentFor((int) $this->admin->getId()));
    }

    /** DBAL 3 reads a BIGINT as a string, and the service stores the step as an integer. */
    public function testAStepReadAsAStringIsNotTakenForAChange(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $em = static::entityManager();
        $em->getConnection()->executeStatement('UPDATE escalated_two_factors SET last_used_step = 5');
        $em->clear();
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $em->getClassMetadata(TwoFactor::class)->setFieldValue($enrolment, 'lastUsedStep', '5');

        self::assertSame($enrolment, $this->service()->confirmedFor((int) $this->agent->getId()));
    }

    public function testRecoveryCodesAreReadAsStored(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $id = (int) $this->agent->getId();
        $first = $this->service()->confirmedFor($id);
        self::assertNotNull($first);
        $em = static::entityManager();
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        $other = new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()), $sealer);
        self::assertTrue($other->useRecoveryCode($other->confirmedFor($id) ?? throw new \LogicException('No enrolment.'), $this->codes[0]));

        self::assertCount(7, $this->service()->recoveryCodesOf($this->service()->confirmedFor($id) ?? throw new \LogicException('No enrolment.')));
        self::assertCount(8, $this->service()->recoveryCodesOf($first), 'the one read before');
    }

    /** InnoDB ends the whole transaction on a deadlock, so the savepoint of the service is gone. */
    public function testADeadlockInATransactionOfTheHostIsAnsweredWithTryAgain(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $connection = static::entityManager()->getConnection();
        $connection->beginTransaction();

        try {
            $this->service()->removeChecked($enrolment, static function () use ($connection): never {
                $connection->executeStatement('ROLLBACK');
                throw new DeadlockException(self::driverError('Deadlock found'), null);
            });
            self::fail('The enrolment was removed.');
        } catch (ServiceUnavailableHttpException) {
        }

        try {
            $connection->commit();
            self::fail('The host takes its transaction for committed.');
        } catch (ConnectionException) {
            self::assertTrue($connection->isRollbackOnly());
        } finally {
            $connection->close();
        }
    }

    /** SQLite cannot commit while another connection is reading. */
    #[TestWith(['pdo_sqlite'])]
    #[TestWith(['sqlite3'])]
    public function testACommitRefusedForAReaderIsAnsweredWithTryAgain(string $driver): void
    {
        if (!\extension_loaded($driver)) {
            self::markTestSkipped($driver.' is not installed.');
        }
        $this->boot();
        if (!$this->onSqlite()) {
            self::markTestSkipped('SQLite only.');
        }
        $this->enrol($this->agent);
        $em = static::entityManager();
        $file = sys_get_temp_dir().'/escalated-two-factor-'.bin2hex(random_bytes(6)).'.db';
        $em->getConnection()->executeStatement("VACUUM INTO '{$file}'");
        $host = DriverManager::getConnection(['driver' => $driver, 'path' => $file], $em->getConnection()->getConfiguration());
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        $service = new TwoFactorService(new EntityManager($host, $em->getConfiguration(), $em->getEventManager()), $sealer);
        try {
            $host->executeStatement('PRAGMA busy_timeout = 100');
            $enrolment = $service->confirmedFor((int) $this->agent->getId());
            self::assertNotNull($enrolment);
            $reader = new \PDO('sqlite:'.$file);
            $rows = $reader->query('SELECT name FROM sqlite_master');
            $rows->fetch();

            try {
                $service->useRecoveryCode($enrolment, $this->codes[0]);
                self::fail('The code was accepted.');
            } catch (ServiceUnavailableHttpException) {
            }
            self::assertCount(8, $service->recoveryCodesOf($enrolment));
            try {
                $service->begin((int) $this->admin->getId());
                self::fail('The setup was stored.');
            } catch (ServiceUnavailableHttpException) {
            }
            $rows->closeCursor();
            self::assertNull($service->pendingFor((int) $this->admin->getId()));
            $service->begin((int) $this->admin->getId());
            self::assertTrue($service->useRecoveryCode($enrolment, $this->codes[0]), 'the code was not used up');
        } finally {
            $rows = $reader = null;
            $host->close();
            unset($service);
            gc_collect_cycles();
            @unlink($file);
        }
    }

    private static function driverError(string $message): Driver\Exception
    {
        return new class($message) extends \RuntimeException implements Driver\Exception {
            public function getSQLState(): ?string
            {
                return null;
            }
        };
    }

    /** `lock_timeout` ends the wait for a row that another transaction holds. */
    public function testALockTimeoutIsAnsweredWithTryAgain(): void
    {
        $this->boot();
        $connection = static::entityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL only.');
        }
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $other = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());
        $other->beginTransaction();
        $other->executeStatement('UPDATE escalated_two_factors SET last_used_step = 1');
        $connection->executeStatement("SET lock_timeout = '100ms'");

        try {
            $this->expectException(ServiceUnavailableHttpException::class);
            $this->service()->useRecoveryCode($enrolment, $this->codes[0]);
        } finally {
            $other->rollBack();
            $other->close();
        }
    }

    /** The role that signs in may not see the schema of the tenant, and would count in `public`. */
    public function testACodeIsRefusedWhenOnlyTheRoleOfTheHostSeesTheAttempts(): void
    {
        $this->boot();
        $em = static::entityManager();
        $connection = $em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL only.');
        }
        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $tenant = 'escalated_test_'.bin2hex(random_bytes(6));
        $login = $tenant.'_login';
        $host = DriverManager::getConnection(['user' => $login, 'password' => 'test'] + $connection->getParams(), $connection->getConfiguration());
        $made = [];
        try {
            foreach ([
                "CREATE ROLE {$tenant}" => "DROP ROLE {$tenant}",
                "CREATE ROLE {$login} LOGIN NOINHERIT PASSWORD 'test' IN ROLE {$tenant}" => "DROP ROLE {$login}",
                "CREATE SCHEMA {$tenant}" => "DROP SCHEMA {$tenant} CASCADE",
                "GRANT USAGE ON SCHEMA {$tenant} TO {$tenant}" => "REVOKE USAGE ON SCHEMA {$tenant} FROM {$tenant}",
                "GRANT ALL ON escalated_two_factor_attempts TO {$login}" => "REVOKE ALL ON escalated_two_factor_attempts FROM {$login}",
            ] as $make => $drop) {
                $this->administrate($make);
                $made[] = $drop;
            }
            $connection->executeStatement("CREATE TABLE {$tenant}.escalated_two_factor_attempts (LIKE public.escalated_two_factor_attempts INCLUDING ALL)");
            $connection->executeStatement("GRANT ALL ON {$tenant}.escalated_two_factor_attempts TO {$tenant}");
            $host->executeStatement('SET search_path = "$user", public');
            $host->beginTransaction();
            $host->executeStatement("SET LOCAL ROLE {$tenant}");
            $service = new TwoFactorService(new EntityManager($host, $em->getConfiguration(), $em->getEventManager()), new SecretSealer('test'));

            try {
                $service->countAttempt($enrolment);
                self::fail('The attempt was counted.');
            } catch (ServiceUnavailableHttpException) {
            }
            self::assertSame(0, $this->storedAttempts());
        } finally {
            $host->close();
            foreach (array_reverse($made) as $drop) {
                $connection->executeStatement($drop);
            }
        }
    }

    /** No transaction of DBAL is open there, but nothing is committed either. */
    public function testAnAttemptIsCommittedWhenTheDriverOptionsTurnThatOff(): void
    {
        $this->boot();
        $real = static::entityManager()->getConnection();
        if (!$real->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('A MySQL option.');
        }
        $params = $real->getParams();
        $params['driverOptions'][\PDO::ATTR_AUTOCOMMIT] = false;
        $host = DriverManager::getConnection($params, $real->getConfiguration());

        $this->enrol($this->agent);
        $enrolment = $this->enrolment($this->agent);
        self::assertNotNull($enrolment);
        $em = static::entityManager();
        $service = new TwoFactorService(new EntityManager($host, $em->getConfiguration(), $em->getEventManager()), new SecretSealer('test'));

        self::assertNull($service->countAttempt($enrolment));
        $host->beginTransaction();
        self::assertNull($service->countAttempt($enrolment));
        $host->rollBack();
        $host->close();
        self::assertSame(2, $this->storedAttempts());
    }

    public static function mixes(): iterable
    {
        yield 'kept, then rolled back' => [4, 1, true];
        yield 'rolled back, then kept' => [1, 4, false];
    }

    /** The count would not survive a rollback, so the code is not checked. */
    #[DataProvider('codeRoutes')]
    public function testACodeIsRefusedWhenTheAttemptCannotBeCounted(string $route): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        if (self::CHALLENGE !== $route) {
            $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
            self::assertResponseRedirects(self::DASHBOARD);
        }
        $codes = $this->storedRecoveryCodes();
        $attempts = $this->storedAttempts();
        $this->beginBeforeTheController();
        // The connection in use stays open; no other one can be made.
        static::entityManager()->getConnection()->getConfiguration()->setMiddlewares([new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class($driver) extends AbstractDriverMiddleware {
                    public function connect(array $params): Driver\Connection
                    {
                        throw new \RuntimeException('Too many connections.');
                    }
                };
            }
        }]);

        $this->client->request('POST', $route, ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(503);
        self::assertSame('60', $this->client->getResponse()->headers->get('Retry-After'));
        $this->rollBack();
        self::assertSame($codes, $this->storedRecoveryCodes());
        self::assertSame($attempts, $this->storedAttempts());
        self::assertTrue($this->enrolment($this->agent)?->isConfirmed());
    }

    /** The rollback gives the code back, so the session must not keep the pass. */
    #[DataProvider('failures')]
    public function testAPassIsNotKeptWhenTheRequestFails(bool $redirected): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $before = $this->storedRecoveryCodes();
        $rollsBack = !$this->onSqlite();
        $this->beginBeforeTheController($rollsBack);
        $fail = true;
        static::getContainer()->get('event_dispatcher')->addListener('kernel.response', static function () use (&$fail): void {
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('The host failed.');
            }
        });

        if ($redirected) {
            static::getContainer()->get('event_dispatcher')->addListener('kernel.exception', static function (ExceptionEvent $event): void {
                $event->setResponse(new RedirectResponse('/host/sorry'));
            }, 4096);
        }

        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseStatusCodeSame($redirected ? 302 : 500);
        self::assertFalse($fail);
        $this->rollBack();
        if ($rollsBack) {
            self::assertSame($before, $this->storedRecoveryCodes());
        }
        self::assertFalse(TwoFactorSession::passed($this->client->getRequest()->getSession(), (int) $this->agent->getId()));
        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::CHALLENGE);
        $this->rollBack();
    }

    public static function failures(): iterable
    {
        yield 'error' => [false];
        yield 'redirect of a host listener' => [true];
    }

    /** Nor does a sub-request that fails take the new pass away. */
    public function testAPassOfAnEarlierRequestIsKeptWhenARequestFails(): void
    {
        $this->bootEnrolledAndPassed();
        $userId = (int) $this->agent->getId();
        $mode = 'main';
        static::getContainer()->get('event_dispatcher')->addListener('kernel.response', static function (ResponseEvent $event) use (&$mode): void {
            if (!$event->isMainRequest() || '' === $mode) {
                return;
            }
            $was = $mode;
            $mode = '';
            if ('main' === $was) {
                throw new \RuntimeException('The host failed.');
            }
            $sub = $event->getRequest()->duplicate(attributes: ['_controller' => static fn () => throw new \RuntimeException('The fragment failed.')] + $event->getRequest()->attributes->all());
            self::assertSame(500, $event->getKernel()->handle($sub, HttpKernelInterface::SUB_REQUEST)->getStatusCode());
        });

        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[1]]);
        self::assertResponseStatusCodeSame(500);
        self::assertTrue(TwoFactorSession::passed($this->client->getRequest()->getSession(), $userId), 'passed before');

        $this->client->loginUser($this->agent);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->agent);
        $mode = 'sub';
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[2]]);
        self::assertResponseRedirects(self::DASHBOARD);
        self::assertSame('', $mode);
        self::assertTrue(TwoFactorSession::passed($this->client->getRequest()->getSession(), $userId), 'passed now');
    }

    /** The enrolment is removed and a new setup started after the attempt was counted. */
    public function testASetupThatReplacedTheEnrolmentIsNotRemoved(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $service = new class(static::entityManager(), static::getContainer()->get(SecretSealer::class), static::getContainer()->get(AccessFeatures::class)) extends TwoFactorService {
            public ?\Closure $meanwhile = null;

            public function countAttempt(TwoFactor $confirmed): ?int
            {
                $wait = parent::countAttempt($confirmed);
                ($this->meanwhile ?? static fn () => null)();

                return $wait;
            }
        };
        static::getContainer()->set(TwoFactorService::class, $service);
        $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseRedirects(self::DASHBOARD);
        $newest = '';
        $service->meanwhile = function () use ($userId, &$newest): void {
            $this->asAnotherRequest(static function (TwoFactorService $other) use ($userId, &$newest): void {
                $other->remove($userId);
                $newest = $other->begin($userId)['secret'];
            });
        };

        $this->client->request('POST', self::ENROL.'/disable', ['recovery_code' => $this->codes[1]]);
        self::assertResponseRedirects(self::ENROL);
        self::assertSame([['code' => TwoFactorService::CHANGED]], $this->flash('errors'));
        self::assertSame([], $this->flash('success'));
        static::entityManager()->clear();
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        self::assertSame($newest, $this->service()->secretOf($pending));
    }

    /** A setup confirmed after the read that decided on the count. */
    #[DataProvider('codeRoutes')]
    public function testACodeIsNotCheckedWithoutACount(string $route, int $reads): void
    {
        $this->boot();
        $service = new class(static::entityManager(), static::getContainer()->get(SecretSealer::class), static::getContainer()->get(AccessFeatures::class)) extends TwoFactorService {
            public int $reads = 0;
            public ?\Closure $meanwhile = null;

            public function confirmedFor(int|string|null $userId): ?TwoFactor
            {
                return $this->read(parent::confirmedFor($userId));
            }

            public function enrolmentFor(int|string $userId): ?TwoFactor
            {
                return $this->read(parent::enrolmentFor($userId));
            }

            private function read(?TwoFactor $twoFactor): ?TwoFactor
            {
                if (0 === --$this->reads) {
                    ($this->meanwhile ?? throw new \LogicException('Nothing to run.'))();
                }

                return $twoFactor;
            }
        };
        $service->meanwhile = fn () => $this->asAnotherRequest(static function (TwoFactorService $service, TwoFactor $other): void {
            self::assertTrue($service->confirm($other));
        });
        static::getContainer()->set(TwoFactorService::class, $service);
        $secret = $service->begin((int) $this->agent->getId())['secret'];
        $this->client->loginUser($this->agent);
        $service->reads = $reads;

        $this->client->request('POST', $route, ['code' => $this->code($secret)]);
        self::assertResponseStatusCodeSame(303);

        static::entityManager()->clear();
        $enrolment = $this->enrolment($this->agent);
        self::assertTrue($enrolment?->isConfirmed());
        self::assertNull($enrolment->getLastUsedStep());
    }

    /** With the reads of the enrolment up to the one that decides on the count. */
    public static function codeRoutes(): iterable
    {
        yield 'challenge' => [self::CHALLENGE, 1];
        yield 'disable' => [self::ENROL.'/disable', 2];
    }

    /** The code of a confirmed enrolment is only checked where it is counted. */
    public function testASetupConfirmedMeanwhileDoesNotAcceptACodeAsPending(): void
    {
        $this->boot();
        $userId = (int) $this->agent->getId();
        $secret = $this->service()->begin($userId)['secret'];
        $pending = $this->service()->pendingFor($userId);
        self::assertNotNull($pending);
        $this->asAnotherRequest(static function (TwoFactorService $service, TwoFactor $other): void {
            self::assertTrue($service->confirm($other));
        });

        self::assertFalse($this->service()->verifyAndConsume($pending, $this->code($secret)));
    }

    public function testAPendingSetupIsRemovedWithoutACode(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);
        $this->client->request('POST', self::ENROL.'/setup');
        self::assertNotNull($this->enrolment($this->agent));

        // Once with the setup, once with nothing to remove.
        for ($i = 0; $i < 2; ++$i) {
            $this->client->request('POST', self::ENROL.'/disable');
            self::assertResponseRedirects(self::ENROL);
            self::assertSame([], $this->flash('errors'));
            static::entityManager()->clear();
            self::assertNull($this->enrolment($this->agent));
        }
    }

    public function testCustomersCannotEnrol(): void
    {
        $this->boot();
        $customer = new TestUser('customer@example.com');
        static::entityManager()->persist($customer);
        static::entityManager()->flush();
        $this->client->loginUser($customer);

        $this->client->request('GET', self::ENROL);
        self::assertResponseStatusCodeSame(403);
    }

    // ---- Required ----------------------------------------------------------

    public function testWhenRequiredStaffWithoutAnEnrolmentMustEnrolFirst(): void
    {
        $this->boot(['access' => ['two_factor' => true], 'two_factor' => ['required' => true]]);
        $this->client->loginUser($this->agent);

        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::ENROL);
        $this->client->request('GET', '/support/admin/departments');
        self::assertResponseRedirects(self::ENROL);
        $this->json('GET', '/support/agent/tickets');
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->body()['two_factor_required']);

        $page = $this->visit(self::ENROL);
        self::assertTrue($page['props']['required']);
        self::assertTrue($this->shared()['two_factor_required']);
        $this->client->request('POST', self::ENROL.'/setup');
        self::assertNotEmpty($this->flash('two_factor_setup'));
    }

    public function testWhenNotRequiredStaffWithoutAnEnrolmentGetIn(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->visit(self::DASHBOARD);
        self::assertFalse($this->shared()['two_factor_required']);
    }

    public function testTheSettingWinsOverTheConfig(): void
    {
        $this->boot();
        $this->client->loginUser($this->admin);
        $this->visit(self::DASHBOARD);

        $this->settings()->set('two_factor_required', '1');
        $this->client->request('GET', self::DASHBOARD);
        self::assertResponseRedirects(self::ENROL);
    }

    public function testASavedSettingTurnsTheConfiguredRequirementOff(): void
    {
        $this->boot(['access' => ['two_factor' => true], 'two_factor' => ['required' => true]]);
        $this->settings()->set('two_factor_required', '0');
        $this->client->loginUser($this->admin);
        $this->visit(self::DASHBOARD);
    }

    public function testAnAdminSavesTheRequirementFromTheTwoFactorPage(): void
    {
        $this->boot();
        $this->client->loginUser($this->admin);

        $this->inertia('POST', '/support/admin/settings', ['two_factor_required' => true]);
        self::assertResponseRedirects(self::ENROL);
        self::assertTrue($this->settings()->getBool('two_factor_required'));
        self::assertTrue($this->visit(self::ENROL)['props']['required']);

        // Once required, the admin must enrol before reaching any other screen.
        $this->inertia('POST', '/support/admin/settings', ['two_factor_required' => false]);
        self::assertResponseRedirects(self::ENROL);
        self::assertTrue($this->settings()->getBool('two_factor_required'));

        $secret = $this->enrol($this->admin);
        $this->client->request('POST', self::CHALLENGE, ['code' => $this->code($secret)]);
        $this->inertia('POST', '/support/admin/settings', ['two_factor_required' => false]);
        self::assertResponseRedirects(self::ENROL);
        self::assertFalse($this->settings()->getBool('two_factor_required', true));
    }

    // ---- Reset -------------------------------------------------------------

    public function testTheResetCommandRemovesAnEnrolment(): void
    {
        $this->boot();
        $this->enrol($this->agent);
        $reset = new CommandTester((new Application(static::$kernel))->find('escalated:two-factor:reset'));

        self::assertSame(0, $reset->execute(['user' => 'agent@example.com']));
        static::entityManager()->clear();
        self::assertNull($this->enrolment($this->agent));
        self::assertSame(0, $reset->execute(['user' => (string) $this->agent->getId()]), 'no enrolment is not an error');
        self::assertSame(1, $reset->execute(['user' => 'nobody@example.com']));
    }

    // ---- Helpers -------------------------------------------------------------

    /**
     * @param array<string, mixed> $config
     */
    private function boot(array $config = ['access' => ['two_factor' => true]], array $extensions = []): void
    {
        $this->client = static::clientWithSchema(['escalated' => ['user_class' => TestUser::class, ...$config], 'extensions' => $extensions]);

        $em = static::entityManager();
        $this->admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
        $this->agent = new TestUser('agent@example.com');
        $em->persist($this->admin);
        $em->persist($this->agent);
        $em->flush();
        foreach ([$this->admin, $this->agent] as $user) {
            $em->persist((new AgentProfile())->setUserId((int) $user->getId()));
        }
        $em->flush();

        $seeder = static::getContainer()->get(PermissionSeeder::class);
        \assert($seeder instanceof PermissionSeeder);
        $seeder->seed();
    }

    /** SQLite cannot count next to an open transaction; there the code is refused. */
    private function bootWithRowLocks(): void
    {
        $this->boot();
        if ($this->onSqlite()) {
            self::markTestSkipped('Needs a second connection that can write.');
        }
    }

    private function onSqlite(): bool
    {
        return static::entityManager()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private function storedAttempts(): int
    {
        return (int) static::entityManager()->getConnection()->fetchOne('SELECT SUM(attempts) FROM escalated_two_factor_attempts');
    }

    /** A host that runs its controllers in a transaction; {@see rollBack()} ends it. */
    private function beginBeforeTheController(bool &$open = true): void
    {
        $connection = static::entityManager()->getConnection();
        static::getContainer()->get('event_dispatcher')->addListener('kernel.controller_arguments', static function () use ($connection, &$open): void {
            if ($open) {
                $connection->beginTransaction();
            }
        });
    }

    private function rollBack(): void
    {
        $connection = static::entityManager()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        static::entityManager()->clear();
    }

    /**
     * A confirmed enrolment made the way the enrolment screen makes one; the
     * secret, with the recovery codes in $this->codes.
     */
    private function enrol(TestUser $user): string
    {
        $service = $this->service();
        $enrolment = $service->begin((int) $user->getId());
        $twoFactor = $service->pendingFor((int) $user->getId());
        self::assertNotNull($twoFactor);
        $service->confirm($twoFactor);
        $this->codes = $enrolment['recovery_codes'];

        return $enrolment['secret'];
    }

    /** The agent, enrolled and past the challenge (with the first recovery code); the secret. */
    private function bootEnrolledAndPassed(): string
    {
        $this->boot();
        $secret = $this->enrol($this->agent);
        $this->client->loginUser($this->agent);
        $this->client->request('POST', self::CHALLENGE, ['recovery_code' => $this->codes[0]]);
        self::assertResponseRedirects(self::DASHBOARD);

        return $secret;
    }

    /** The sealed recovery codes as stored: they change whenever one is used. */
    /**
     * Run `$use` with an entity manager of its own, so nothing this test has
     * loaded is refreshed.
     *
     * @param callable(TwoFactorService, TwoFactor): void $use
     */
    private function asAnotherRequest(callable $use): void
    {
        $em = static::entityManager();
        $sealer = static::getContainer()->get(SecretSealer::class);
        \assert($sealer instanceof SecretSealer);
        $service = new TwoFactorService(new EntityManager($em->getConnection(), $em->getConfiguration()), $sealer);
        $userId = (int) $this->agent->getId();
        $twoFactor = $service->confirmedFor($userId) ?? $service->pendingFor($userId);
        self::assertNotNull($twoFactor);
        $use($service, $twoFactor);
    }

    /**
     * Run `$use` as another request, once an enrolment `$when` accepts is loaded.
     *
     * @param \Closure(TwoFactor): bool                   $when
     * @param \Closure(TwoFactorService, TwoFactor): void $use
     */
    private function onceLoaded(\Closure $when, \Closure $use): void
    {
        $listener = new class($when, fn () => $this->asAnotherRequest($use)) {
            private bool $done = false;

            public function __construct(private readonly \Closure $when, private readonly \Closure $run)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                $row = $event->getObject();
                if (!$this->done && $row instanceof TwoFactor && ($this->when)($row)) {
                    $this->done = true;
                    ($this->run)();
                }
            }
        };
        static::entityManager()->getEventManager()->addEventListener('postLoad', $listener);
    }

    /** Needs more than the rights on the test database: skipped without them, except in CI. */
    private function administrate(string $sql): void
    {
        try {
            static::entityManager()->getConnection()->executeStatement($sql);
        } catch (DriverException $e) {
            // 42501 on PostgreSQL; on MySQL access denied to a database, a command or a privilege.
            if (false !== getenv('CI') || ('42501' !== $e->getSQLState() && !\in_array($e->getCode(), [1044, 1142, 1227], true))) {
                throw $e;
            }
            self::markTestSkipped('The database user may not run: '.$sql);
        }
    }

    /** A row that refers to each enrolment stops its delete. */
    private function holdEnrolments(): void
    {
        $connection = static::entityManager()->getConnection();
        if (false !== stripos($connection->getDatabasePlatform()::class, 'sqlite')) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
        $connection->executeStatement('CREATE TABLE test_holds (two_factor_id INTEGER NOT NULL, FOREIGN KEY (two_factor_id) REFERENCES escalated_two_factors (id))');
        $connection->executeStatement('INSERT INTO test_holds SELECT id FROM escalated_two_factors');
    }

    private function storedRecoveryCodes(): string
    {
        return (string) static::entityManager()->getConnection()->fetchOne('SELECT recovery_codes FROM escalated_two_factors');
    }

    private function enrolment(TestUser $user): ?TwoFactor
    {
        return static::entityManager()->getRepository(TwoFactor::class)->findOneBy(['userId' => $user->getId()]);
    }

    private function code(string $secret): string
    {
        $totp = new Google2FA();

        return $totp->oathTotp($secret, $totp->getTimestamp());
    }

    /** Six digits that no time step near now gives. */
    private function wrongCode(string $secret): string
    {
        $totp = new Google2FA();
        $near = array_map(static fn (int $drift): string => $totp->oathTotp($secret, $totp->getTimestamp() + $drift), range(-3, 3));
        for ($wrong = 0; \in_array($code = \sprintf('%06d', $wrong), $near, true); ++$wrong) {
        }

        return $code;
    }

    /** Sign in again through the host firewall (dispatches LoginSuccessEvent). */
    private function signIn(TestUser $user): void
    {
        $this->client->request('POST', '/test-login', ['email' => $user->getEmail()]);
        self::assertResponseIsSuccessful();
    }

    private function service(): TwoFactorService
    {
        $service = static::getContainer()->get(TwoFactorService::class);
        \assert($service instanceof TwoFactorService);

        return $service;
    }

    private function settings(): SettingsService
    {
        $settings = static::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);

        return $settings;
    }

    /** The ID of the session the last request ended with. */
    private function sessionId(): string
    {
        return $this->client->getRequest()->getSession()->getId();
    }

    /**
     * @return list<mixed>
     */
    private function flash(string $type): array
    {
        return $this->client->getRequest()->getSession()->getFlashBag()->peek($type);
    }

    /**
     * @return array<string, mixed>
     */
    private function visit(string $uri): array
    {
        $this->inertia('GET', $uri);
        self::assertResponseIsSuccessful($uri);
        $page = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($page);

        return $page;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function inertia(string $method, string $uri, array $body = []): void
    {
        $this->client->request($method, $uri, server: [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_ACCEPT' => 'text/html, application/xhtml+xml',
            'CONTENT_TYPE' => 'application/json',
        ], content: 'GET' === $method ? null : (string) json_encode($body));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(string $method, string $uri, array $body = []): void
    {
        $this->client->request($method, $uri, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: 'GET' === $method ? null : (string) json_encode($body));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function shared(): array
    {
        $shared = $this->client->getRequest()->attributes->get('_escalated_shared');
        self::assertIsArray($shared);

        return $shared;
    }
}
