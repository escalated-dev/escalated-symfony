<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Escalated\Symfony\EscalatedBundle;
use Escalated\Symfony\Rendering\InertiaUiRenderer;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A minimal host application: the bundles a real Symfony host has, the
 * bundle's configuration passed in by the test, and the bundle's routes
 * imported the way the README tells a host to import them.
 *
 * Everything the unit tests mock away -- config processing, service loading,
 * autowiring, route loading -- runs for real here, so a wiring fault that only
 * shows when the bundle is installed fails a test instead of a host.
 */
final class EscalatedTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $escalatedConfig the `escalated:` configuration block
     * @param array<string, mixed> $extensionConfig extra extension configs, keyed by extension name
     * @param bool                 $withHostUser    map the fixture host user entity and use it as the
     *                                              firewall's user provider
     * @param bool                 $embedHost       a host that embeds the admin (ADR 2026-11-05): its admin
     *                                              voter, its security headers, and an Inertia service whose
     *                                              root views are Twig templates in Fixtures/templates
     */
    public function __construct(
        string $environment,
        bool $debug,
        private readonly array $escalatedConfig = [],
        private readonly array $extensionConfig = [],
        private readonly bool $withHostUser = true,
        private readonly bool $embedHost = false,
        private readonly bool $withStaffPermissions = false,
    ) {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new DoctrineMigrationsBundle();
        yield new EscalatedBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->varDir().'/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->varDir().'/log';
    }

    public function boot(): void
    {
        // A non-debug kernel never checks its compiled container for freshness,
        // so a container compiled by an earlier PHPUnit run would hide every
        // change to config/services.yaml or the bundle extension since -- a
        // wiring test would pass against wiring that no longer exists. Start
        // each PHPUnit process from an empty cache.
        // The loopback conformance server shares the seeding process's sessions and limits.
        if (!self::$cacheCleared && 'cli-server' !== PHP_SAPI) {
            (new Filesystem())->remove(self::cacheRoot());
            self::$cacheCleared = true;
        }

        parent::boot();
    }

    private static bool $cacheCleared = false;

    private static function cacheRoot(): string
    {
        // Keyed by checkout, so two clones or worktrees never share or wipe
        // each other's compiled containers.
        return sys_get_temp_dir().'/escalated-symfony-tests/'.substr(hash('xxh128', __DIR__.'|'.self::databaseUrl()), 0, 8);
    }

    /**
     * SQLite in memory unless ESCALATED_TEST_DATABASE_URL names another
     * database (CI runs the kernel tests against PostgreSQL and MySQL too).
     */
    public static function databaseUrl(): string
    {
        $url = $_SERVER['ESCALATED_TEST_DATABASE_URL'] ?? $_ENV['ESCALATED_TEST_DATABASE_URL'] ?? getenv('ESCALATED_TEST_DATABASE_URL');

        return \is_string($url) && '' !== $url ? $url : 'sqlite:///:memory:';
    }

    private function varDir(): string
    {
        // One compiled container per configuration, or a test that disables
        // the UI would silently reuse the container another test compiled.
        $hash = substr(hash('xxh128', serialize([
            $this->escalatedConfig,
            $this->extensionConfig,
            $this->withHostUser,
            $this->embedHost,
            $this->withStaffPermissions,
            self::databaseUrl(),
        ])), 0, 16);

        return self::cacheRoot().'/'.$hash;
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->services()->set(Fixtures\TestAccountResolver::class)->public();
        if ($this->withStaffPermissions) {
            $container->services()->set(\Escalated\Symfony\Contract\StaffPermissionsInterface::class, Fixtures\HostStaffPermissions::class);
        }
        $container->services()->set(Fixtures\TestLoginAuthenticator::class);
        $container->services()->set(Fixtures\ErrorProbeController::class)->public()->tag('controller.service_arguments');
        // An import source, registered the way a host or plugin bundle registers one.
        $container->services()->set(Fixtures\FakeImportAdapter::class)->public()->tag('escalated.import_adapter');
        // Two native plugins, registered the way a host registers one. Both
        // stay inactive, and so inert, until a test activates them.
        $container->services()->set(Fixtures\Plugin\CrmPlugin::class)->tag('escalated.plugin');
        $container->services()->set(Fixtures\Plugin\AuditPlugin::class)->tag('escalated.plugin');
        $container->extension('framework', [
            'test' => true,
            'secret' => 'escalated-test-secret',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'serializer' => ['enabled' => true],
            // A host's default From, which guest verification codes use when
            // escalated.guest_access.from_address is unset.
            'mailer' => ['dsn' => 'null://null', 'headers' => ['From' => 'support@example.test']],
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            // symfony/messenger and symfony/scheduler are dev dependencies for
            // the optional scheduling.auto_register; FrameworkBundle would turn
            // both on just because they are installed. A typical host has
            // neither, and every compiled test container stays that size.
            'messenger' => ['enabled' => false],
            'scheduler' => ['enabled' => false],
        ]);

        // A stateful, lazy firewall over the whole application with a Doctrine
        // user provider -- the shape of a typical host's `main` firewall, and
        // the one Escalated's API has to work behind.
        $container->extension('security', $this->withHostUser
            ? [
                'providers' => [
                    'test_users' => ['entity' => ['class' => TestUser::class, 'property' => 'email']],
                ],
                'firewalls' => ['main' => [
                    'lazy' => true,
                    'provider' => 'test_users',
                    // A sign-in and sign-out through the firewall, as a host's
                    // login form and logout route do (two-factor tests).
                    'custom_authenticators' => [Fixtures\TestLoginAuthenticator::class],
                    'logout' => ['path' => '/test-logout', 'invalidate_session' => false],
                ]],
            ]
            : [
                'providers' => ['in_memory' => ['memory' => null]],
                'firewalls' => ['main' => ['lazy' => true, 'provider' => 'in_memory']],
            ]);

        $orm = [
            'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
            'report_fields_where_declared' => true,
        ];
        if ($this->withHostUser) {
            $orm['mappings'] = [
                'TestApp' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__.'/Fixtures/Entity',
                    'prefix' => 'Escalated\Symfony\Tests\Kernel\Fixtures\Entity',
                    'alias' => 'TestApp',
                ],
            ];
        }
        if (\PHP_VERSION_ID >= 80400) {
            $orm['enable_native_lazy_objects'] = true;
        }

        if ('support' === ($this->escalatedConfig['entity_manager'] ?? null)) {
            $nativeLazy = $orm['enable_native_lazy_objects'] ?? false;
            unset($orm['enable_native_lazy_objects']);
            $supportOrm = $orm;
            $supportOrm['connection'] = 'support';
            unset($supportOrm['mappings']);
            $container->extension('doctrine', [
                'dbal' => ['connections' => ['default' => ['url' => 'sqlite:///:memory:'], 'support' => ['url' => self::databaseUrl()]]],
                'orm' => ['enable_native_lazy_objects' => $nativeLazy, 'default_entity_manager' => 'default', 'entity_managers' => ['default' => $orm, 'support' => $supportOrm]],
            ]);
        } else {
            $container->extension('doctrine', ['dbal' => ['url' => self::databaseUrl()], 'orm' => $orm]);
        }

        $container->extension('escalated', $this->escalatedConfig);

        if ($this->embedHost) {
            $services = $container->services();
            $services->set(Fixtures\Embed\HostAdminVoter::class)->autowire()->tag('security.voter');
            $services->set(Fixtures\Embed\HostHeadersSubscriber::class)->tag('kernel.event_subscriber');
            $services->set(Fixtures\Embed\TwigInertia::class)->autowire()->public();
            $services->set(Fixtures\Embed\InertiaTwigExtension::class)->tag('twig.extension');
            $services->set(UiRendererInterface::class, InertiaUiRenderer::class)->autowire()->arg('$inertia', \Symfony\Component\DependencyInjection\Loader\Configurator\service(Fixtures\Embed\TwigInertia::class));
            $container->extension('twig', ['default_path' => __DIR__.'/Fixtures/templates']);
        }

        foreach ($this->extensionConfig as $extension => $config) {
            $container->extension($extension, $config);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@EscalatedBundle/config/routes.yaml');

        // Failures the suite cannot otherwise provoke, on Escalated route names
        // and on one host route (InertiaErrorPageTest).
        $probe = Fixtures\ErrorProbeController::class;
        $routes->add('escalated.error_probe.thrown', '/support/error-probe/thrown/{status}')->controller($probe.'::thrown');
        $routes->add('escalated.error_probe.returned', '/support/error-probe/returned/{status}')->controller($probe.'::returned');
        $routes->add('host_missing', '/host/missing')->controller($probe.'::hostMissing');

        // The firewall answers these before any controller runs; the router
        // only has to match them.
        foreach (['test_login' => Fixtures\TestLoginAuthenticator::PATH, 'test_logout' => '/test-logout'] as $name => $path) {
            $routes->add($name, $path)
                ->controller('Symfony\Bundle\FrameworkBundle\Controller\RedirectController::urlRedirectAction')
                ->defaults(['path' => '/', 'permanent' => false]);
        }
    }
}
