<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller;

use Escalated\Symfony\Entity\TwoFactor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * The check of a submitted `code` or `recovery_code`, shared by the challenge
 * and by turning two-factor off. The controller has the `limiter`, `twoFactor`
 * and `logger` properties.
 */
trait ChecksTwoFactorCode
{
    /**
     * Count an attempt: 5 per minute per user, over both routes. The 429 to
     * answer when there are none left, else null.
     */
    private function tooManyTwoFactorAttempts(int|string $userKey): ?Response
    {
        $limiter = $this->limiter->create('user-'.$userKey);
        // Null when the attempt was not stored; checked under the same lock.
        $count = static function () use ($limiter): ?RateLimit {
            $limit = $limiter->consume();

            return $limit->isAccepted() && $limiter->consume(0)->getRemainingTokens() > $limit->getRemainingTokens() ? null : $limit;
        };
        $limit = $this->twoFactor->countAttempt($userKey, $count);
        if (null === $limit) {
            // A pool in the same database cannot create its table inside the
            // transaction: let it do so with another key, then count again.
            $this->limiter->create('storage')->consume();
            $limit = $this->twoFactor->countAttempt($userKey, $count);
        }
        if (null === $limit || $limit->isAccepted()) {
            return null;
        }

        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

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
