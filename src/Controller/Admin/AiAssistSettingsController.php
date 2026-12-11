<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Controller\UiController;
use Escalated\Symfony\Entity\AiConnection;
use Escalated\Symfony\Entity\AiRequest;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Rendering\UserDirectory;
use Escalated\Symfony\Service\Ai\AiConnections;
use Escalated\Symfony\Service\Ai\AiDrivers;
use Escalated\Symfony\Service\Ai\AiEndpoint;
use Escalated\Symfony\Service\Ai\AiProviderException;
use Escalated\Symfony\Service\Ai\AiSettings;
use Escalated\Symfony\Support\SecretMask;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin > Settings > AI assist (docs/ai-assist.md), as escalated-laravel's
 * Admin\AiAssistSettingsController: the settings, the provider connections,
 * "Test connection", "Fetch models" and the usage log.
 *
 * API keys go in and never come out: the page sees `api_key_set` only, a
 * blank (or masked) key on edit keeps the stored one, and a stored key is
 * never sent to a scheme, host or port other than the one it was saved for
 * unless it is typed again.
 */
#[Route('/admin/settings/ai', name: 'escalated.admin.settings.ai')]
class AiAssistSettingsController extends UiController
{
    public const USAGE_LIMIT = 100;

    private const KEY_AGAIN = 'Enter the API key again when you change the server it is sent to.';

