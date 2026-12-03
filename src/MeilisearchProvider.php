<?php

declare(strict_types=1);

namespace Glueful\Extensions\Meilisearch;

use Glueful\Bootstrap\ApplicationContext;
use Psr\Container\ContainerInterface;
use Glueful\Extensions\ServiceProvider;
use Glueful\Extensions\Meilisearch\Client\MeilisearchClient;
use Glueful\Extensions\Meilisearch\Client\ClientFactory;
use Glueful\Extensions\Meilisearch\Contracts\SearchEngineInterface;
use Glueful\Extensions\Meilisearch\Controllers\SearchController;
use Glueful\Extensions\Meilisearch\Engine\MeilisearchEngine;
use Glueful\Extensions\Meilisearch\Http\RequireMeilisearchPermission;
use Glueful\Extensions\Meilisearch\Indexing\IndexManager;
use Glueful\Extensions\Meilisearch\Indexing\BatchIndexer;
use Glueful\Permissions\Catalog\Permission;

/**
 * Meilisearch extension service provider.
 */
class MeilisearchProvider extends ServiceProvider
{
    /**
     * The route switch src/routes.php gates on: `config key => default`, matching config/meilisearch.php.
     * A switch (not `if (config(...))` around loadRoutesFrom()) puts the value in the cached route
     * table's signature, so flipping it in config or `.env` rebuilds the table instead of serving
     * stale routes.
     *
     * @var array<string, bool>
     */
    public const ROUTE_SWITCHES = [
        'meilisearch.routes.enabled' => true,
    ];

    private static ?string $cachedVersion = null;

    /**
     * Read the extension version from composer.json (cached)
     */
    public static function composerVersion(): string
    {
        if (self::$cachedVersion === null) {
            $path = __DIR__ . '/../composer.json';
            $composer = json_decode(file_get_contents($path), true);
            self::$cachedVersion = $composer['version'] ?? '0.0.0';
        }

        return self::$cachedVersion;
    }

    /**
     * Services to register in DI container.
     */
    public static function services(): array
    {
        return [
            // Client wrapper - created via factory
            MeilisearchClient::class => [
                'class' => MeilisearchClient::class,
                'shared' => true,
                'factory' => [self::class, 'createClient'],
            ],

            // Index manager
            IndexManager::class => [
                'class' => IndexManager::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Batch indexer
            BatchIndexer::class => [
                'class' => BatchIndexer::class,
                'shared' => true,
                'autowire' => true,
            ],

            // Search engine implementation
            SearchEngineInterface::class => [
                'class' => MeilisearchEngine::class,
                'shared' => true,
                'autowire' => true,
            ],
            MeilisearchEngine::class => [
                'class' => MeilisearchEngine::class,
                'shared' => true,
                'autowire' => true,
            ],
            SearchController::class => [
                'class' => SearchController::class,
                'shared' => true,
                'autowire' => true,
            ],
            RequireMeilisearchPermission::class => [
                'class' => RequireMeilisearchPermission::class,
                'shared' => true,
                'autowire' => true,
                'alias' => ['meilisearch_permission'],
            ],
        ];
    }

    public function permissions(): array
    {
        return [
            Permission::define('meilisearch.search')
                ->label('Search Meilisearch indexes')
                ->category('Meilisearch')
                ->resource('meilisearch')
                ->managedBy('glueful/meilisearch'),
        ];
    }

    /**
     * Factory method to create the Meilisearch client.
     */
    public static function createClient(ContainerInterface $container): MeilisearchClient
    {
        $context = $container->get(ApplicationContext::class);
        return ClientFactory::create($context);
    }

    /**
     * Register configuration.
     */
    public function register(ApplicationContext $context): void
    {
        $this->mergeConfig('meilisearch', require __DIR__ . '/../config/meilisearch.php');
        foreach (self::ROUTE_SWITCHES as $key => $default) {
            $this->declareRouteSwitch($key, $default);
        }
    }

    /**
     * Boot the extension.
     */
    public function boot(ApplicationContext $context): void
    {
        // Register extension metadata
        try {
            $this->app->get(\Glueful\Extensions\ExtensionManager::class)->registerMeta(self::class, [
                'slug' => 'meilisearch',
                'name' => 'Meilisearch',
                'version' => self::composerVersion(),
                'description' => 'Full-text search powered by Meilisearch',
            ]);
        } catch (\Throwable $e) {
            error_log('[Meilisearch] Failed to register metadata: ' . $e->getMessage());
        }

        // Load HTTP routes for search endpoints (routes.php gates itself on `meilisearch.routes.enabled`)
        try {
            $this->loadRoutesFrom(__DIR__ . '/routes.php');
        } catch (\Throwable $e) {
            error_log('[Meilisearch] Failed to load routes: ' . $e->getMessage());
            $env = (string)($_ENV['APP_ENV'] ?? (getenv('APP_ENV') !== false ? getenv('APP_ENV') : 'production'));
            if ($env !== 'production') {
                throw $e;
            }
        }

        // Auto-discover CLI commands from Console/ directory
        $this->discoverCommands(
            'Glueful\\Extensions\\Meilisearch\\Console',
            __DIR__ . '/Console'
        );
    }
}
