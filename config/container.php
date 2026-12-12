<?php

/**
 * BicBucStriim container
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

use BicBucStriim\Actions\ActionRegistry;
use BicBucStriim\AppData\BicBucStriim;
use BicBucStriim\AppData\Settings;
use BicBucStriim\Calibre\Calibre;
use BicBucStriim\Middleware\LoginMiddleware;
use BicBucStriim\Security\AuthProvider;
use BicBucStriim\Security\AuthProviderInterface;
use BicBucStriim\Security\AuthServices;
use BicBucStriim\Security\AuthServicesInterface;
use BicBucStriim\Framework\RendererInterface;
use BicBucStriim\Framework\TwigRenderer;
use BicBucStriim\Utilities\LinkGenerator;
use BicBucStriim\Utilities\Mailer;
use BicBucStriim\Utilities\Thumbnails;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Exception\CacheException;

//$container = new Container();
$builder = new \DI\ContainerBuilder();
//$builder->enableDefinitionCache('BicBucStriim');
//$builder->enableCompilation(__DIR__ . '/cache');
//$builder->writeProxiesToFile(true, __DIR__ . '/cache');
//$builder->useAutowiring(false);
//$builder->useAttributes(false);
$builder->addDefinitions([
    // Application settings
    'settings' => fn() => require __DIR__ . '/settings.php',
    LoggerInterface::class => function (ContainerInterface $c) {
        # Add null logger - see https://github.com/8ctopus/apix-log
        return new \BicBucStriim\Utilities\Logger();
    },
    CacheItemPoolInterface::class => function (ContainerInterface $c) {
        try {
            return new ApcuAdapter('BicBucStriim', 3600);
        } catch (CacheException) {
            return new FilesystemAdapter('BicBucStriim', 3600);
        }
    },
    // LoginMiddleware is registered here so MiddlewareResolver can resolve it too
    LoginMiddleware::class => function (ContainerInterface $c) {
        $settings = $c->has(Settings::class) ? $c->get(Settings::class) : null;
        $realm = $settings['appname'] ?? 'BicBucStriim';
        return new LoginMiddleware($c, $realm, ['js', 'img', 'style']);
    },
    // depends on request - see login middleware + auth provider
    AuthServicesInterface::class => function (ContainerInterface $c) {
        return new AuthServices();
    },
    AuthProviderInterface::class => function (ContainerInterface $c) {
        return new AuthProvider(
            $c->get(AuthServicesInterface::class),
            $c->get(BicBucStriim::class)->getDataDb(),
            $c->get(LoggerInterface::class)
        );
    },
    BicBucStriim::class => function (ContainerInterface $c) {
        $settings = $c->get('settings');
        $dataPath = $settings['dataDbPath'] ?? 'data/data.db';
        # Freeze (true) DB schema before release! Set to false for DB development.
        $bbs = new BicBucStriim($dataPath, true);
        if (!$bbs->dbOk()) {
            $bbs->createDataDb($dataPath);
            $bbs = new BicBucStriim($dataPath, true);
            // @todo save known configs here first?
            //$bbs->saveConfigs($this->knownConfigs);
        }
        return $bbs;
    },
    Thumbnails::class => function (ContainerInterface $c) {
        $settings = $c->get('settings');
        $dataPath = $settings['dataDbPath'] ?? 'data/data.db';
        // use relative to root for uri
        $dataDir = dirname($dataPath);
        # Get Thumbnails utility class
        $thumbs = new Thumbnails($dataDir);
        return $thumbs;
    },
    Calibre::class => function (ContainerInterface $c) {
        # Setup the connection to the Calibre metadata db
        $settings = $c->get(Settings::class);
        $clp = $settings->calibre_dir . '/metadata.db';
        return new Calibre($clp);
    },
    Mailer::class => function (ContainerInterface $c) {
        # Get Mailer instance based on settings
        $settings = $c->get(Settings::class);
        // Use logger for debug output
        $logger = $c->get(LoggerInterface::class);
        return Mailer::newInstance($settings, $logger);
    },
    \Twig\Environment::class => function (ContainerInterface $c) {
        $settings = $c->get('settings');
        $twigCache = $settings['twigCache'] ?? false;
        $options = [];
        if (!empty($twigCache)) {
            if ('1' === (string) $twigCache) {
                $twigCache = sys_get_temp_dir() . '/bbs-cache/twig';
                if (!is_dir($twigCache) && !mkdir($twigCache, 0o700, true)) {
                    $twigCache = false;
                }
            }
            $options['cache'] = $twigCache;
        }
        $loader = new \Twig\Loader\FilesystemLoader('templates');
        return new \Twig\Environment($loader, $options);
    },
    RendererInterface::class => function (ContainerInterface $c) {
        $twig = $c->get(\Twig\Environment::class);
        return new TwigRenderer($twig);
    },
    // Shared, single ActionRegistry instance. Routes are registered into this
    // same singleton in config/routes.php, and action classes that need route
    // introspection (e.g. ApiActions) receive it via dependency injection.
    ActionRegistry::class => function (ContainerInterface $c) {
        return new ActionRegistry($c);
    },
    // depends on action registry for route map
    LinkGenerator::class => function (ContainerInterface $c) {
        $registry = $c->get(ActionRegistry::class);
        return new LinkGenerator($registry);
    },
]);

$container = $builder->build();

return $container;
