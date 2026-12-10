<?php

declare(strict_types=1);

namespace Escalated\Symfony\DependencyInjection;

use Escalated\Symfony\Embed\EmbedConfig;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('escalated');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->enumNode('visibility')->values(['all', 'department'])->defaultValue('all')->end()
                ->booleanNode('targeted_slas')->defaultFalse()->end()
                ->arrayNode('presence')->addDefaultsIfNotSet()->children()
                    ->integerNode('online_window_seconds')->defaultValue(120)->min(1)
                        ->info('Agent pages show a customer as online when the portal or the widget saw them within this many seconds.')
                    ->end()
                ->end()->end()
                ->booleanNode('agent_notifications')->defaultTrue()
                    ->info("The agents' in-app notifications feed and bell.")
                ->end()
                ->arrayNode('agent_inbox')->addDefaultsIfNotSet()->children()
                    ->integerNode('cache_seconds')->defaultValue(10)->min(0)
                        ->info('Seconds the agent panel inbox counts are cached per agent and queue; 0 turns the cache off.')
                    ->end()
                ->end()->end()
                ->arrayNode('accounts')->addDefaultsIfNotSet()->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->booleanNode('scope_agents')->defaultFalse()->end()
                    ->scalarNode('resolver')->defaultNull()->end()
                ->end()->end()
                ->scalarNode('access_user_resolver')->defaultNull()->end()
                ->scalarNode('user_class')
                    ->defaultValue('App\\Entity\\User')
                    ->info('The fully qualified class name of the user entity.')
                ->end()
                ->scalarNode('route_prefix')
                    ->defaultValue('/support')
                    ->info('URL prefix for all Escalated routes.')
                ->end()
                ->scalarNode('inbound_secret')
                    ->defaultValue('')
                    ->info(
                        'Shared secret for inbound email. Providers must send it in the X-Escalated-Inbound-Secret '
                        .'header to the inbound webhook, and it signs the Reply-To address on outbound mail so '
                        .'replies thread back to their ticket. Only that signed address links inbound mail to a '
                        .'ticket, and only the requester may reply. Empty keeps the inbound webhook disabled.'
                    )
                ->end()
                ->arrayNode('inbound_email')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'How emailed replies are handled (docs/agent-email-replies.md). Admins can change every '
                        .'option on the Settings page; a saved setting wins over these values.'
                    )
                    ->children()
                        ->arrayNode('agent_replies')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                    ->info(
                                        'Staff can answer a ticket by replying to its notification email. Their '
                                        .'notifications get a Reply-To bound to them; needs inbound_secret.'
                                    )
                                ->end()
                                ->booleanNode('require_authentication')
                                    ->defaultTrue()
                                    ->info('Accept a staff reply only when DMARC, or SPF and DKIM, pass for the sender\'s domain.')
                                ->end()
                                ->arrayNode('allowed_domains')
                                    ->info('Sender domains staff replies may come from. Empty accepts any domain.')
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static fn (string $value): array => preg_split('/[\s,;]+/', $value, -1, \PREG_SPLIT_NO_EMPTY) ?: [])
                                    ->end()
                                    ->scalarPrototype()->end()
                                ->end()
                                ->booleanNode('notify_on_rejection')
                                    ->defaultTrue()
                                    ->info('Email a staff member, at their account address, when their emailed reply is rejected (at most 3 an hour).')
                                ->end()
                                ->arrayNode('trusted_authserv_ids')
                                    ->info(
                                        'Authentication-Results authserv-ids of your own receiving mail server. Postmark '
                                        .'and Mailgun replies pass the sender check only with this set; SES needs nothing.'
                                    )
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static fn (string $value): array => preg_split('/[\s,;]+/', $value, -1, \PREG_SPLIT_NO_EMPTY) ?: [])
                                    ->end()
                                    ->scalarPrototype()->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('reopen_on_reply')
                            ->addDefaultsIfNotSet()
                            ->info('What an emailed reply does to a resolved or closed ticket: always, resolved_only or never.')
                            ->children()
                                ->enumNode('requester')
                                    ->values(['always', 'resolved_only', 'never'])
                                    ->defaultValue('always')
                                ->end()
                                ->enumNode('agent')
                                    ->values(['always', 'resolved_only', 'never'])
                                    ->defaultValue('never')
                                ->end()
                            ->end()
                        ->end()
                        ->booleanNode('strip_quoted_requester_replies')
                            ->defaultFalse()
                            ->info('Cut the quoted history from a requester\'s emailed reply. Staff replies are always cut.')
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('ui_enabled')
                    ->defaultTrue()
                    ->info('Enable/disable the built-in Inertia UI. When disabled, only API routes and services are available.')
                ->end()
                ->booleanNode('enable_newsletters')
                    ->defaultFalse()
                    ->info('Enable/disable the newsletter HTTP routes and dispatch worker.')
                ->end()
                ->arrayNode('widget')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('enabled')
                            ->defaultNull()
                            ->info(
                                'Register the widget routes ({route_prefix}/widget/api/...). False: no widget route '
                                .'exists. Null reads ESCALATED_WIDGET_ENABLED (default true). While the routes exist, '
                                .'the WidgetSettings service still switches the widget on or off at runtime.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('guest')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('routes_enabled')
                            ->defaultNull()
                            ->info(
                                'Register the guest portal routes ({route_prefix}/guest/...). False: no guest route '
                                .'exists. Null reads ESCALATED_GUEST_ROUTES (default true). While the routes exist, '
                                .'the portal still answers 404 when guest tickets are off in WidgetSettings.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('routes')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->variableNode('customer_guards')
                            ->defaultValue([])
                            ->info(
                                'Security attributes (roles such as ROLE_STAFF, ESCALATED_AGENT, or attributes your '
                                .'voters decide) every customer portal and customer knowledge base route also requires, '
                                .'on top of the signed-in check those routes already make. Empty adds none. Set it, '
                                .'with widget.enabled and guest.routes_enabled false, to make the portal staff-only.'
                            )
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !\is_array($v) || !array_is_list($v) || [] !== array_filter($v, static fn (mixed $g): bool => !\is_string($g) || '' === $g))
                                ->thenInvalid('routes.customer_guards must be a list of security attributes, got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('scheduling')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('auto_register')
                            ->defaultFalse()
                            ->info(
                                'Register the recurring jobs (SLA checks, escalations, automations, snooze wake-ups and '
                                .'the rest) with Symfony Scheduler as the `escalated` schedule, so a worker running '
                                .'`messenger:consume scheduler_escalated` runs them and no cron entries are needed. '
                                .'Needs symfony/scheduler and symfony/messenger. Off: schedule the commands yourself.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ui')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->embedNode())
                    ->end()
                ->end()
                ->arrayNode('access')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'Install-level access switches (ADR 2026-10-29-configurable-access-features), all off by '
                        .'default. Off: the feature\'s screens and routes answer 404 and nothing is enforced; the '
                        .'ESCALATED_ADMIN / ESCALATED_AGENT gates decide everything. On: the feature is enforced. '
                        .'Read from configuration (or the env var) only; no admin setting changes them.'
                    )
                    ->children()
                        ->scalarNode('roles_permissions')
                            ->defaultNull()
                            ->info(
                                'Enforce roles & permissions: every admin, agent and staff API route also needs its '
                                .'permission from the user\'s Escalated roles. Null reads ESCALATED_ROLES_PERMISSIONS '
                                .'(default false). Seed the permissions and give every staff user a role first '
                                .'(escalated:permissions:seed, escalated:roles:assign). See docs/access-control.md.'
                            )
                        ->end()
                        ->scalarNode('two_factor')
                            ->defaultNull()
                            ->info(
                                'Enforce two-factor authentication: staff with a confirmed TOTP enrolment must pass the '
                                .'Auth/TwoFactorChallenge page after signing in, before any admin or agent route. Null '
                                .'reads ESCALATED_TWO_FACTOR (default false). Run the migrations first. See docs/access-control.md.'
                            )
                        ->end()
                        ->scalarNode('sso')
                            ->defaultNull()
                            ->info(
                                'Single sign-on: users sign in through the provider chosen in Admin > Settings > SSO '
                                .'(SAML, OAuth 2 / OIDC or JWT) at {route_prefix}/sso/login. Null reads ESCALATED_SSO '
                                .'(default false). Run the migrations first. See docs/access-control.md.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sso')
                    ->addDefaultsIfNotSet()
                    ->info('Used while access.sso is on. The provider and its fields are chosen in Admin > Settings > SSO.')
                    ->children()
                        ->scalarNode('sp_entity_id')
                            ->defaultNull()
                            ->info('SAML SP entity ID. Null reads ESCALATED_SSO_SP_ENTITY_ID; empty means the SP metadata URL.')
                        ->end()
                        ->scalarNode('allow_idp_initiated')
                            ->defaultNull()
                            ->info('Accept SAML responses that answer no request this install issued. Null reads ESCALATED_SSO_ALLOW_IDP_INITIATED (default false).')
                        ->end()
                        ->scalarNode('jwt_audience')
                            ->defaultNull()
                            ->info(
                                'The `aud` a JWT must carry. Null reads ESCALATED_SSO_JWT_AUDIENCE; empty means the '
                                .'scheme and host of the request (set it explicitly, and configure trusted_hosts).'
                            )
                        ->end()
                        ->integerNode('clock_skew')
                            ->defaultValue(120)
                            ->min(0)->max(300)
                            ->info('Seconds of JWT clock skew. SAML uses php-saml\'s fixed 180 seconds.')
                        ->end()
                        ->scalarNode('create_users')
                            ->defaultNull()
                            ->info(
                                'Create a host user for an email no user has. Null reads ESCALATED_SSO_CREATE_USERS '
                                .'(default false: unknown emails are refused). See user_provisioner.'
                            )
                        ->end()
                        ->scalarNode('sync_roles')
                            ->defaultNull()
                            ->info(
                                'With roles & permissions on, replace the user\'s Escalated roles with the role the IdP '
                                .'asserts (by slug). Null reads ESCALATED_SSO_SYNC_ROLES (default false).'
                            )
                        ->end()
                        ->scalarNode('user_provisioner')
                            ->defaultNull()
                            ->info(
                                'Service id of an Escalated\\Symfony\\Contract\\SsoUserProvisionerInterface that creates '
                                .'host users (create_users). Null builds user_class with its email (constructor argument '
                                .'or setEmail()), setName() and an unusable random password when the user class has them.'
                            )
                        ->end()
                        ->scalarNode('firewall')
                            ->defaultNull()
                            ->info('The firewall to sign in on. Null is the firewall the SSO routes are behind.')
                        ->end()
                        ->scalarNode('authenticator')
                            ->defaultNull()
                            ->info(
                                'The authenticator Security::login() signs in with. Null works when the firewall has one '
                                .'authenticator; name one (e.g. form_login, or a service id) when it has several.'
                            )
                        ->end()
                        ->scalarNode('redirect_to')
                            ->defaultNull()
                            ->info('Where to land after sign-in when no page was asked for. Null: the agent dashboard (admin reports for admins who are not agents).')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('two_factor')
                    ->addDefaultsIfNotSet()
                    ->info('Used while access.two_factor is on.')
                    ->children()
                        ->scalarNode('required')
                            ->defaultNull()
                            ->info(
                                'Send every staff user without an enrolment to set one up. Null reads '
                                .'ESCALATED_TWO_FACTOR_REQUIRED (default false). The two_factor_required admin setting '
                                .'wins once saved.'
                            )
                        ->end()
                        ->scalarNode('issuer')
                            ->defaultValue('Escalated')
                            ->info('The name authenticator apps show for the account.')
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('table_prefix')
                    ->defaultValue('escalated_')
                    ->info('Prefix for all Escalated database tables.')
                ->end()
                ->scalarNode('entity_manager')
                    ->defaultNull()
                    ->info(
                        'Doctrine entity manager Escalated\'s own entities live on, as named in '
                        .'doctrine.orm.entity_managers. Null uses the default manager, which is the '
                        .'historical behaviour. Set it when the support tables belong on a separate '
                        .'connection -- a schema shared with a legacy system, a reporting store, or '
                        .'simply out of the primary database. Your user entity is not moved: it '
                        .'belongs to the host and stays on whichever manager maps it.'
                    )
                ->end()
                ->arrayNode('plugins')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'Plugins (docs/plugins.md). Native plugins are services implementing '
                        .'Escalated\\Symfony\\Plugin\\PluginInterface and need no configuration. SDK plugins '
                        .'(@escalated-dev/plugin-sdk) run in the Node plugin runtime, which is off by default.'
                    )
                    ->children()
                        ->arrayNode('sdk')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                    ->info('Run SDK plugins in @escalated-dev/plugin-runtime. Needs Node.js and the runtime installed with npm.')
                                ->end()
                                ->variableNode('runtime_command')
                                    ->defaultValue('node node_modules/@escalated-dev/plugin-runtime/build/bin/escalated-plugins.js')
                                    ->info('The command that starts the runtime: a shell command string, or a list of arguments run without a shell.')
                                    ->validate()
                                        ->ifTrue(static fn (mixed $v): bool => !(\is_string($v) && '' !== $v) && !(\is_array($v) && [] !== $v && array_is_list($v) && [] === array_filter($v, static fn (mixed $a): bool => !\is_string($a))))
                                        ->thenInvalid('runtime_command must be a non-empty string or a list of strings.')
                                    ->end()
                                ->end()
                                ->scalarNode('runtime_cwd')
                                    ->defaultNull()
                                    ->info('Working directory of the runtime, where node_modules is. Null is the project directory.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('webhooks')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('allow_private_networks')
                            ->defaultFalse()
                            ->info(
                                'Allow outbound webhooks to private, loopback and link-local addresses. Off by '
                                .'default: a webhook URL is a request the server makes, and its response is shown '
                                .'in the delivery log. Only http and https are ever allowed.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ai')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'AI assist (docs/ai-assist.md): Suggest reply, Summarize and Rewrite on the agent ticket page, '
                        .'using a provider connection an admin adds under Admin > Settings > AI assist. Off by default: '
                        .'while it is off no AI route answers (404) and nothing is sent anywhere. Every key except '
                        .'timeout, max_context_characters, app_name and cache_pool is also an admin setting (ai_<key>, '
                        .'e.g. ai_enabled); a value saved in the admin wins, these are the fallbacks until one is saved.'
                    )
                    ->children()
                        ->scalarNode('enabled')
                            ->defaultNull()
                            ->info('Master switch. Null reads ESCALATED_AI_ENABLED (default false).')
                        ->end()
                        ->integerNode('default_connection_id')->defaultNull()->end()
                        ->booleanNode('feature_suggest_reply')->defaultTrue()->end()
                        ->booleanNode('feature_summarize')->defaultTrue()->end()
                        ->booleanNode('feature_rewrite')->defaultTrue()->end()
                        ->scalarNode('instructions')
                            ->defaultValue('')
                            ->info('Added to every prompt: tone, company facts, sign-off rules.')
                        ->end()
                        ->booleanNode('include_internal_notes')->defaultFalse()->end()
                        ->booleanNode('include_customer_email')->defaultFalse()->end()
                        ->booleanNode('knowledge_base')
                            ->defaultTrue()
                            ->info('Up to 3 matching published articles in the suggest-reply context.')
                        ->end()
                        ->integerNode('max_output_tokens')->defaultValue(800)->min(16)->end()
                        ->floatNode('temperature')->defaultValue(0.3)->min(0)->max(2)->end()
                        ->integerNode('requests_per_minute')
                            ->defaultValue(10)
                            ->min(1)
                            ->info('Per agent.')
                        ->end()
                        ->booleanNode('log_content')
                            ->defaultFalse()
                            ->info('Store prompt and response text in the usage log (sealed). Off keeps metadata only.')
                        ->end()
                        ->scalarNode('timeout')
                            ->defaultNull()
                            ->info('Seconds to wait for the provider. Null reads ESCALATED_AI_TIMEOUT (default 60).')
                        ->end()
                        ->integerNode('max_context_characters')
                            ->defaultValue(24000)
                            ->min(2000)
                            ->info('Ticket context sent to the provider; the oldest messages are left out first.')
                        ->end()
                        ->scalarNode('app_name')
                            ->defaultNull()
                            ->info('Your help desk\'s name: in the prompt ("an agent at <name>") and in the X-Title header sent to OpenRouter.')
                        ->end()
                        ->scalarNode('cache_pool')
                            ->defaultValue('cache.app')
                            ->info('PSR-6 pool for the per-agent rate limit. Point it at a shared pool on more than one server.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('mcp')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'MCP server (docs/mcp.md): an endpoint at {route_prefix}/api/v1/mcp so an agent\'s own AI '
                        .'assistant (Claude Code, Claude Desktop, Cursor, VS Code, ...) can read and work tickets as that '
                        .'agent, with a token the agent makes on the "Connect an AI assistant" page. Off by default: while '
                        .'off the endpoint and the page answer 404. enabled, allow_customer_replies and allow_ticket_updates '
                        .'are fallbacks: the admin\'s choice under Admin > Settings > MCP (mcp_<key>) wins once saved.'
                    )
                    ->children()
                        ->scalarNode('enabled')
                            ->defaultNull()
                            ->info('Null reads ESCALATED_MCP_ENABLED (default false).')
                        ->end()
                        ->booleanNode('allow_customer_replies')
                            ->defaultFalse()
                            ->info('Offer the reply_to_customer tool, which sends a public reply as the agent.')
                        ->end()
                        ->booleanNode('allow_ticket_updates')
                            ->defaultTrue()
                            ->info('Offer the update_ticket tool (status, priority, assign to me).')
                        ->end()
                        ->arrayNode('allowed_origins')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->info(
                                'Extra browser origins (scheme://host[:port]) allowed to call the endpoint. Requests without '
                                .'an Origin header (desktop and command-line clients) and from the help desk\'s own origin '
                                .'are always allowed.'
                            )
                        ->end()
                        ->integerNode('requests_per_minute')
                            ->defaultValue(60)
                            ->min(1)
                            ->info('Per token. A request over the limit gets 429 with Retry-After.')
                        ->end()
                        ->scalarNode('cache_pool')
                            ->defaultValue('cache.app')
                            ->info('PSR-6 pool for the rate limit. Point it at a shared pool on more than one server.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('guest_rate_limit')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'Per-client-IP limits on the unauthenticated widget endpoints (guest ticket creation and '
                        .'guest replies). A request over the limit gets 429 with Retry-After. The client IP is '
                        .'Request::getClientIp(): behind a reverse proxy or load balancer, configure '
                        .'framework.trusted_proxies, or every guest shares the proxy\'s address.'
                    )
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                            ->info('Set false only when the host already throttles these endpoints upstream.')
                        ->end()
                        ->integerNode('tickets_per_minute')
                            ->defaultValue(5)
                            ->min(1)
                            ->info('Guest ticket submissions and live chat starts per IP per minute (one shared counter).')
                        ->end()
                        ->integerNode('replies_per_minute')
                            ->defaultValue(10)
                            ->min(1)
                            ->info('Guest replies per IP per minute.')
                        ->end()
                        ->integerNode('requests_per_minute')
                            ->defaultValue(60)
                            ->min(1)
                            ->info('Requests per IP per minute to the mobile guest API, counted on every one of its routes.')
                        ->end()
                        ->scalarNode('cache_pool')
                            ->defaultValue('cache.app')
                            ->cannotBeEmpty()
                            ->info(
                                'Service id of the PSR-6 cache pool that holds the counters. A multi-server '
                                .'deployment should name a shared pool (Redis, Memcached).'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('guest_access')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'Verified guest access for the widget: emailed codes prove a guest controls the mailbox, '
                        .'and tickets are read with expiring grants. Codes are sent with symfony/mailer.'
                    )
                    ->children()
                        ->integerNode('ttl_minutes')
                            ->defaultValue(1440)
                            ->info('Lifetime of a guest grant, clamped to 5 minutes through 7 days.')
                        ->end()
                        ->booleanNode('accept_legacy_tokens')
                            ->defaultTrue()
                            ->info(
                                'Keep accepting the permanent guest tokens of tickets created before grants, until '
                                .'a grant is issued for the ticket. Turn off to require a verified grant everywhere.'
                            )
                        ->end()
                        ->integerNode('codes_per_client_per_hour')
                            ->defaultValue(3)
                            ->min(1)
                            ->info('Verification codes one client IP may request for one mailbox per hour.')
                        ->end()
                        ->integerNode('codes_per_mailbox_per_hour')
                            ->defaultValue(10)
                            ->min(1)
                            ->info('Verification codes one mailbox may receive per hour, across all clients.')
                        ->end()
                        ->scalarNode('from_address')
                            ->defaultNull()
                            ->info('From address of the code emails. Null uses the mailer default headers.')
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('mail_domain')
                    ->defaultNull()
                    ->info(
                        'Domain of the Message-ID and signed Reply-To (reply+{id}.{hmac8}@domain) headers on ticket '
                        .'notification email. Set it to the domain your inbound provider receives mail on, so replies '
                        .'reach the inbound webhook. Null uses escalated.localhost.'
                    )
                ->end()
                ->arrayNode('notifications')
                    ->addDefaultsIfNotSet()
                    ->info(
                        'Ticket notification email (docs/getting-started.md, "Ticket notification email"). Admins can '
                        .'change both switches on the email settings page; a saved setting wins over these values.'
                    )
                    ->children()
                        ->booleanNode('agents_by_email')
                            ->defaultFalse()
                            ->info(
                                'Email agents: a new ticket\'s assignee, the assignee and followers of a public reply, a '
                                .'newly assigned agent, and followers when the status changes. Internal notes are never emailed.'
                            )
                        ->end()
                        ->booleanNode('requesters_by_email')
                            ->defaultFalse()
                            ->info(
                                'Email the requester (the guest email, or the requester user): their new ticket, '
                                .'agents\' public replies and status changes. Internal notes are never emailed.'
                            )
                        ->end()
                        ->scalarNode('from_address')
                            ->defaultNull()
                            ->info('From address of ticket notification email. Null uses the mailer default headers.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('newsletters')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('base_url')->defaultValue('http://localhost')->end()
                        ->scalarNode('default_from')->defaultNull()->end()
                        ->scalarNode('default_reply_to')->defaultNull()->end()
                        ->scalarNode('default_theme')->defaultValue('default')->end()
                        ->integerNode('rate_limit_per_minute')->defaultValue(60)->end()
                        ->integerNode('batch_size')->defaultValue(50)->end()
                        ->booleanNode('tracking_enabled')->defaultTrue()->end()
                        ->floatNode('auto_pause_bounce_rate')->defaultValue(0.05)->end()
                        ->integerNode('auto_pause_threshold')->defaultValue(100)->end()
                        ->integerNode('claim_timeout_minutes')->defaultValue(10)->end()
                        ->scalarNode('brand_accent')->defaultValue('#2563eb')->end()
                        ->scalarNode('brand_logo_url')->defaultNull()->end()
                        ->scalarNode('brand_physical_address')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('storage')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('base_url')
                            ->defaultValue('')
                            ->info('Base URL used to build attachment download links (e.g. https://cdn.example.com/attachments). When empty, a fallback route is used.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('tickets')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('allow_customer_close')
                            ->defaultTrue()
                            ->info('Whether customers can close their own tickets.')
                        ->end()
                        ->scalarNode('default_priority')
                            ->defaultValue('medium')
                            ->info('Default priority for new tickets.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sla')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('business_hours_only')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('business_hours')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('start')->defaultValue('09:00')->end()
                                ->scalarNode('end')->defaultValue('17:00')->end()
                                ->scalarNode('timezone')->defaultValue('UTC')->end()
                                ->arrayNode('days')
                                    ->defaultValue([1, 2, 3, 4, 5])
                                    ->integerPrototype()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ticket_actions')
                    ->info('Host-defined custom action buttons for the agent ticket screen.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('key')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('variant')->defaultValue('secondary')->end()
                            ->booleanNode('visible')->defaultTrue()->end()
                            ->booleanNode('enabled')->defaultTrue()->end()
                            ->scalarNode('confirmation')->defaultNull()->end()
                            ->variableNode('metadata')->defaultValue([])->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ticket_subjects')
                    ->addDefaultsIfNotSet()
                    ->info('Host-app entities a ticket can be *about* (Project, Customer, asset, …).')
                    ->children()
                        ->arrayNode('types')
                            ->info('Allowlist of subject type strings permitted via the agent/API attach endpoints.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->scalarNode('resolver')
                            ->defaultNull()
                            ->info('Service id implementing TicketSubjectResolverInterface for presentation.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }

    /**
     * `ui.embed`: embedding the admin in the host's own admin panel
     * (ADR 2026-11-05-embeddable-admin, docs/embedding-admin.md). Off by
     * default; a key left null reads its env var at runtime.
     */
    private function embedNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('embed'))->getRootNode();
        \assert($node instanceof ArrayNodeDefinition);

        $node
            ->addDefaultsIfNotSet()
            ->info(
                'Optional: show Escalated\'s admin inside your own admin panel instead of the standalone admin at '
                .'{route_prefix}/admin. Off by default; nothing changes unless it is turned on. See docs/embedding-admin.md.'
            )
            ->validate()
                ->ifTrue(static fn (array $v): bool => true === $v['replace_admin_gate'] && [] === ($v['guards'] ?? []))
                ->thenInvalid('ui.embed.replace_admin_gate needs ui.embed.guards: with Escalated\'s admin gate replaced, your guards are the only check on who reaches the admin.')
            ->end()
            ->children()
                ->scalarNode('enabled')
                    ->defaultNull()
                    ->info('Master switch. Null reads ESCALATED_EMBED (default false).')
                ->end()
                ->scalarNode('mode')
                    ->defaultNull()
                    ->info('"layout" (Vue + Inertia or Twig host) or "iframe". Null reads ESCALATED_EMBED_MODE (default layout).')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => null !== $v && !\in_array($v, EmbedConfig::MODES, true))
                        ->thenInvalid('ui.embed.mode must be "layout" or "iframe", got %s.')
                    ->end()
                ->end()
                ->scalarNode('prefix')
                    ->defaultNull()
                    ->info('URL prefix the admin moves under. Null reads ESCALATED_EMBED_PREFIX (default admin/support).')
                ->end()
                ->variableNode('guards')
                    ->defaultNull()
                    ->info(
                        'Security attributes (roles such as ROLE_ADMIN, or attributes your voters decide) every embedded '
                        .'admin route requires, checked before Escalated\'s own gates. Null adds none: your firewall and '
                        .'access_control decide, as on the standalone admin.'
                    )
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => null !== $v && (!\is_array($v) || !array_is_list($v) || [] !== array_filter($v, static fn (mixed $g): bool => !\is_string($g) || '' === $g)))
                        ->thenInvalid('ui.embed.guards must be null or a list of security attributes, got %s.')
                    ->end()
                ->end()
                ->booleanNode('replace_admin_gate')
                    ->defaultFalse()
                    ->info(
                        'Drop Escalated\'s admin gate (ESCALATED_ADMIN) from the embedded admin, so your guards alone decide '
                        .'who reaches it. Needs guards. Two-factor and route permissions still apply.'
                    )
                ->end()
                ->scalarNode('layout')
                    ->defaultNull()
                    ->info('Name of your Vue admin layout, matched against the frontend plugin\'s `layouts` option.')
                ->end()
                ->scalarNode('root_view')
                    ->defaultNull()
                    ->info('Twig template your Inertia bundle renders embedded admin pages in (Twig host). Null: your normal root view.')
                ->end()
                ->variableNode('frame_ancestors')
                    ->defaultNull()
                    ->info(
                        'iframe mode: exact origins allowed to frame the admin (https://admin.example.com), as a list or a '
                        .'comma-separated string; wildcards and * are ignored. Null reads ESCALATED_EMBED_FRAME_ANCESTORS (default none).'
                    )
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => null !== $v && !\is_string($v) && !(\is_array($v) && array_is_list($v)))
                        ->thenInvalid('ui.embed.frame_ancestors must be a list of origins or a comma-separated string, got %s.')
                    ->end()
                ->end()
            ->end();

        return $node;
    }
}
