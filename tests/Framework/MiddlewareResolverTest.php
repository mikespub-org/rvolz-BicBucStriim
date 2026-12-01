<?php

namespace BicBucStriim\Tests\Framework;

use BicBucStriim\AppData\Settings;
use BicBucStriim\Framework\MiddlewareResolver;
use BicBucStriim\Framework\RoleGuard;
use BicBucStriim\Middleware\LoginMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Tests for the shared, framework-agnostic middleware resolver.
 *
 * The resolver turns a route's abstract middleware entries (class-strings or
 * objects) into concrete PSR-15 instances. It supports optional container-based
 * dependency injection, a RoleGuard special case (needs a PSR-17 factory), and a
 * no-argument-constructor fallback, and defensively skips anything that is not
 * valid PSR-15 middleware.
 */
#[CoversClass(MiddlewareResolver::class)]
class MiddlewareResolverTest extends TestCase
{
    /** A middleware with a no-argument constructor. */
    private function makeNoArgMiddlewareClass(): string
    {
        return new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        }::class;
    }

    /** Minimal PSR-11 container stub (mirrors ContainerAdapterTest). */
    private function makePsr11Container(array $entries = []): \Psr\Container\ContainerInterface
    {
        return new class ($entries) implements \Psr\Container\ContainerInterface {
            private array $entries;

            public function __construct(array $entries)
            {
                $this->entries = $entries;
            }

            public function get(string $id): mixed
            {
                if (!array_key_exists($id, $this->entries)) {
                    throw new class extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {};
                }
                return $this->entries[$id];
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->entries);
            }
        };
    }

    public function testObjectMiddlewarePassesThrough(): void
    {
        $instance = new RoleGuard(new Psr17Factory());
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolve([$instance]);

        $this->assertCount(1, $resolved);
        $this->assertSame($instance, $resolved[0]);
    }

    public function testRoleGuardClassStringUsesResponseFactory(): void
    {
        $resolver = new MiddlewareResolver(null, new Psr17Factory());

        $resolved = $resolver->resolve([RoleGuard::class]);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(RoleGuard::class, $resolved[0]);
    }

    public function testClassStringFallsBackToNoArgConstructor(): void
    {
        $class = $this->makeNoArgMiddlewareClass();
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolve([$class]);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf($class, $resolved[0]);
    }

    public function testClassStringResolvesViaContainerWhenAvailable(): void
    {
        // A container-provided instance must win over the no-arg fallback, even
        // for RoleGuard: this proves the optional DI path is preferred.
        $provided = new RoleGuard(new Psr17Factory());
        $container = $this->makePsr11Container([RoleGuard::class => $provided]);
        $resolver = new MiddlewareResolver($container);

        $resolved = $resolver->resolve([RoleGuard::class]);

        $this->assertCount(1, $resolved);
        $this->assertSame($provided, $resolved[0], 'container-provided instance should win');
    }

    public function testNonMiddlewareObjectIsSkipped(): void
    {
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolve([new \stdClass()]);

        $this->assertSame([], $resolved);
    }

    public function testUnknownClassStringIsSkipped(): void
    {
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolve(['BicBucStriim\\Does\\Not\\Exist']);

        $this->assertSame([], $resolved);
    }

    public function testMixedEntriesResolveAndSkip(): void
    {
        $guard = new RoleGuard(new Psr17Factory());
        $noArg = $this->makeNoArgMiddlewareClass();
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolve([$guard, $noArg, new \stdClass()]);

        $this->assertCount(2, $resolved);
        $this->assertSame($guard, $resolved[0]);
        $this->assertInstanceOf($noArg, $resolved[1]);
    }

    public function testEmptyListResolvesToEmptyArray(): void
    {
        $resolver = new MiddlewareResolver();
        $this->assertSame([], $resolver->resolve([]));
    }

    public function testResolveForRouteUngatedPassesThrough(): void
    {
        $noArg = $this->makeNoArgMiddlewareClass();
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolveForRoute(false, [$noArg]);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf($noArg, $resolved[0]);
    }

    public function testResolveForRouteUngatedEmptyStaysEmpty(): void
    {
        $resolver = new MiddlewareResolver();

        $this->assertSame([], $resolver->resolveForRoute(false, []));
    }

    public function testResolveForRouteGatedPrependsGuard(): void
    {
        $noArg = $this->makeNoArgMiddlewareClass();
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolveForRoute(true, [$noArg]);

        $this->assertCount(2, $resolved);
        $this->assertInstanceOf(RoleGuard::class, $resolved[0]);
        $this->assertInstanceOf($noArg, $resolved[1]);
    }

    public function testResolveForRouteGatedEmptyYieldsOnlyGuard(): void
    {
        $resolver = new MiddlewareResolver();

        $resolved = $resolver->resolveForRoute(true, []);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(RoleGuard::class, $resolved[0]);
    }

    public function testResolveForRouteGatedDoesNotDuplicateGuard(): void
    {
        $resolver = new MiddlewareResolver();

        // Route already carries the guard (e.g. main-author-note) and is also
        // in a gated group: exactly one guard instance must result.
        $resolved = $resolver->resolveForRoute(true, [RoleGuard::class]);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(RoleGuard::class, $resolved[0]);
    }

    public function testResolveForRouteGatedKeepsContainerGuardFirst(): void
    {
        // A container-provided guard must win over the fallback and stay first.
        $provided = new RoleGuard(new Psr17Factory());
        $container = $this->makePsr11Container([RoleGuard::class => $provided]);
        $resolver = new MiddlewareResolver($container);
        $noArg = $this->makeNoArgMiddlewareClass();

        $resolved = $resolver->resolveForRoute(true, [$noArg]);

        $this->assertCount(2, $resolved);
        $this->assertSame($provided, $resolved[0]);
        $this->assertInstanceOf($noArg, $resolved[1]);
    }

    // --- LoginMiddleware tests -----------------------------------------------

    /**
     * Without a container, $withLogin=true must produce no LoginMiddleware
     * (LoginMiddleware cannot be constructed without a container).
     */
    public function testWithLoginFalseProducesNoLoginMiddleware(): void
    {
        $resolver = new MiddlewareResolver();

        // $withLogin defaults to false, so even with a route-level entry it must
        // not be auto-prepended.
        $resolved = $resolver->resolveForRoute(false, []);
        $this->assertSame([], $resolved);
    }

    /**
     * Without a container, $withLogin=true silently skips LoginMiddleware.
     */
    public function testWithLoginTrueWithoutContainerProducesNoLoginMiddleware(): void
    {
        $resolver = new MiddlewareResolver(null);

        $resolved = $resolver->resolveForRoute(false, [], true);
        $this->assertSame([], $resolved);
    }

    /**
     * With a container that provides Settings, $withLogin=true prepends a
     * LoginMiddleware instance resolved from the container.
     */
    public function testWithLoginTrueWithContainerPrependsLoginMiddleware(): void
    {
        $settings = new Settings(['appname' => 'TestApp', 'must_login' => 0]);
        // We need a minimal container that also knows BicBucStriim and AuthProvider
        // so LoginMiddleware can be instantiated.  Use the real test container.
        $container = include dirname(__DIR__, 2) . '/config/container.php';
        $container->set(Settings::class, $settings);

        $resolver = new MiddlewareResolver($container);

        $resolved = $resolver->resolveForRoute(false, [], true);

        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(LoginMiddleware::class, $resolved[0]);
    }

    /**
     * When a LoginMiddleware instance is already in the route entries,
     * $withLogin=true must not add a second one.
     */
    public function testWithLoginTrueDoesNotDuplicateLoginMiddleware(): void
    {
        $container = include dirname(__DIR__, 2) . '/config/container.php';
        $settings = new Settings(['appname' => 'TestApp', 'must_login' => 0]);
        $container->set(Settings::class, $settings);

        $resolver = new MiddlewareResolver($container);
        // Pre-resolve one instance and pass it in as an object entry.
        $existing = $resolver->resolveForRoute(false, [], true);
        $this->assertCount(1, $existing);

        // Passing the already-resolved instance back must not duplicate it.
        $resolved = $resolver->resolveForRoute(false, [$existing[0]], true);
        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(LoginMiddleware::class, $resolved[0]);
    }

    /**
     * With $withLogin=true and a gated route, the order must be:
     * LoginMiddleware first, then RoleGuard.
     */
    public function testWithLoginAndGatedProducesLoginThenRoleGuard(): void
    {
        $container = include dirname(__DIR__, 2) . '/config/container.php';
        $settings = new Settings(['appname' => 'TestApp', 'must_login' => 0]);
        $container->set(Settings::class, $settings);

        $resolver = new MiddlewareResolver($container);

        $resolved = $resolver->resolveForRoute(true, [], true);

        $this->assertCount(2, $resolved);
        $this->assertInstanceOf(LoginMiddleware::class, $resolved[0]);
        $this->assertInstanceOf(RoleGuard::class, $resolved[1]);
    }
}
