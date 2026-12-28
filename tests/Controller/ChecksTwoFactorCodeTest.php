<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Controller;

use Escalated\Symfony\Controller\ChecksTwoFactorCode;
use Escalated\Symfony\Service\TwoFactorService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

final class ChecksTwoFactorCodeTest extends TestCase
{
    /**
     * A storage that drops what is saved in the transaction until it was used
     * outside it. Every attempt is still counted while the row is held.
     */
    public function testAnAttemptThatWasNotStoredIsCountedAgainUnderTheLock(): void
    {
        $storage = new class implements StorageInterface {
            public bool $locked = false;
            /** @var list<bool> whether the row was held, per attempt of the user */
            public array $counted = [];
            private bool $exists = false;
            private InMemoryStorage $inner;

            public function __construct()
            {
                $this->inner = new InMemoryStorage();
            }

            public function save(LimiterStateInterface $limiterState): void
            {
                $this->exists = $this->exists || !$this->locked;
                if (!$this->exists) {
                    return;
                }
                if (str_contains($limiterState->getId(), 'user-7')) {
                    $this->counted[] = $this->locked;
                }
                $this->inner->save($limiterState);
            }

            public function fetch(string $limiterStateId): ?LimiterStateInterface
            {
                return $this->inner->fetch($limiterStateId);
            }

            public function delete(string $limiterStateId): void
            {
                $this->inner->delete($limiterStateId);
            }
        };
        $service = $this->createMock(TwoFactorService::class);
        $service->method('countAttempt')->willReturnCallback(static function (int $userId, callable $count) use ($storage): mixed {
            $storage->locked = true;
            try {
                return $count();
            } finally {
                $storage->locked = false;
            }
        });
        $limiter = new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'], $storage);
        $controller = new class($service, $limiter) {
            use ChecksTwoFactorCode;

            public function __construct(private readonly TwoFactorService $twoFactor, private readonly RateLimiterFactory $limiter)
            {
            }

            public function attempt(): ?Response
            {
                return $this->tooManyTwoFactorAttempts(7);
            }
        };

        for ($i = 0; $i < 5; ++$i) {
            self::assertNull($controller->attempt());
        }
        self::assertSame(429, $controller->attempt()?->getStatusCode());
        self::assertSame(array_fill(0, 5, true), $storage->counted);
    }
}
