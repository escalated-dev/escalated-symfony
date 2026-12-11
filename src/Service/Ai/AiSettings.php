<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\AiConnection;
use Escalated\Symfony\Service\SettingsService;

/**
 * AI assist settings (docs/ai-assist.md), the port of escalated-laravel's
 * Services\Ai\AiSettings.
 *
 * Each `ai_<key>` admin setting lives in the settings store; until an admin
 * saves one, `escalated.ai.<key>` from the bundle configuration is the
 * fallback, then the default below. Every backend keeps the same keys and
 * defaults.
 */
class AiSettings
{
    public const FEATURES = ['suggest_reply', 'summarize', 'rewrite'];

    /** Setting key => [type, default]. The default applies when the configuration has no value either. */
    public const KEYS = [
        'ai_enabled' => ['bool', false],
        'ai_default_connection_id' => ['int_or_null', null],
        'ai_feature_suggest_reply' => ['bool', true],
        'ai_feature_summarize' => ['bool', true],
        'ai_feature_rewrite' => ['bool', true],
        'ai_instructions' => ['string', ''],
        'ai_include_internal_notes' => ['bool', false],
        'ai_include_customer_email' => ['bool', false],
        'ai_knowledge_base' => ['bool', true],
        'ai_max_output_tokens' => ['int', 800],
        'ai_temperature' => ['float', 0.3],
        'ai_requests_per_minute' => ['int', 10],
        'ai_log_content' => ['bool', false],
    ];

    /**
     * @param array<string, mixed> $defaults `escalated.ai.*` without the `ai_` prefix (all but `enabled`)
     */
    public function __construct(
        private readonly SettingsService $settings,
        private readonly EntityManagerInterface $em,
        private readonly array $defaults = [],
        private readonly mixed $enabled = false,
    ) {
    }

    public function get(string $key): mixed
    {
        [$type, $default] = self::KEYS[$key] ?? throw new \InvalidArgumentException(sprintf('Unknown AI setting [%s].', $key));

        $value = $this->settings->get($key);
        if (null === $value) {
            $name = substr($key, 3);
            $value = 'enabled' === $name ? $this->enabled : (\array_key_exists($name, $this->defaults) ? $this->defaults[$name] : $default);
        }

        return match ($type) {
            'bool' => \is_bool($value) ? $value : filter_var($value, \FILTER_VALIDATE_BOOLEAN),
            'int' => (int) $value,
            'float' => (float) $value,
            'int_or_null' => null === $value || '' === $value ? null : (int) $value,
            default => (string) $value,
        };
    }

    /**
     * @return array<string, mixed> every setting, typed
     */
    public function all(): array
    {
        $values = [];
        foreach (array_keys(self::KEYS) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!\array_key_exists($key, self::KEYS)) {
                continue;
            }
            $value = match (true) {
                \is_bool($value) => $value ? '1' : '0',
                null === $value => '',
                default => (string) $value,
            };
            $this->settings->set($key, $value);
        }
    }

    public function enabled(): bool
    {
        return (bool) $this->get('ai_enabled');
    }

    public function featureEnabled(string $feature): bool
    {
        return $this->enabled() && \in_array($feature, self::FEATURES, true) && $this->get('ai_feature_'.$feature);
    }

    /**
     * The connection every feature uses: the admin's default when it is
     * active, otherwise (no default chosen) the oldest active connection. A
     * default that was switched off is not replaced by another connection.
     */
    public function connection(): ?AiConnection
    {
        $id = $this->get('ai_default_connection_id');
        $repository = $this->em->getRepository(AiConnection::class);

        if (null !== $id) {
            return $repository->findOneBy(['id' => $id, 'isActive' => true]);
        }

        return $repository->findOneBy(['isActive' => true], ['id' => 'ASC']);
    }

    /**
     * The agent ticket page's `ai` prop: null unless AI assist is on and has
     * a connection to use, so the page shows no AI controls otherwise.
     *
     * @return array{enabled: true, features: array{suggest_reply: bool, summarize: bool, rewrite: bool}}|null
     */
    public function pageProp(): ?array
    {
        if (!$this->enabled() || null === $this->connection()) {
            return null;
        }

        $features = [];
        foreach (self::FEATURES as $feature) {
            $features[$feature] = (bool) $this->get('ai_feature_'.$feature);
        }

        /* @var array{suggest_reply: bool, summarize: bool, rewrite: bool} $features */
        return ['enabled' => true, 'features' => $features];
    }
}
