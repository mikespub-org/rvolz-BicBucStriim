<?php

namespace BicBucStriim\Tests\Utilities;

use BicBucStriim\Actions\ActionRegistry;
use BicBucStriim\Actions\MainActions;
use BicBucStriim\Actions\OpdsActions;
use BicBucStriim\Framework\RoleGuard;
use BicBucStriim\Tests\Actions\MainActionsTest;
use BicBucStriim\Tests\Actions\OpdsActionsTest;
use BicBucStriim\Utilities\RequestUtil;
use BicBucStriim\Utilities\RouteEntry;
use BicBucStriim\Utilities\RouteUtil;
use BicBucStriim\Utilities\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Slim\Factory\AppFactory;

/**
 * Direct unit tests for the framework-agnostic RouteUtil parsing helpers.
 *
 * `parseRouteTuple()` is the single source of truth for turning a route
 * definition tuple
 *
 *     name => [method(s), path, ...middleware(s), callable]
 *
 * into its parts. It is consumed both by the Slim router (mapSlim4Routes) and
 * by the framework-agnostic ActionRegistry used by the custom App, Symfony and
 * Laravel adapters, so it is exercised on every framework.
 *
 * `addRoutesFromMap()` is the production Slim registration path (config/
 * routes.php); the per-action testAddRoutes() tests already cover it end-to-end
 * via a single-class registry, so here we add a focused smoke test for the
 * method-expansion / naming / flat-path contract.
 */
#[CoversClass(RouteUtil::class)]
class RouteUtilTest extends TestCase
{
    public function testParseRouteTupleMinimalHasNoMiddleware(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $parsed = RouteUtil::parseRouteTuple(['GET', '/books/', $callable]);

        $this->assertSame('GET', $parsed['methods']);
        $this->assertSame('/books/', $parsed['path']);
        $this->assertSame($callable, $parsed['callable']);
        $this->assertSame([], $parsed['middleware']);
    }

    public function testParseRouteTupleWithSingleMiddleware(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $mw = 'Some\\Middleware';
        $parsed = RouteUtil::parseRouteTuple(['GET', '/authors/{id}/notes/', $mw, $callable]);

        $this->assertSame('GET', $parsed['methods']);
        $this->assertSame('/authors/{id}/notes/', $parsed['path']);
        $this->assertSame($callable, $parsed['callable']);
        $this->assertSame([$mw], $parsed['middleware']);
    }

    public function testParseRouteTupleWithMultipleMiddlewareKeepsOrder(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $mw1 = 'First\\Middleware';
        $mw2 = 'Second\\Middleware';
        $parsed = RouteUtil::parseRouteTuple(['POST', '/x/', $mw1, $mw2, $callable]);

        $this->assertSame('POST', $parsed['methods']);
        $this->assertSame([$mw1, $mw2], $parsed['middleware']);
    }

    public function testParseRouteTupleMethodsMayBeAnArray(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $methods = ['GET', 'POST'];
        $parsed = RouteUtil::parseRouteTuple([$methods, '/x/', $callable]);

        $this->assertSame($methods, $parsed['methods']);
        $this->assertSame('/x/', $parsed['path']);
        $this->assertSame([], $parsed['middleware']);
    }

    public function testParseRouteTupleMiddlewareMayBeObjects(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $mw = new class {};
        $parsed = RouteUtil::parseRouteTuple(['GET', '/x/', $mw, $callable]);

        $this->assertSame([$mw], $parsed['middleware']);
    }

    public function testParseRouteTupleTooShortThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RouteUtil::parseRouteTuple(['GET', '/x/']);
    }

    public function testAddRoutesFromMapExpandsGetToHeadAndSetsNames(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $routeMap = [
            'get-hello' => new RouteEntry(
                name: 'get-hello',
                methods: 'GET',
                path: '/hello/',
                callable: $callable,
                middleware: [],
                gated: false,
            ),
            'post-thing' => new RouteEntry(
                name: 'post-thing',
                methods: 'POST',
                path: '/things/',
                callable: $callable,
                middleware: [],
                gated: false,
            ),
        ];

        $app = AppFactory::create();
        RouteUtil::addRoutesFromMap($app, $routeMap);

        $routes = $app->getRouteCollector()->getRoutes();
        $this->assertCount(2, $routes);

        // Slim keys routes by identifier, not name — index by name ourselves.
        $byName = [];
        foreach ($routes as $route) {
            $byName[$route->getName()] = $route;
        }

        // GET expands to GET + HEAD (historical Slim behavior); POST stays POST.
        $this->assertArrayHasKey('get-hello', $byName);
        $this->assertArrayHasKey('post-thing', $byName);
        $this->assertSame(['GET', 'HEAD'], $byName['get-hello']->getMethods());
        $this->assertSame(['POST'], $byName['post-thing']->getMethods());

        // Paths are registered flat (already prefixed in the map).
        $this->assertSame('/hello/', $byName['get-hello']->getPattern());
        $this->assertSame('/things/', $byName['post-thing']->getPattern());
    }

    /**
     * A route whose middleware slot carries the framework-agnostic
     * RoleGuard::class must have the injected $gatekeeper attached in its
     * place (so Slim keeps its Twig 403 page). We prove the swap by passing a
     * sentinel gatekeeper that short-circuits with a known body: if the swap
     * happened, the sentinel runs and the route handler never does.
     */
    public function testAddRoutesFromMapSwapsRoleGuardClassForGatekeeper(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $routeMap = [
            'guarded' => new RouteEntry(
                name: 'guarded',
                methods: 'GET',
                path: '/guarded/',
                callable: $callable,
                middleware: [RoleGuard::class],
                gated: false,
            ),
        ];

        $app = AppFactory::create();
        RouteUtil::addRoutesFromMap($app, $routeMap, $this->sentinelGatekeeper());

        $request = RequestUtil::getServerRequest('GET', '/guarded/');
        $response = $app->handle($request);

        $this->assertSame('GATEKEEPER-RAN', (string) $response->getBody());
    }

    /**
     * A gated route (gated => true) must have the $gatekeeper attached even
     * with an empty per-route middleware list. Again proven functionally: the
     * sentinel gatekeeper short-circuits before the handler.
     */
    public function testAddRoutesFromMapAttachesGatekeeperToGatedRoute(): void
    {
        $callable = [self::class, 'dummyHandler'];
        $routeMap = [
            'gated' => new RouteEntry(
                name: 'gated',
                methods: 'GET',
                path: '/gated/',
                callable: $callable,
                middleware: [],
                gated: true,
            ),
        ];

        $app = AppFactory::create();
        RouteUtil::addRoutesFromMap($app, $routeMap, $this->sentinelGatekeeper());

        $request = RequestUtil::getServerRequest('GET', '/gated/');
        $response = $app->handle($request);

        $this->assertSame('GATEKEEPER-RAN', (string) $response->getBody());
    }

    /**
     * Control case: with no gatekeeper and no RoleGuard middleware, the route
     * handler must run — proving middleware is not attached spuriously.
     */
    public function testAddRoutesFromMapRunsHandlerWithoutGatekeeper(): void
    {
        $routeMap = [
            'open' => new RouteEntry(
                name: 'open',
                methods: 'GET',
                path: '/open/',
                callable: [TestHelper::class, 'respondHandler'],
                middleware: [],
                gated: false,
            ),
        ];

        $app = AppFactory::create();
        RouteUtil::addRoutesFromMap($app, $routeMap);

        $request = RequestUtil::getServerRequest('GET', '/open/');
        $response = $app->handle($request);

        $this->assertSame('HANDLER-RAN', (string) $response->getBody());
    }

    /**
     * A no-op handler used purely as an array-shaped callable in tests whose
     * route handler is never actually invoked. Mirrors the production
     * [ActionClass::class, 'method'] shape so those tests exercise the same
     * callable type the RouteEntry DTO carries.
     */
    public static function dummyHandler(): void {}

    /**
     * Build a PSR-15 middleware that short-circuits with a sentinel body,
     * never calling the wrapped handler. Used to observe (functionally) that a
     * given route middleware was actually attached and runs.
     */
    private function sentinelGatekeeper(): MiddlewareInterface
    {
        $factory = new Psr17Factory();
        return new readonly class ($factory) implements MiddlewareInterface {
            public function __construct(private Psr17Factory $factory) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $response = $this->factory->createResponse();
                $response->getBody()->write('GATEKEEPER-RAN');
                return $response;
            }
        };
    }

    public static function getExpectedRoutes()
    {
        include_once dirname(__DIR__) . '/Actions/MainActionsTest.php';
        include_once dirname(__DIR__) . '/Actions/OpdsActionsTest.php';
        return MainActionsTest::getExpectedRoutes() + OpdsActionsTest::getExpectedRoutes();
    }

    #[DataProvider('getExpectedRoutes')]
    public function testGetPathFromRouteMap($input, $output, $methods, $pattern, ...$args): void
    {
        $this->assertGreaterThan(0, count($args));
        if (is_string($methods) && $methods == 'GET') {
            $expected = $pattern;
            foreach ($input as $name => $value) {
                $expected = str_replace('{' . $name . '}', (string) $value, $expected);
                // let getPathFromRouteMap() encode values if needed
                if (in_array($name, ['file', 'path', 'fname']) && str_contains($value, '%')) {
                    $input[$name] = rawurldecode($value);
                }
            }
            $registry = new ActionRegistry();
            $registry->register(MainActions::class);
            $registry->register(OpdsActions::class);
            $routeMap = $registry->getRouteMap();
            // get named data set in dataProvider
            $routeName = $this->dataName();
            $path = RouteUtil::getPathFromRouteMap($routeMap, $routeName, $input);
            // no search string in path here - keep as query param
            if ($routeName == 'opds-search-page') {
                $params = $input;
                unset($params['page']);
                $expected .= '?' . http_build_query($params);
            }
            $this->assertEquals($expected, $path);
        }
    }
}
