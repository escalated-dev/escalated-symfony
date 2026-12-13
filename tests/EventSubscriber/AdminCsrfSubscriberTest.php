<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\EventSubscriber;

use Escalated\Symfony\EventSubscriber\AdminCsrfSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AdminCsrfSubscriberTest extends TestCase
{
    public static function browserRequests(): iterable
    {
        yield 'fetch metadata' => ['Sec-Fetch-Site', 'same-origin'];
        yield 'origin' => ['Origin', 'https://desk.example.test:9443'];
        yield 'referring page' => ['Referer', 'https://desk.example.test:9443/admin/settings'];
    }

    #[DataProvider('browserRequests')]
    public function testSameOriginSubmissionsProceed(string $header, string $value): void
    {
        $event = $this->event();
        $event->getRequest()->headers->set($header, $value);
        (new AdminCsrfSubscriber())->onRequest($event);
        self::assertFalse($event->hasResponse());
    }

    public function testAHostCanSupplyASessionTokenWhenOriginHeadersAreUnavailable(): void
    {
        $event = $this->event();
        $event->getRequest()->headers->set('X-CSRF-TOKEN', 'form-token');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->expects(self::once())->method('isTokenValid')->with(self::callback(
            static fn (CsrfToken $token): bool => 'escalated.admin' === $token->getId() && 'form-token' === $token->getValue(),
        ))->willReturn(true);

        (new AdminCsrfSubscriber($tokens))->onRequest($event);
        self::assertFalse($event->hasResponse());
    }

    private function event(): RequestEvent
    {
        $request = Request::create('https://desk.example.test:9443/support/admin/settings', 'POST');
        $request->attributes->set('_route', 'escalated.admin.settings.update');

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
