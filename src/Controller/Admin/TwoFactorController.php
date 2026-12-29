<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Admin;

use Escalated\Symfony\Controller\ChecksTwoFactorCode;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\EventSubscriber\TwoFactorSubscriber;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\EnsureAdminVoter;
use Escalated\Symfony\Security\EnsureAgentVoter;
use Escalated\Symfony\Security\RequiresFeature;
use Escalated\Symfony\Security\TwoFactorSession;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\TwoFactorService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A staff user's own two-factor enrolment (Admin/Settings/TwoFactor), open to
 * every agent and admin, not only admins. Hidden (404) while the two-factor
 * switch is off.
 */
#[Route('/admin/settings/two-factor', name: 'escalated.admin.two-factor.')]
#[RequiresFeature(AccessFeatures::TWO_FACTOR)]
class TwoFactorController extends AbstractController
{
    use ChecksTwoFactorCode;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly TwoFactorService $twoFactor,
        private readonly UserKeyResolver $userKeys,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $userKey = $this->staffKey();

        return $this->renderer->render('Escalated/Admin/Settings/TwoFactor', [
            'enabled' => null !== $this->twoFactor->confirmedFor($userKey),
            'pending' => null === $this->twoFactor->confirmedFor($userKey) && null !== $this->twoFactor->pendingFor($userKey),
            'required' => $this->twoFactor->required(),
            'disable_requires_code' => true,
        ]);
    }

    #[Route('/setup', name: 'setup', methods: ['POST'])]
    public function setup(): Response
    {
        $userKey = $this->staffKey();

        if (null !== $this->twoFactor->confirmedFor($userKey)) {
            return $this->alreadyEnabled();
        }

        try {
            $enrolment = $this->twoFactor->begin($userKey);
        } catch (\DomainException) {
            // The earlier setup may have been confirmed meanwhile.
            if (null !== $this->twoFactor->confirmedFor($userKey)) {
                return $this->alreadyEnabled();
            }

            return $this->invalid('Another two-factor setup was started at the same moment. Start again.');
        }
        $this->addFlash('two_factor_setup', [
            'qr_uri' => $this->twoFactor->qrUri($enrolment['secret'], $this->accountName()),
            'recovery_codes' => $enrolment['recovery_codes'],
        ]);

        return $this->back();
    }

    #[Route('/confirm', name: 'confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        $userKey = $this->staffKey();
        $code = self::payload($request)['code'] ?? null;

        if (!\is_string($code) || 1 !== preg_match('/^\d{6}$/', trim($code))) {
            return $this->invalid('The code must be the six digits your authenticator app shows.');
        }

        $pending = $this->twoFactor->pendingFor($userKey);
        if (null === $pending || null !== $this->twoFactor->confirmedFor($userKey)) {
            return $this->invalid('No pending two-factor setup found.');
        }

        if (!$this->twoFactor->verifyAndConsume($pending, $code)) {
            return $this->invalid('Invalid verification code.');
        }

        // Another request may have removed or replaced the setup meanwhile.
        if (!$this->twoFactor->confirm($pending)) {
            return $this->invalid('No pending two-factor setup found.');
        }

        // The code just entered proves the second factor for this session.
        TwoFactorSession::markPassed($request->getSession(), $userKey);

        $this->addFlash('success', 'Two-factor authentication enabled.');
        $this->addFlash('two_factor_confirmed', ['recovery_codes' => $this->twoFactor->recoveryCodesOf($pending)]);

        return $this->back();
    }

    /** Turn two-factor off. A confirmed enrolment needs an authenticator or recovery code. */
    #[Route('/disable', name: 'disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        $userKey = $this->staffKey();

        $counted = $this->twoFactor->confirmedFor($userKey);
        if (null !== $counted && null !== $tooMany = $this->tooManyTwoFactorAttempts($counted)) {
            return $tooMany;
        }

        // Read before the transaction, which holds a lock.
        $submitted = self::submittedTwoFactorCode($request);
        $errors = $this->twoFactor->removeChecked(
            $userKey,
            // Only the enrolment the attempt was counted on has its code checked.
            fn (TwoFactor $confirmed): ?array => $confirmed->getId() === $counted?->getId()
                ? $this->twoFactorCodeError($request, $confirmed, $submitted, 'Escalated: two-factor code refused, two-factor stays on')
                : ['code' => 'Two-factor authentication was changed at the same moment. Try again.'],
        );
        if (null !== $errors) {
            if (TwoFactorSubscriber::wantsJson($request)) {
                return new JsonResponse(['message' => reset($errors), 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->invalid(reset($errors), array_key_first($errors));
        }

        $this->addFlash('success', 'Two-factor authentication disabled.');

        return $this->back();
    }

    private function staffKey(): int|string
    {
        if (!$this->isGranted(EnsureAgentVoter::ATTRIBUTE) && !$this->isGranted(EnsureAdminVoter::ATTRIBUTE)) {
            throw $this->createAccessDeniedException();
        }

        $user = $this->getUser();
        $key = $user instanceof UserInterface ? $this->userKeys->resolve($user) : null;
        if (null === $key) {
            throw new AccessDeniedHttpException('Two-factor enrolment needs a signed-in user.');
        }

        return $key;
    }

    /** The account name authenticator apps show: the email when the user has one. */
    private function accountName(): string
    {
        $user = $this->getUser();
        if (null !== $user && method_exists($user, 'getEmail')) {
            $email = $user->getEmail();
            if (\is_string($email) && '' !== $email) {
                return $email;
            }
        }

        return (string) $user?->getUserIdentifier();
    }

    private function alreadyEnabled(): Response
    {
        $this->addFlash('error', 'Two-factor authentication is already enabled. Disable it first to set it up again.');

        return $this->back();
    }

    private function invalid(string $message, string $field = 'code'): Response
    {
        $this->addFlash('errors', [$field => $message]);
        $this->addFlash('error', $message);

        return $this->back();
    }

    private function back(): Response
    {
        return $this->redirectToRoute('escalated.admin.two-factor.index', [], Response::HTTP_SEE_OTHER);
    }
}
