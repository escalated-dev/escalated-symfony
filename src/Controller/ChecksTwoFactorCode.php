<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller;

use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\EventSubscriber\TwoFactorSubscriber;
use Escalated\Symfony\Security\TwoFactorSession;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The check of a submitted `code` or `recovery_code`, shared by the challenge
 * and by turning two-factor off. The controller has the `twoFactor` and
 * `logger` properties.
 */
trait ChecksTwoFactorCode
{
    /**
     * Count an attempt on the enrolment whose code is checked next: 5 per
     * minute, over both routes. The 429 to answer when there are none left,
     * else null.
     */
    private function tooManyTwoFactorAttempts(TwoFactor $confirmed): ?Response
    {
        $retryAfter = $this->twoFactor->countAttempt($confirmed);
        if (null === $retryAfter) {
            return null;
        }

        return new JsonResponse(
            ['message' => 'Too many two-factor attempts. Try again in a minute.'],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter],
        );
    }

    /**
     * The code a request carries, or null without one.
     *
     * @return array{field: string, value: string}|null
     */
    private static function submittedTwoFactorCode(Request $request): ?array
    {
        $payload = self::payload($request);
        foreach (['recovery_code', 'code'] as $field) {
            $value = $payload[$field] ?? null;
            if (\is_string($value) && '' !== trim($value)) {
                return ['field' => $field, 'value' => $value];
            }
        }

        return null;
    }

    /**
     * Use up a submitted code: null when it is valid, else the error on the
     * field that was sent.
     *
     * @param array{field: string, value: string}|null $submitted
     *
     * @return array<string, string>|null
     */
    private function twoFactorCodeError(Request $request, TwoFactor $twoFactor, ?array $submitted, string $refusedLog): ?array
    {
        if (null === $submitted) {
            return ['code' => 'Enter the code from your authenticator app.'];
        }

        ['field' => $field, 'value' => $value] = $submitted;
        $usingRecovery = 'recovery_code' === $field;
        $passed = $usingRecovery
            ? \strlen($value) <= 64 && $this->twoFactor->useRecoveryCode($twoFactor, $value)
            : \strlen($value) <= 16 && $this->twoFactor->verifyAndConsume($twoFactor, $value);

        if ($passed) {
            return null;
        }

        $this->logger->notice($refusedLog, ['user_id' => $twoFactor->getUserId(), 'ip' => $request->getClientIp()]);

        return $usingRecovery
            ? ['recovery_code' => 'That recovery code is not valid.']
            : ['code' => 'That code is not valid. If you have just used it, wait for the next one.'];
    }

    /** Mark the session as passed, noting on the request when that is new ({@see TwoFactorSubscriber}). */
    private static function passTwoFactor(Request $request, int|string $userKey): void
    {
        $session = $request->getSession();
        if (!TwoFactorSession::passed($session, $userKey)) {
            $request->attributes->set(TwoFactorSubscriber::PASSED_NOW, true);
        }
        TwoFactorSession::markPassed($session, $userKey);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(Request $request): array
    {
        $content = (string) $request->getContent();
        if ('' !== $content && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $decoded = json_decode($content, true);

            return \is_array($decoded) ? $decoded : [];
        }

        return $request->request->all();
    }
}