    private const BOOLEANS = ['ai_enabled', 'ai_feature_suggest_reply', 'ai_feature_summarize', 'ai_feature_rewrite',
        'ai_include_internal_notes', 'ai_include_customer_email', 'ai_knowledge_base', 'ai_log_content'];

    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly AiSettings $settings,
        private readonly AiDrivers $drivers,
        private readonly AiConnections $connections,
        private readonly EntityManagerInterface $em,
        private readonly UserDirectory $users,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        return $this->renderer->render('Escalated/Admin/Settings/AiAssist', [
            'settings' => $this->settings->all(),
            'connections' => array_map(
                static fn (AiConnection $connection): array => $connection->toAdminArray(),
                $this->em->getRepository(AiConnection::class)->findBy([], ['id' => 'ASC']),
            ),
            'drivers' => AiConnection::DRIVERS,
            'usage' => $this->usageRows(),
        ]);
    }

    #[Route('', name: '.update', methods: ['POST', 'PUT'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);
        $errors = [];
        $values = [];

        foreach (self::BOOLEANS as $key) {
            if (!\array_key_exists($key, $payload)) {
                continue;
            }
            $bool = self::bool($payload[$key]);
            if (null === $bool) {
                $errors[$key] = sprintf('The %s field must be true or false.', self::label($key));
            } else {
                $values[$key] = $bool;
            }
        }

        if (\array_key_exists('ai_default_connection_id', $payload)) {
            $id = $payload['ai_default_connection_id'];
            if (null === $id || '' === $id) {
                $values['ai_default_connection_id'] = null;
            } elseif (!self::isInteger($id)) {
                $errors['ai_default_connection_id'] = 'The ai default connection id field must be an integer.';
            } else {
                $values['ai_default_connection_id'] = (int) $id;
            }
        }

        if (\array_key_exists('ai_instructions', $payload)) {
            $instructions = $payload['ai_instructions'];
            if (null !== $instructions && !\is_string($instructions)) {
                $errors['ai_instructions'] = 'The ai instructions field must be a string.';
            } elseif (\is_string($instructions) && mb_strlen($instructions) > 5000) {
                $errors['ai_instructions'] = 'The ai instructions field must not be greater than 5000 characters.';
            } else {
                $values['ai_instructions'] = (string) ($instructions ?? '');
            }
        }

        foreach (['ai_max_output_tokens' => [50, 32000], 'ai_requests_per_minute' => [1, 600]] as $key => [$min, $max]) {
            if (!\array_key_exists($key, $payload)) {
                continue;
            }
            if (!self::isInteger($payload[$key])) {
                $errors[$key] = sprintf('The %s field must be an integer.', self::label($key));
            } elseif ((int) $payload[$key] < $min || (int) $payload[$key] > $max) {
                $errors[$key] = sprintf('The %s field must be between %d and %d.', self::label($key), $min, $max);
            } else {
                $values[$key] = (int) $payload[$key];
            }
        }

        if (\array_key_exists('ai_temperature', $payload)) {
            $temperature = $payload['ai_temperature'];
            if (\is_bool($temperature) || !is_numeric($temperature)) {
                $errors['ai_temperature'] = 'The ai temperature field must be a number.';
            } elseif ((float) $temperature < 0 || (float) $temperature > 2) {
                $errors['ai_temperature'] = 'The ai temperature field must be between 0 and 2.';
            } else {
                $values['ai_temperature'] = (float) $temperature;
            }
        }

        if ([] === $errors && null !== ($values['ai_default_connection_id'] ?? null)
            && null === $this->em->getRepository(AiConnection::class)->find($values['ai_default_connection_id'])) {
            $errors['ai_default_connection_id'] = 'Choose one of the connections below.';
        }

        if ([] === $errors && true === ($values['ai_enabled'] ?? false)
            && null === $this->em->getRepository(AiConnection::class)->findOneBy(['isActive' => true])) {
            $errors['ai_enabled'] = 'Add an active connection before turning AI assist on.';
        }

        if ([] !== $errors) {
            return $this->invalid($request, $errors, 'escalated.admin.settings.ai');
        }

        $this->settings->save($values);
        $this->addFlash('success', 'AI assist settings updated.');

        return $this->back($request, 'escalated.admin.settings.ai');
    }

    #[Route('/connections', name: '.connections.store', methods: ['POST'])]
    public function storeConnection(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);
        $errors = $this->connectionErrors($payload);
        if ([] !== $errors) {
            return $this->invalid($request, $errors, 'escalated.admin.settings.ai');
        }

        $connection = $this->fill(new AiConnection(), $payload);
        $key = $this->keyFrom($payload);
        $this->connections->setApiKey($connection, '' === $key ? null : $key);
        $this->em->persist($connection);
        $this->em->flush();

        $this->addFlash('success', 'Connection added.');

        return $this->back($request, 'escalated.admin.settings.ai');
    }

    #[Route('/connections/{id}', name: '.connections.update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function updateConnection(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');
        $connection = $this->connectionOr404($id);

        $payload = $this->payload($request);
        $errors = $this->connectionErrors($payload);
        if ([] !== $errors) {
            return $this->invalid($request, $errors, 'escalated.admin.settings.ai');
        }

        $savedBaseUrl = $connection->getBaseUrl();
        $newBaseUrl = rtrim((string) $payload['base_url'], '/');
        $key = $this->keyFrom($payload);
        $clear = true === self::bool($payload['clear_api_key'] ?? false);

        if (!$clear && '' === $key && $connection->hasApiKey() && self::movesKey($savedBaseUrl, $newBaseUrl)) {
            return $this->invalid($request, ['api_key' => self::KEY_AGAIN], 'escalated.admin.settings.ai');
        }

        $this->fill($connection, $payload);
        if ($clear) {
            $this->connections->setApiKey($connection, null);
        } elseif ('' !== $key) {
            $this->connections->setApiKey($connection, $key);
        }
        $this->em->flush();

        $this->addFlash('success', 'Connection updated.');

        return $this->back($request, 'escalated.admin.settings.ai');
    }

    #[Route('/connections/{id}', name: '.connections.destroy', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function destroyConnection(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');
        $connection = $this->connectionOr404($id);

        if ($this->settings->get('ai_default_connection_id') === $connection->getId()) {
            $this->settings->save(['ai_default_connection_id' => null]);
        }

        $this->em->remove($connection);
        $this->em->flush();

        $this->addFlash('success', 'Connection deleted.');

        return $this->back($request, 'escalated.admin.settings.ai');
    }

    /**
     * Send a one-line prompt. Takes a saved connection (`connection_id`), the
     * form's unsaved fields, or both (a blank key then uses the saved one).
     * Not logged.
     */
    #[Route('/test', name: '.test', methods: ['POST'])]
    public function test(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $endpoint = $this->endpointFromRequest($request, true);
        if ($endpoint instanceof JsonResponse) {
            return $endpoint;
        }

        $started = hrtime(true);
        try {
            $result = $this->drivers->for($endpoint)->complete(
                $endpoint,
                'You are checking that an API connection works. Answer with the single word OK.',
                'Reply with OK.',
                max(16, min(200, (int) $this->settings->get('ai_max_output_tokens'))),
                (float) $this->settings->get('ai_temperature'),
            );
        } catch (AiProviderException $e) {
            return new JsonResponse(['ok' => false, 'message' => $e->getMessage()]);
        }

        return new JsonResponse([
            'ok' => true,
            'message' => 'Connected. The model answered in '.(int) ((hrtime(true) - $started) / 1_000_000).' ms.',
            'model' => $result->model ?? $endpoint->model,
        ]);
    }

    /** GET {base}/models, for the "Fetch models" button. */
    #[Route('/models', name: '.models', methods: ['POST'])]
    public function models(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $endpoint = $this->endpointFromRequest($request, false);
        if ($endpoint instanceof JsonResponse) {
            return $endpoint;
        }

        try {
            return new JsonResponse(['models' => $this->drivers->for($endpoint)->models($endpoint)]);
        } catch (AiProviderException $e) {
            return new JsonResponse(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/usage', name: '.usage', methods: ['GET'])]
    public function usage(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        return new JsonResponse(['data' => $this->usageRows()]);
    }

    /**
     * The last 100 requests, newest first. Never the prompt or response text.
     *
     * @return list<array<string, mixed>>
     */
    private function usageRows(): array
    {
        /** @var list<AiRequest> $rows */
        $rows = $this->em->getRepository(AiRequest::class)->findBy([], ['id' => 'DESC'], self::USAGE_LIMIT);

        $userIds = array_values(array_unique(array_filter(array_map(static fn (AiRequest $row): int|string|null => $row->getUserId(), $rows), static fn (mixed $id): bool => null !== $id && '' !== $id)));
        $users = [] === $userIds ? [] : $this->users->findMany($userIds);

        $connectionIds = array_values(array_unique(array_filter(array_map(static fn (AiRequest $row): ?int => $row->getAiConnectionId(), $rows))));
        $names = [];
        if ([] !== $connectionIds) {
            foreach ($this->em->getRepository(AiConnection::class)->findBy(['id' => $connectionIds]) as $connection) {
                $names[$connection->getId()] = $connection->getName();
            }
        }

        return array_map(static fn (AiRequest $row): array => [
            'id' => $row->getId(),
            'created_at' => $row->getCreatedAt()->format(\DATE_ATOM),
            'agent' => null === $row->getUserId() ? null : ($users[(string) $row->getUserId()]['name'] ?? '#'.$row->getUserId()),
            'feature' => $row->getFeature(),
            'connection' => $names[$row->getAiConnectionId()] ?? null,
            'model' => $row->getModel(),
            'input_tokens' => $row->getInputTokens(),
            'output_tokens' => $row->getOutputTokens(),
            'duration_ms' => $row->getDurationMs(),
            'status' => $row->getStatus(),
            'error' => $row->getError(),
        ], $rows);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, string>
     */
    private function connectionErrors(array $payload): array
    {
        $errors = [];

        $name = $payload['name'] ?? null;
        if (!\is_string($name) || '' === trim($name)) {
            $errors['name'] = 'The name field is required.';
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = 'The name field must not be greater than 100 characters.';
        }

        $driver = $payload['driver'] ?? null;
        if (!\is_string($driver) || '' === $driver) {
            $errors['driver'] = 'The driver field is required.';
        } elseif (!\in_array($driver, AiConnection::DRIVERS, true)) {
            $errors['driver'] = 'The selected driver is invalid.';
        }

        $baseUrl = $payload['base_url'] ?? null;
        if (!\is_string($baseUrl) || '' === trim($baseUrl)) {
            $errors['base_url'] = 'The base url field is required.';
        } elseif (mb_strlen($baseUrl) > 500 || !self::isHttpUrl($baseUrl)) {
            $errors['base_url'] = 'The base url field must be a valid URL.';
        }

        $key = $payload['api_key'] ?? null;
        if (null !== $key && (!\is_string($key) || mb_strlen($key) > 2000)) {
            $errors['api_key'] = 'The api key field must be a string of at most 2000 characters.';
        }

        $model = $payload['model'] ?? null;
        if (!\is_string($model) || '' === trim($model)) {
            $errors['model'] = 'The model field is required.';
        } elseif (mb_strlen($model) > 200) {
            $errors['model'] = 'The model field must not be greater than 200 characters.';
        }

        if (\array_key_exists('is_active', $payload) && null === self::bool($payload['is_active'])) {
            $errors['is_active'] = 'The is active field must be true or false.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $payload validated
     */
    private function fill(AiConnection $connection, array $payload): AiConnection
    {
        return $connection
            ->setName(trim((string) $payload['name']))
            ->setDriver((string) $payload['driver'])
            ->setBaseUrl(rtrim(trim((string) $payload['base_url']), '/'))
            ->setModel(trim((string) $payload['model']))
            ->setIsActive(\array_key_exists('is_active', $payload) ? (bool) self::bool($payload['is_active']) : true);
    }

    /**
     * The endpoint "Test connection" and "Fetch models" call: a saved
     * connection, with any field the form sends in place of the saved one.
     */
    private function endpointFromRequest(Request $request, bool $requireModel): AiEndpoint|JsonResponse
    {
        $payload = $this->payload($request);
        $errors = [];

        $id = $payload['connection_id'] ?? null;
        $hasId = null !== $id && '' !== $id;
        if ($hasId && !self::isInteger($id)) {
            $errors['connection_id'] = ['The connection id field must be an integer.'];
        }

        $driver = $payload['driver'] ?? null;
        if (null !== $driver && '' !== $driver && (!\is_string($driver) || !\in_array($driver, AiConnection::DRIVERS, true))) {
            $errors['driver'] = ['The selected driver is invalid.'];
        } elseif (!$hasId && (null === $driver || '' === $driver)) {
            $errors['driver'] = ['The driver field is required when connection id is not present.'];
        }

        $baseUrl = $payload['base_url'] ?? null;
        if (null !== $baseUrl && '' !== $baseUrl && (!\is_string($baseUrl) || mb_strlen($baseUrl) > 500 || !self::isHttpUrl($baseUrl))) {
            $errors['base_url'] = ['The base url field must be a valid URL.'];
        } elseif (!$hasId && (null === $baseUrl || '' === $baseUrl)) {
            $errors['base_url'] = ['The base url field is required when connection id is not present.'];
        }

        $key = $payload['api_key'] ?? null;
        if (null !== $key && (!\is_string($key) || mb_strlen($key) > 2000)) {
            $errors['api_key'] = ['The api key field must be a string of at most 2000 characters.'];
        }

        $model = $payload['model'] ?? null;
        if (null !== $model && (!\is_string($model) || mb_strlen($model) > 200)) {
            $errors['model'] = ['The model field must be a string of at most 200 characters.'];
        } elseif ($requireModel && !$hasId && (null === $model || '' === trim((string) $model))) {
            $errors['model'] = ['The model field is required when connection id is not present.'];
        }

        if ([] !== $errors) {
            return new JsonResponse(['message' => reset($errors)[0], 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $saved = $hasId ? $this->connectionOr404((int) $id) : null;
        $savedEndpoint = null !== $saved ? $this->connections->endpoint($saved) : null;

        $driver = \is_string($driver) && '' !== $driver ? $driver : ($savedEndpoint?->driver ?? '');
        $baseUrl = \is_string($baseUrl) && '' !== $baseUrl ? rtrim(trim($baseUrl), '/') : ($savedEndpoint?->baseUrl ?? '');
        $model = \is_string($model) && '' !== trim($model) ? trim($model) : ($savedEndpoint?->model ?? '');
        $typed = $this->keyFrom($payload);

        if ('' !== $typed) {
            $apiKey = $typed;
        } else {
            if (null !== $saved && $saved->hasApiKey() && self::movesKey($saved->getBaseUrl(), $baseUrl)) {
                return new JsonResponse(['message' => self::KEY_AGAIN], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $apiKey = $savedEndpoint?->apiKey;
        }

        if ($requireModel && '' === $model) {
            return new JsonResponse(['message' => 'Enter a model first.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new AiEndpoint($driver, $baseUrl, $model, $apiKey);
    }

    private function connectionOr404(int $id): AiConnection
    {
        $connection = $this->em->getRepository(AiConnection::class)->find($id);
        if (null === $connection) {
            throw $this->createNotFoundException('Connection not found.');
        }

        return $connection;
    }

    /**
     * The key the admin typed, or '' for "keep the stored key".
     *
     * @param array<string, mixed> $payload
     */
    private function keyFrom(array $payload): string
    {
        $key = trim(\is_string($payload['api_key'] ?? null) ? $payload['api_key'] : '');

        return SecretMask::isMasked($key) ? '' : $key;
    }

    /**
     * Whether a saved key would go to a different scheme, host or port than
     * it was saved for. A key is never sent to a new server unless the admin
     * types it again, so an admin who cannot read the key cannot redirect it
     * somewhere they can.
     */
    private static function movesKey(string $from, string $to): bool
    {
        $server = static fn (string $url): string => strtolower(parse_url($url, \PHP_URL_SCHEME).'://'.parse_url($url, \PHP_URL_HOST).':'.parse_url($url, \PHP_URL_PORT));

        return $server($from) !== $server($to);
    }

    private static function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));

        return \in_array($scheme, ['http', 'https'], true) && false !== filter_var($url, \FILTER_VALIDATE_URL) && '' !== (string) parse_url($url, \PHP_URL_HOST);
    }

    private static function isInteger(mixed $value): bool
    {
        return !\is_bool($value) && false !== filter_var($value, \FILTER_VALIDATE_INT);
    }

    /** Laravel's `boolean` rule: true, false, 1, 0, "1", "0" (and "true" / "false" from a form). */
    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            true === $value, 1 === $value, '1' === $value, 'true' === $value, 'on' === $value => true,
            false === $value, 0 === $value, '0' === $value, 'false' === $value, '' === $value, null === $value => false,
            default => null,
        };
    }

    private static function label(string $key): string
    {
        return str_replace('_', ' ', $key);
    }
}
