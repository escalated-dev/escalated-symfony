<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Admin;

use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Mail\TicketMailSettings;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Scheduling\SchedulerHeartbeat;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Service\TwoFactorService;
use Escalated\Symfony\Widget\WidgetOrigins;
use Escalated\Symfony\Widget\WidgetSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

#[Route('/admin/settings', name: 'escalated.admin.settings.')]
class SettingsController extends AbstractController
{
    /**
     * Settings this page can save. Everything else on the shared settings
     * page comes from the bundle configuration and is hidden.
     */
    private const SUPPORTED = [WidgetOrigins::SETTING];

    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly SettingsService $settings,
        private readonly WidgetSettings $widgetSettings,
        private readonly AccessFeatures $features = new AccessFeatures(),
        private readonly ?TwoFactorService $twoFactor = null,
        private readonly ?SchedulerHeartbeat $scheduler = null,
        private readonly ?InboundEmailSettings $inboundEmail = null,
        private readonly string $inboundSecret = '',
    ) {
    }

    /**
     * The reply-by-email options (agent replies, reopening, quote stripping).
     * They need the inbound webhook, which only runs with an inbound secret,
     * and the secret also signs the agent reply addresses.
     *
     * @return list<string>
     */
    private function replyByEmailKeys(): array
    {
        if (null === $this->inboundEmail || '' === $this->inboundSecret) {
            return [];
        }

        return [...InboundEmailSettings::AGENT_REPLY_KEYS, ...InboundEmailSettings::REPLY_HANDLING_KEYS];
    }

    /**
     * @return list<string>
     */
    private function supported(): array
    {
        // `two_factor_required` (Admin/Settings/TwoFactor saves it on its own)
        // only while two-factor is switched on.
        $supported = [...self::SUPPORTED, ...$this->replyByEmailKeys()];

        return $this->features->twoFactor()
            ? [...$supported, TwoFactorService::REQUIRED_SETTING]
            : $supported;
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $settings = [
            // Read-only here: the widget is switched on in the
            // WidgetSettings service configuration.
            'widget_enabled' => $this->widgetSettings->isEnabled(),
            WidgetOrigins::SETTING => $this->settings->get(WidgetOrigins::SETTING, '') ?? '',
        ];
        if ($this->features->twoFactor() && null !== $this->twoFactor) {
            $settings[TwoFactorService::REQUIRED_SETTING] = $this->twoFactor->required();
        }
        $agentRepliesNotice = null;
        if ([] !== $this->replyByEmailKeys()) {
            $inbound = $this->inboundEmail;
            \assert(null !== $inbound);
            $settings += [
                InboundEmailSettings::AGENT_REPLIES_ENABLED => $inbound->agentRepliesEnabled(),
                InboundEmailSettings::AGENT_REPLIES_REQUIRE_AUTHENTICATION => $inbound->agentRepliesRequireAuthentication(),
                InboundEmailSettings::AGENT_REPLIES_ALLOWED_DOMAINS => implode(', ', $inbound->agentRepliesAllowedDomains()),
                InboundEmailSettings::AGENT_REPLIES_NOTIFY_ON_REJECTION => $inbound->agentRepliesNotifyOnRejection(),
                InboundEmailSettings::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS => implode(', ', $inbound->trustedAuthservIds()),
                InboundEmailSettings::REOPEN_ON_REQUESTER_REPLY => $inbound->reopenOnReply('requester'),
                InboundEmailSettings::REOPEN_ON_AGENT_REPLY => $inbound->reopenOnReply('agent'),
                InboundEmailSettings::STRIP_QUOTED_REQUESTER_REPLIES => $inbound->stripQuotedRequesterReplies(),
            ];
        } elseif (null !== $this->inboundEmail) {
            $agentRepliesNotice = 'Replies by email need the inbound email secret. Set escalated.inbound_secret in the bundle configuration to receive email, then turn agent replies on here.';
        }

        return $this->renderer->render('Escalated/Admin/Settings', [
            'settings' => $settings,
            'supported_settings' => $this->supported(),
            // Shown in the "Replies by email" section while those options
            // cannot be used yet (no inbound secret).
            'agent_replies_notice' => $agentRepliesNotice,
            'update_url' => $this->generateUrl('escalated.admin.settings.update'),
            // Whether the recurring jobs run; null when it cannot be told.
            'scheduler' => $this->scheduler?->status(),
            // Settings that have a page of their own, linked from this one.
            'setting_pages' => $this->settingPages(),
        ]);
    }

    /**
     * Settings pages of their own, linked from the main settings page:
     * `{key, label, description, url}`.
     *
     * @return list<array{key: string, label: string, description: string, url: string}>
     */
    private function settingPages(): array
    {
        $pages = [];

        try {
            $pages[] = [
                'key' => 'mcp',
                'label' => 'MCP server',
                'description' => 'Let agents connect AI assistants such as Claude, Cursor or VS Code to work tickets as themselves.',
                'url' => $this->generateUrl('escalated.admin.settings.mcp'),
            ];
        } catch (RouteNotFoundException) {
        }

        return $pages;
    }

    #[Route('', name: 'update', methods: ['POST', 'PUT'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);

        // The reply-by-email options are checked together and saved only
        // when every one given is valid.
        $replyByEmail = $this->replyByEmailValues($payload);
        if (\is_string($replyByEmail[1] ?? null)) {
            $this->addFlash('errors', $replyByEmail[0]);
            $this->addFlash('error', $replyByEmail[1]);

            return $this->redirectToRoute('escalated.admin.settings.index');
        }

        if (\array_key_exists(WidgetOrigins::SETTING, $payload)) {
            $value = $payload[WidgetOrigins::SETTING];
            if (null !== $value && !\is_string($value)) {
                $this->addFlash('error', 'Sites that can embed the widget must be text, one origin per line.');

                return $this->redirectToRoute('escalated.admin.settings.index');
            }

            $value = trim((string) $value);
            $invalid = WidgetOrigins::invalidEntries($value);
            if ([] !== $invalid) {
                $this->addFlash('error', sprintf(
                    'Not a site origin (use scheme://host[:port], no path; "*" alone is not allowed): %s',
                    implode(', ', $invalid),
                ));

                return $this->redirectToRoute('escalated.admin.settings.index');
            }

            $this->settings->set(WidgetOrigins::SETTING, $value);
        }

        if ($this->features->twoFactor() && \array_key_exists(TwoFactorService::REQUIRED_SETTING, $payload)) {
            $required = $payload[TwoFactorService::REQUIRED_SETTING];
            $required = \is_bool($required) ? $required : (\is_scalar($required) ? filter_var($required, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) : null);
            if (null === $required) {
                $this->addFlash('errors', [TwoFactorService::REQUIRED_SETTING => 'Requiring two-factor must be true or false.']);
                $this->addFlash('error', 'Requiring two-factor must be true or false.');

                return $this->redirectToRoute('escalated.admin.settings.index');
            }

            $this->settings->set(TwoFactorService::REQUIRED_SETTING, $required ? '1' : '0');
        }

        foreach ($replyByEmail[0] as $key => $value) {
            $this->settings->set($key, $value);
        }

        $this->addFlash('success', 'Settings updated.');

        // The two-factor page saves `two_factor_required` from its own screen.
        if ([TwoFactorService::REQUIRED_SETTING] === array_keys($payload) && $this->features->twoFactor()) {
            return $this->redirectToRoute('escalated.admin.two-factor.index');
        }

        return $this->redirectToRoute('escalated.admin.settings.index');
    }

    /**
     * The reply-by-email options in the payload as they are stored, or the
     * errors keyed by setting and a message.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{0: array<string, string>, 1?: string}
     */
    private function replyByEmailValues(array $payload): array
    {
        $values = [];
        $errors = [];
        foreach ($this->replyByEmailKeys() as $key) {
            if (!\array_key_exists($key, $payload)) {
                continue;
            }
            $value = $payload[$key];

            switch ($key) {
                case InboundEmailSettings::AGENT_REPLIES_ALLOWED_DOMAINS:
                case InboundEmailSettings::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS:
                    if (null !== $value && (!\is_string($value) || \strlen($value) > 2000)) {
                        $errors[$key] = 'Enter names separated by commas, at most 2000 characters.';
                        break;
                    }
                    $names = InboundEmailSettings::parseDomains((string) $value);
                    $pattern = InboundEmailSettings::AGENT_REPLIES_ALLOWED_DOMAINS === $key
                        ? '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/'
                        : '/^[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?$/';
                    $invalid = array_values(array_filter($names, static fn (string $name): bool => 1 !== preg_match($pattern, $name)));
                    if ([] !== $invalid) {
                        $errors[$key] = sprintf(
                            InboundEmailSettings::AGENT_REPLIES_ALLOWED_DOMAINS === $key ? 'Not a domain name: %s' : 'Not a mail server name: %s',
                            implode(', ', $invalid),
                        );
                        break;
                    }
                    $values[$key] = implode(', ', $names);
                    break;
                case InboundEmailSettings::REOPEN_ON_REQUESTER_REPLY:
                case InboundEmailSettings::REOPEN_ON_AGENT_REPLY:
                    if (!\in_array($value, InboundEmailSettings::REOPEN_MODES, true)) {
                        $errors[$key] = 'Choose always, resolved_only or never.';
                        break;
                    }
                    $values[$key] = $value;
                    break;
                default:
                    $bool = TicketMailSettings::parse($value);
                    if (null === $bool) {
                        $errors[$key] = 'Must be true or false.';
                        break;
                    }
                    $values[$key] = $bool ? '1' : '0';
            }
        }

        if ([] !== $errors) {
            return [$errors, 'Replies by email: '.implode(' ', array_map(
                static fn (string $key, string $error): string => $key.': '.$error,
                array_keys($errors),
                $errors,
            ))];
        }

        return [$values];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        if ('' !== ($json = (string) $request->getContent())
            && str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')
        ) {
            $decoded = json_decode($json, true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }

        return $request->request->all();
    }
}
