<?php

declare(strict_types=1);

namespace Escalated\Symfony;

use Escalated\Symfony\DependencyInjection\Configuration;
use Escalated\Symfony\Doctrine\UserIdType;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class EscalatedBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        // AbstractBundle::configure() needs a root node definition to recognise
        // options. Delegate to the shared Configuration class by appending its
        // children onto our root node so there's a single source of truth.
        $source = (new Configuration())->getConfigTreeBuilder()->getRootNode();

        $reflection = new \ReflectionClass($source);
        $childrenProperty = $reflection->getProperty('children');
        $childrenProperty->setAccessible(true);
        /** @var array<string, \Symfony\Component\Config\Definition\Builder\NodeDefinition> $children */
        $children = $childrenProperty->getValue($source);

        $root = $definition->rootNode();
        foreach ($children as $child) {
            $root->append($child);
        }
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.yaml');
        self::setTicketAccess($builder, $config);

        // Store resolved config as parameters so services can access them
        $builder->setParameter('escalated.user_class', $config['user_class']);
        $builder->setParameter('escalated.route_prefix', $config['route_prefix']);
        $builder->setParameter('escalated.inbound_secret', (string) ($config['inbound_secret'] ?? ''));
        $builder->setParameter('escalated.inbound_email', $config['inbound_email'] ?? []);
        $builder->setParameter('escalated.webhooks.allow_private_networks', (bool) ($config['webhooks']['allow_private_networks'] ?? false));
        $builder->setParameter('escalated.ui_enabled', $config['ui_enabled']);
        $builder->setParameter('escalated.enable_newsletters', $config['enable_newsletters']);
        $builder->setParameter('escalated.table_prefix', $config['table_prefix']);
        self::setAccessFeatures($builder, $config['access'], $config['two_factor'], $config['sso']);
        self::setEmbed($builder, $config['ui']['embed'] ?? []);
        self::setOptionalRoutes($builder, $config);
        self::setScheduling($builder, $config['scheduling'] ?? []);
        self::setAi($builder, $config['ai'] ?? []);
        self::setMcp($builder, $config['mcp'] ?? []);
        $this->aliasEntityManager($builder, $config['entity_manager'] ?? null);

        // Storage config
        $builder->setParameter('escalated.storage.base_url', $config['storage']['base_url'] ?? '');

        // SLA config
        $builder->setParameter('escalated.sla.enabled', $config['sla']['enabled']);
        $builder->setParameter('escalated.sla.business_hours_only', $config['sla']['business_hours_only']);
        $builder->setParameter('escalated.sla.business_hours', $config['sla']['business_hours']);

        // The agent panel's data (ADR 2026-11-05-agent-panel-data)
        $builder->setParameter('escalated.presence.online_window_seconds', $config['presence']['online_window_seconds']);
        $builder->setParameter('escalated.agent_notifications', $config['agent_notifications']);
        $builder->setParameter('escalated.agent_inbox.cache_seconds', $config['agent_inbox']['cache_seconds']);

        // Ticket config
        $builder->setParameter('escalated.tickets.allow_customer_close', $config['tickets']['allow_customer_close']);
        $builder->setParameter('escalated.tickets.default_priority', $config['tickets']['default_priority']);

        $this->setNewsletterParameters($builder, $config['newsletters']);

        self::setGuestRateLimit($builder, $config['guest_rate_limit']);
        self::setGuestAccess($builder, $config['guest_access']);
        self::setNotifications($builder, $config);

        // Custom ticket actions (host-defined buttons)
        $builder->setParameter('escalated.ticket_actions', $config['ticket_actions'] ?? []);

        // Ticket subjects (host entities a ticket is about)
        $builder->setParameter('escalated.ticket_subjects.types', $config['ticket_subjects']['types'] ?? []);
        $resolverId = $config['ticket_subjects']['resolver'] ?? null;
        $builder->setParameter('escalated.ticket_subjects.resolver', $resolverId);
        if (\is_string($resolverId) && '' !== $resolverId) {
            $builder->setAlias('escalated.ticket_subject_resolver', $resolverId);
        }

        $builder->setParameter('escalated.plugins.sdk.enabled', (bool) ($config['plugins']['sdk']['enabled'] ?? false));
        $builder->setParameter('escalated.plugins.sdk.runtime_command', $config['plugins']['sdk']['runtime_command'] ?? 'node node_modules/@escalated-dev/plugin-runtime/build/bin/escalated-plugins.js');
        $builder->setParameter('escalated.plugins.sdk.runtime_cwd', $config['plugins']['sdk']['runtime_cwd'] ?? '%kernel.project_dir%');
        $builder->registerForAutoconfiguration(Plugin\PluginInterface::class)->addTag('escalated.plugin');
        $builder->registerForAutoconfiguration(Mail\Inbound\RemovableAttachmentStorageInterface::class)->addTag('escalated.attachment_storage');

        // Routes are not registered here. The container loader cannot read a
        // routing file; the host imports @EscalatedBundle/config/routes.yaml
        // and Routing\EscalatedRouteLoader applies ui_enabled and
        // enable_newsletters when the router loads it.
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Prepend Doctrine mapping configuration for Escalated entities
        $doctrine = [
            'dbal' => [
                'types' => [
                    UserIdType::NAME => UserIdType::class,
                ],
            ],
            'orm' => [
                'mappings' => [
                    'Escalated' => [
                        'is_bundle' => false,
                        'type' => 'attribute',
                        'dir' => __DIR__.'/Entity',
                        'prefix' => 'Escalated\\Symfony\\Entity',
                        'alias' => 'Escalated',
                    ],
                ],
            ],
        ];
        $manager = null;
        foreach ($builder->getExtensionConfig('escalated') as $raw) {
            $manager = $raw['entity_manager'] ?? $manager;
        }
        if (null !== $manager && '' !== $manager) {
            $doctrine['orm'] = ['entity_managers' => [$manager => $doctrine['orm']]];
        }
        $builder->prependExtensionConfig('doctrine', $doctrine);

        // Register the bundle's migrations. Every migration lives in one namespace
        // so Doctrine discovers all of them and orders them by version; without
        // this a host had to map the directory itself, and could only ever map
        // one of the two namespaces earlier releases used.
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', [
                'migrations_paths' => [
                    'Escalated\Symfony\Migrations' => \dirname(__DIR__).'/migrations',
                ],
            ]);
        }

        // Register the central escalated-dev/locale translations as a lower-priority
        // path so the plugin-local translations/ directory (and the app's own
        // translations/) can override individual keys. Symfony's translator
        // resolves later-registered paths with higher priority, so we list the
        // central package first and the plugin-local overrides second.
        $centralLocaleDir = $this->locateCentralLocaleDir();
        if (null !== $centralLocaleDir) {
            $builder->prependExtensionConfig('framework', [
                'translator' => [
                    'paths' => [
                        $centralLocaleDir,
                        __DIR__.'/../translations',
                    ],
                ],
            ]);
        }

        if ($builder->hasExtension('twig')) {
            $builder->prependExtensionConfig('twig', [
                'paths' => [
                    __DIR__.'/../templates/newsletter_themes' => 'EscalatedNewsletter',
                ],
            ]);
        }
    }

    /**
     * The install-level access switches (ADR 2026-10-29-configurable-access-features)
     * for Security\AccessFeatures: an explicit config value wins; otherwise the
     * ESCALATED_* env var decides at runtime, defaulting to off.
     *
     * @param array<string, mixed> $access
     * @param array<string, mixed> $twoFactor
     * @param array<string, mixed> $sso
     */
    public static function setAccessFeatures(ContainerBuilder $builder, array $access, array $twoFactor = [], array $sso = []): void
    {
        $builder->setParameter('escalated.access.off', false);
        $builder->setParameter(
            'escalated.access.roles_permissions',
            $access['roles_permissions'] ?? '%env(bool:default:escalated.access.off:ESCALATED_ROLES_PERMISSIONS)%',
        );
        $builder->setParameter(
            'escalated.access.two_factor',
            $access['two_factor'] ?? '%env(bool:default:escalated.access.off:ESCALATED_TWO_FACTOR)%',
        );
        $builder->setParameter(
            'escalated.two_factor.required',
            $twoFactor['required'] ?? '%env(bool:default:escalated.access.off:ESCALATED_TWO_FACTOR_REQUIRED)%',
        );
        $builder->setParameter('escalated.two_factor.issuer', (string) ($twoFactor['issuer'] ?? 'Escalated'));

        $builder->setParameter(
            'escalated.access.sso',
            $access['sso'] ?? '%env(bool:default:escalated.access.off:ESCALATED_SSO)%',
        );
        $builder->setParameter('escalated.sso.empty', '');
        foreach (['sp_entity_id' => 'ESCALATED_SSO_SP_ENTITY_ID', 'jwt_audience' => 'ESCALATED_SSO_JWT_AUDIENCE'] as $key => $env) {
            $builder->setParameter('escalated.sso.'.$key, $sso[$key] ?? '%env(default:escalated.sso.empty:'.$env.')%');
        }
        foreach (['allow_idp_initiated' => 'ESCALATED_SSO_ALLOW_IDP_INITIATED', 'create_users' => 'ESCALATED_SSO_CREATE_USERS', 'sync_roles' => 'ESCALATED_SSO_SYNC_ROLES'] as $key => $env) {
            $builder->setParameter('escalated.sso.'.$key, $sso[$key] ?? '%env(bool:default:escalated.access.off:'.$env.')%');
        }
        $builder->setParameter('escalated.sso.clock_skew', max(0, min(300, (int) ($sso['clock_skew'] ?? 120))));
        foreach (['firewall', 'authenticator', 'redirect_to'] as $key) {
            $value = $sso[$key] ?? null;
            $builder->setParameter('escalated.sso.'.$key, \is_string($value) && '' !== $value ? $value : null);
        }
        $provisioner = $sso['user_provisioner'] ?? null;
        if (\is_string($provisioner) && '' !== $provisioner) {
            $builder->setAlias('escalated.sso.user_provisioner', $provisioner);
        }
    }

    /**
     * Parameters for Embed\EmbedConfig (ADR 2026-11-05-embeddable-admin): an
     * explicit config value wins; a key left null reads its env var at
     * runtime (ESCALATED_EMBED, ESCALATED_EMBED_MODE, ESCALATED_EMBED_PREFIX,
     * ESCALATED_EMBED_FRAME_ANCESTORS), then the default. All off by default.
     *
     * @param array<string, mixed> $embed
     */
    public static function setEmbed(ContainerBuilder $builder, array $embed): void
    {
        $builder->setParameter('escalated.access.off', false);
        $builder->setParameter('escalated.ui.embed.default_mode', 'layout');
        $builder->setParameter('escalated.ui.embed.default_prefix', Embed\EmbedConfig::DEFAULT_PREFIX);
        $builder->setParameter('escalated.ui.embed.no_origins', '');

        $builder->setParameter('escalated.ui.embed.enabled', $embed['enabled'] ?? '%env(bool:default:escalated.access.off:ESCALATED_EMBED)%');
        $builder->setParameter('escalated.ui.embed.mode', $embed['mode'] ?? '%env(default:escalated.ui.embed.default_mode:ESCALATED_EMBED_MODE)%');
        $builder->setParameter('escalated.ui.embed.prefix', $embed['prefix'] ?? '%env(default:escalated.ui.embed.default_prefix:ESCALATED_EMBED_PREFIX)%');
        $builder->setParameter('escalated.ui.embed.frame_ancestors', $embed['frame_ancestors'] ?? '%env(default:escalated.ui.embed.no_origins:ESCALATED_EMBED_FRAME_ANCESTORS)%');
        $builder->setParameter('escalated.ui.embed.guards', $embed['guards'] ?? null);
        $builder->setParameter('escalated.ui.embed.replace_admin_gate', (bool) ($embed['replace_admin_gate'] ?? false));
        $builder->setParameter('escalated.ui.embed.layout', $embed['layout'] ?? null);
        $builder->setParameter('escalated.ui.embed.root_view', $embed['root_view'] ?? null);
    }

    /**
     * Parameters for Routing\EscalatedRouteLoader and the customer route
     * guards: the widget and guest portal routes are registered unless
     * switched off (an explicit config value wins, then ESCALATED_WIDGET_ENABLED
     * / ESCALATED_GUEST_ROUTES at runtime, default on), and the customer
     * routes get the host's extra security attributes (none by default).
     *
     * @param array<string, mixed> $config
     */
    public static function setOptionalRoutes(ContainerBuilder $builder, array $config): void
    {
        $builder->setParameter('escalated.routes.on', true);
        $builder->setParameter(
            'escalated.widget.enabled',
            $config['widget']['enabled'] ?? '%env(bool:default:escalated.routes.on:ESCALATED_WIDGET_ENABLED)%',
        );
        $builder->setParameter(
            'escalated.guest.routes_enabled',
            $config['guest']['routes_enabled'] ?? '%env(bool:default:escalated.routes.on:ESCALATED_GUEST_ROUTES)%',
        );
        $builder->setParameter('escalated.routes.customer_guards', array_values($config['routes']['customer_guards'] ?? []));
    }

    /**
     * `scheduling.auto_register`: registers Scheduling\EscalatedScheduleProvider
     * as the `escalated` Symfony Scheduler schedule. Off by default.
     *
     * @param array<string, mixed> $scheduling
     */
    public static function setScheduling(ContainerBuilder $builder, array $scheduling): void
    {
        if (!($scheduling['auto_register'] ?? false)) {
            return;
        }

        if (!interface_exists(\Symfony\Component\Scheduler\ScheduleProviderInterface::class)
            || !class_exists(\Symfony\Component\Console\Messenger\RunCommandMessage::class)) {
            throw new \LogicException('escalated.scheduling.auto_register needs Symfony Scheduler: run "composer require symfony/scheduler symfony/messenger", or turn auto_register off and schedule the commands yourself (docs/getting-started.md).');
        }

        $builder->register(Scheduling\EscalatedScheduleProvider::class, Scheduling\EscalatedScheduleProvider::class)
            ->setArgument('$newsletters', '%escalated.enable_newsletters%')
            ->addTag('scheduler.schedule_provider', ['name' => Scheduling\EscalatedScheduleProvider::NAME]);
    }

    /**
     * Parameters for Service\Ai\AiSettings and Service\Ai\AiAssist (docs/ai-assist.md):
     * the config fallbacks of the `ai_*` admin settings, the config-only
     * timeout and context limit, and the alias the rate limit's cache pool is
     * injected through. `enabled` and `timeout` read ESCALATED_AI_ENABLED and
     * ESCALATED_AI_TIMEOUT at runtime unless configured.
     *
     * @param array<string, mixed> $ai
     */
    public static function setAi(ContainerBuilder $builder, array $ai): void
    {
        $builder->setParameter('escalated.access.off', false);
        $builder->setParameter('escalated.ai.default_timeout', 60);
        $builder->setParameter('escalated.ai.enabled', $ai['enabled'] ?? '%env(bool:default:escalated.access.off:ESCALATED_AI_ENABLED)%');
        $builder->setParameter('escalated.ai.timeout', $ai['timeout'] ?? '%env(int:default:escalated.ai.default_timeout:ESCALATED_AI_TIMEOUT)%');
        $defaults = [];
        foreach (['default_connection_id', 'feature_suggest_reply', 'feature_summarize', 'feature_rewrite', 'instructions',
            'include_internal_notes', 'include_customer_email', 'knowledge_base', 'max_output_tokens', 'temperature',
            'requests_per_minute', 'log_content'] as $key) {
            if (\array_key_exists($key, $ai)) {
                $defaults[$key] = $ai[$key];
            }
        }
        $builder->setParameter('escalated.ai.defaults', $defaults);
        $builder->setParameter('escalated.ai.max_context_characters', (int) ($ai['max_context_characters'] ?? 24000));
        $builder->setParameter('escalated.ai.app_name', $ai['app_name'] ?? null);
        $builder->setAlias('escalated.ai.cache', (string) ($ai['cache_pool'] ?? 'cache.app'));
    }

    /**
     * Parameters for Mcp\McpSettings and EventSubscriber\McpEndpointSubscriber
     * (docs/mcp.md), and the alias the rate limit's cache pool is injected
     * through. `enabled` reads ESCALATED_MCP_ENABLED at runtime unless
     * configured.
     *
     * @param array<string, mixed> $mcp
     */
    public static function setMcp(ContainerBuilder $builder, array $mcp): void
    {
        $builder->setParameter('escalated.mcp.off', false);
        $builder->setParameter('escalated.mcp.enabled', $mcp['enabled'] ?? '%env(bool:default:escalated.mcp.off:ESCALATED_MCP_ENABLED)%');
        $builder->setParameter('escalated.mcp.allow_customer_replies', (bool) ($mcp['allow_customer_replies'] ?? false));
        $builder->setParameter('escalated.mcp.allow_ticket_updates', (bool) ($mcp['allow_ticket_updates'] ?? true));
        $builder->setParameter('escalated.mcp.allowed_origins', array_values($mcp['allowed_origins'] ?? []));
        $builder->setParameter('escalated.mcp.requests_per_minute', (int) ($mcp['requests_per_minute'] ?? 60));
        $builder->setAlias('escalated.mcp.cache', (string) ($mcp['cache_pool'] ?? 'cache.app'));
    }

    public static function setTicketAccess(ContainerBuilder $builder, array $config): void
    {
        $builder->setParameter('escalated.visibility', $config['visibility']);
        $builder->setParameter('escalated.targeted_slas', $config['targeted_slas']);
        $builder->setParameter('escalated.accounts.enabled', $config['accounts']['enabled']);
        $builder->setParameter('escalated.accounts.scope_agents', $config['accounts']['scope_agents']);
        foreach (['account_resolver' => $config['accounts']['resolver'], 'access_user_resolver' => $config['access_user_resolver']] as $name => $service) {
            if (null !== $service && '' !== $service) {
                $builder->setAlias('escalated.'.$name, $service);
            }
        }
    }

    /**
     * Parameters for Service\GuestRateLimiter, and the alias its cache pool is
     * injected through.
     */
    /**
     * Parameters for Security\GuestAccess and Security\GuestEmailVerification.
     *
     * @param array<string, mixed> $guestAccess
     */
    public static function setGuestAccess(ContainerBuilder $builder, array $guestAccess): void
    {
        foreach (['ttl_minutes', 'accept_legacy_tokens', 'codes_per_client_per_hour', 'codes_per_mailbox_per_hour', 'from_address'] as $key) {
            $builder->setParameter('escalated.guest_access.'.$key, $guestAccess[$key]);
        }
    }

    /**
     * Ticket notification email and the domain of its threading headers.
     *
     * @param array<string, mixed> $config
     */
    public static function setNotifications(ContainerBuilder $builder, array $config): void
    {
        $domain = $config['mail_domain'] ?? null;
        $builder->setParameter('escalated.mail_domain', \is_string($domain) && '' !== trim($domain) ? trim($domain) : 'escalated.localhost');
        foreach (['agents_by_email', 'requesters_by_email', 'from_address'] as $key) {
            $builder->setParameter('escalated.notifications.'.$key, $config['notifications'][$key] ?? ('from_address' === $key ? null : false));
        }
    }

    public static function setGuestRateLimit(ContainerBuilder $builder, array $guestRateLimit): void
    {
        $builder->setParameter('escalated.guest_rate_limit.enabled', $guestRateLimit['enabled']);
        $builder->setParameter('escalated.guest_rate_limit.tickets_per_minute', $guestRateLimit['tickets_per_minute']);
        $builder->setParameter('escalated.guest_rate_limit.replies_per_minute', $guestRateLimit['replies_per_minute']);
        $builder->setParameter('escalated.guest_rate_limit.requests_per_minute', $guestRateLimit['requests_per_minute']);
        $builder->setAlias('escalated.guest_rate_limit.cache', $guestRateLimit['cache_pool']);
    }

    /**
     * @param array<string, mixed> $newsletters
     */
    private function setNewsletterParameters(ContainerBuilder $builder, array $newsletters): void
    {
        foreach ($newsletters as $key => $value) {
            $builder->setParameter('escalated.newsletters.'.$key, $value);
        }
    }

    /**
     * Resolve the translations directory shipped by the escalated-dev/locale
     * Composer package. Returns null when the package is not installed (e.g.
     * during bundle-only tests) so the host app continues to boot.
     */
    private function locateCentralLocaleDir(): ?string
    {
        // Walk up from this file until we find a vendor/ directory containing
        // the central locale package. This avoids hard-coding a relative path
        // and keeps the bundle usable when symlinked into a host app.
        $candidates = [
            __DIR__.'/../vendor/escalated-dev/locale/translations',
            __DIR__.'/../../../escalated-dev/locale/translations',
        ];
        foreach ($candidates as $candidate) {
            if (is_dir($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }

        return null;
    }

    /**
     * Point `escalated.entity_manager` at the manager Escalated's entities live on.
     *
     * Sixty-two services in this bundle autowire EntityManagerInterface, which
     * resolves the DEFAULT manager. That is the right default for a host whose
     * data all lives together, and exactly wrong for one that has put the
     * support tables on their own connection -- every one of those services
     * would keep writing to the primary database regardless of configuration.
     *
     * services.yaml binds the type to this alias, so all sixty-two follow the
     * host's choice without a single signature changing.
     *
     * Repositories are unaffected: ServiceEntityRepository resolves through
     * ManagerRegistry::getManagerForClass(), which already routes by the
     * entity-to-manager mapping the host declares in doctrine.orm.
     */
    private function aliasEntityManager(ContainerBuilder $builder, ?string $entityManager): void
    {
        $target = null === $entityManager || '' === $entityManager
            ? 'doctrine.orm.entity_manager'
            : sprintf('doctrine.orm.%s_entity_manager', $entityManager);

        $builder->setAlias('escalated.entity_manager', $target);
    }
}
