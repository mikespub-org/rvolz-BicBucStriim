<?php

declare(strict_types=1);

namespace BicBucStriim\Framework\Event;

use BicBucStriim\Actions\DefaultActions;
use BicBucStriim\Framework\MiddlewareDispatcher;
use BicBucStriim\Framework\MiddlewareResolver;
use BicBucStriim\Utilities\RequestUtil;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\PsrHttpFactoryInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Psr\Http\Message\ResponseInterface as PsrResponse;
use Psr\Http\Message\ServerRequestInterface as PsrRequest;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Listens to the kernel.controller event to run our Action classes inside a
 * PSR-15 middleware pipeline. This replicates the behaviour of the Slim
 * ActionsWrapperStrategy and the custom App's dispatch.
 *
 * When a route carries middleware (the group admin guard for gated routes,
 * plus any route-level middleware such as RoleGuard::class), the action is
 * executed inside the shared MiddlewareDispatcher and the resulting response is
 * set on the event, which short-circuits Symfony's own controller invocation
 * (HttpKernel::handleRaw checks hasResponse() after dispatching kernel.controller).
 * When there is no middleware, the action is initialized and left for Symfony to
 * invoke as usual (the PsrResponseListener then converts the PSR-7 result).
 * @suppress PHP0413
 */
#[AsEventListener(event: KernelEvents::CONTROLLER, method: 'onKernelController')]
class ActionInitializeListener
{
    public function __construct(
        private readonly PsrHttpFactoryInterface $psrHttpFactory,
        private readonly MiddlewareResolver $middlewareResolver,
        private readonly HttpFoundationFactoryInterface $httpFoundationFactory,
    ) {}

    public function onKernelController(ControllerEvent $event): void
    {
        $controller = $event->getController();

        // Context-free Closure route: no action instance, but still run through
        // the shared PSR-15 pipeline (see dispatchClosure()).
        if ($controller instanceof \Closure) {
            $this->dispatchClosure($event, $controller);
            return;
        }

        // Only handle our Action classes; leave every other controller alone.
        if (!is_array($controller) || !$controller[0] instanceof DefaultActions) {
            return;
        }

        $this->dispatchAction($event, $controller);
    }

    /**
     * Resolve the PSR-15 middleware for the current route.
     *
     * Symfony has no native per-route middleware, so ActionRouteLoader carries
     * both the group gatekeeper flag (_bbs_gated, e.g. Admin/Metadata/Extra) and
     * the route-level middleware (_bbs_middleware, e.g. RoleGuard::class on
     * main-author-note) as route defaults. resolveForRoute() is the single,
     * container-aware spelling of the gated+route policy shared with the custom
     * App and Laravel adapters.
     */
    private function resolveMiddleware(Request $request): array
    {
        $gated = $request->attributes->getBoolean('_bbs_gated');
        $routeMiddleware = $request->attributes->get('_bbs_middleware', []);
        return $this->middlewareResolver->resolveForRoute($gated, $routeMiddleware, true);
    }

    /**
     * Run a terminal handler inside the shared PSR-15 pipeline with a PSR-7
     * request, then bridge the PSR-7 response back to a native Symfony response
     * via setResponse() — short-circuiting Symfony's own controller invocation.
     *
     * @param array<int, mixed> $middleware already resolved via resolveMiddleware()
     */
    private function runInPipeline(ControllerEvent $event, array $middleware, RequestHandlerInterface $handler): void
    {
        $request = $event->getRequest();
        $psrRequest = $this->psrHttpFactory->createRequest($request);
        $routeName = $request->attributes->get('_route');
        $callable = $request->attributes->get('_bbs_callable');
        if ($routeName !== null || $callable !== null) {
            $psrRequest = $psrRequest->withAttribute(RequestUtil::BBS_ROUTE, [$routeName, $callable]);
        }
        $psrResponse = new MiddlewareDispatcher($middleware, $handler)->handle($psrRequest);
        $event->setResponse($this->httpFoundationFactory->createResponse($psrResponse));
    }

    /**
     * Dispatch a context-free Closure route. There is no action instance to
     * initialize, but the closure still runs through the shared PSR-15 middleware
     * pipeline (with a PSR-7 request) so route/group middleware applies and the
     * closure behaves exactly as it does on the custom App and Laravel.
     */
    private function dispatchClosure(ControllerEvent $event, \Closure $callable): void
    {
        $request = $event->getRequest();
        $routeParams = array_values($request->attributes->get('_route_params', []));
        $handler = new readonly class ($callable, $routeParams) implements RequestHandlerInterface {
            public function __construct(
                private \Closure $callable,
                private array $args,
            ) {}

            public function handle(PsrRequest $request): PsrResponse
            {
                return ($this->callable)($request, null, ...$this->args);
            }
        };
        $this->runInPipeline($event, $this->resolveMiddleware($request), $handler);
    }

    /**
     * Dispatch an Action-class route. With LoginMiddleware now always prepended
     * (when a container is wired), middleware is non-empty for every action route.
     * The pipeline calls setResponse() so Symfony skips its own controller
     * invocation (matching the custom App and Laravel behaviour). The terminal
     * handler initializes the action and invokes the method with route parameters.
     *
     * If for any reason the resolver returns no middleware (e.g. no container),
     * the action is initialized on the raw PSR-7 request and left for Symfony to
     * invoke as usual (PsrResponseListener converts the result).
     */
    private function dispatchAction(ControllerEvent $event, array $controller): void
    {
        /** @var DefaultActions $actionInstance */
        [$actionInstance, $method] = $controller;
        $request = $event->getRequest();
        $middleware = $this->resolveMiddleware($request);

        if (empty($middleware)) {
            // Fallback: no middleware resolved (no container). Initialize the
            // action with a bare PSR-7 request and let Symfony invoke it as usual.
            $psrRequest = $this->psrHttpFactory->createRequest($request);
            $actionInstance->initialize($psrRequest, null);
            return;
        }

        // Middleware present (at minimum LoginMiddleware): run the action inside
        // the shared PSR-15 pipeline and take over the response via setResponse().
        // The terminal handler initializes the action and calls the method with
        // the route parameters — the same positional-args convention the custom
        // App and Laravel use.
        $routeParams = array_values($request->attributes->get('_route_params', []));
        $handler = new readonly class ($actionInstance, $method, $routeParams) implements RequestHandlerInterface {
            public function __construct(
                private DefaultActions $action,
                private string $method,
                private array $args,
            ) {}

            public function handle(PsrRequest $request): PsrResponse
            {
                $this->action->initialize($request, null);
                return $this->action->{$this->method}(...$this->args);
            }
        };
        $this->runInPipeline($event, $middleware, $handler);
    }
}
