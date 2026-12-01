<?php

use BicBucStriim\Actions\AdminActions;
use BicBucStriim\Actions\MainActions;
use BicBucStriim\Actions\OpdsActions;
use BicBucStriim\AppData\Settings;
use BicBucStriim\Middleware\BasePathDetector;
use BicBucStriim\Middleware\BasePathMiddleware;
use BicBucStriim\Middleware\CalibreConfigMiddleware;
use BicBucStriim\Middleware\CachingMiddleware;
use BicBucStriim\Middleware\DefaultMiddleware;
use BicBucStriim\Middleware\LoginMiddleware;
use BicBucStriim\Middleware\OwnConfigMiddleware;
use BicBucStriim\Security\AuthProvider;
use BicBucStriim\Security\AuthProviderInterface;
use BicBucStriim\Security\AuthServices;
use BicBucStriim\Security\AuthServicesInterface;
use BicBucStriim\Utilities\RequestUtil;
use BicBucStriim\Utilities\RouteEntry;
use BicBucStriim\Utilities\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * @todo test with/without login required + caching
 */
#[CoversClass(BasePathDetector::class)]
#[CoversClass(BasePathMiddleware::class)]
#[CoversClass(CachingMiddleware::class)]
#[CoversClass(CalibreConfigMiddleware::class)]
#[CoversClass(DefaultMiddleware::class)]
#[CoversClass(LoginMiddleware::class)]
#[CoversClass(OwnConfigMiddleware::class)]
#[CoversClass(AuthProvider::class)]
#[CoversClass(AuthServices::class)]
#[CoversClass(\BicBucStriim\Session\SessionFactory::class)]
#[CoversClass(\BicBucStriim\Session\Session::class)]
class MiddlewareTest extends PHPUnit\Framework\TestCase
{
    public static function setUpBeforeClass(): void
    {
        ini_set('session.gc_maxlifetime', 3600);
    }

    /**
     * Attach a neutral _bbs_route attribute so LoginMiddleware can query the
     * target Action class's getLoginPolicy() without running a router.
     *
     * @param array{0: class-string, 1: string} $callable
     */
    private function withMockRoute(Request $request, string $routeName, array $callable): Request
    {
        $route = new RouteEntry($routeName, 'GET', '/', $callable);
        return $request->withAttribute(RequestUtil::BBS_ROUTE, $route);
    }

    /**
     * Map legacy data-provider case names from getExpectedRoutes() to the
     * actual route name and [ActionClass, method] callable.
     *
     * @return array{0: string, 1: array{0: class-string, 1: string}}
     */
    private function getRouteInfoForCase(string $caseName): array
    {
        return match ($caseName) {
            'show_login' => ['main-login', [MainActions::class, 'showLogin']],
            'perform_login' => ['main-login-post', [MainActions::class, 'performLogin']],
            'logout' => ['main-logout', [MainActions::class, 'logout']],
            'title' => ['main-title', [MainActions::class, 'title']],
            'cover' => ['main-cover-v1', [MainActions::class, 'cover']],
            'book' => ['main-book', [MainActions::class, 'book']],
            'kindle' => ['main-kindle', [MainActions::class, 'kindle']],
            'thumbnail' => ['main-thumbnail-v1', [MainActions::class, 'thumbnail']],
            'cover2' => ['main-cover-v2', [MainActions::class, 'cover']],
            'thumbnail2' => ['main-thumbnail-v2', [MainActions::class, 'thumbnail']],
            'book2' => ['main-book-v2', [MainActions::class, 'book_v2']],
            'admin' => ['admin-home', [AdminActions::class, 'admin']],
            'opds' => ['opds-home', [OpdsActions::class, 'opdsRoot']],
            default => [$caseName, [MainActions::class, 'main']],
        };
    }

    public static function getExpectedRoutes()
    {
        return [
            // 'name' => [
            //    input, output (= text, size or header(s)),
            //    method(s), path, ...middleware(s), callable with '$self' string
            //],
            // for html output specify the expected content text
            'show_login' => [
                [], '<title>BicBucStriim :: Login</title>',
                'GET', '/login/', ['$self', 'show_login'],
            ],
            'perform_login' => [
                [], 'hello',
                'POST', '/login/', ['$self', 'perform_login'],
            ],
            'logout' => [
                [], '<title>BicBucStriim :: Logout</title>',
                'GET', '/logout/', ['$self', 'logout'],
            ],
            'title' => [
                ['id' => 7], '<title>BicBucStriim :: Book Details</title>',
                'GET', '/titles/{id}/', ['$self', 'title'],
            ],
            // for file output specify the expected content size
            'cover' => [
                ['id' => 7], 168310,
                'GET', '/titles/{id}/cover/', ['$self', 'cover'],
            ],
            'book' => [
                ['id' => 7, 'file' => 'The%20Stones%20of%20Venice%2C%20Volume%20II%20-%20John%20Ruskin.epub'], 10198,
                'GET', '/titles/{id}/file/{file}', ['$self', 'book'],
            ],
            'kindle' => [
                ['id' => 7, 'file' => 'The%20Stones%20of%20Venice%2C%20Volume%20II%20-%20John%20Ruskin.epub'], 'hello',
                'POST', '/titles/{id}/kindle/{file}', ['$self', 'kindle'],
            ],
            'thumbnail' => [
                ['id' => 7], 51232,
                'GET', '/titles/{id}/thumbnail/', ['$self', 'thumbnail'],
            ],
            // temporary routes for the tailwind templates (= based on the v2.x frontend)
            'cover2' => [
                ['id' => 7], 168310,
                'GET', '/static/covers/{id}/', ['$self', 'cover'],
            ],
            'thumbnail2' => [
                ['id' => 7], 51232,
                'GET', '/static/titlethumbs/{id}/', ['$self', 'thumbnail'],
            ],
            'book2' => [
                ['id' => 7, 'format' => 'epub', 'fname' => 'The%20Stones%20of%20Venice%2C%20Volume%20II%20-%20John%20Ruskin'], 10198,
                'GET', '/static/files/{id}/{format}/{fname}/', ['$self', 'book'],
            ],
            // for redirect etc. specify the expected header(s)
            'admin' => [
                [], ['Location' => './login/'],
                'GET', '/admin/', ['$self', 'admin'],
            ],
            'opds' => [
                [], '<title>BicBucStriim Root Catalog</title>',
                'GET', '/opds/', ['$self', 'opdsRoot'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testAppMainRequest(): void
    {
        $app = TestHelper::getApp();
        $this->assertEquals(\Slim\App::class, $app::class);

        $expected = '<title>BicBucStriim :: Most recent</title>';
        $request = RequestUtil::getServerRequest('GET', '/');
        $response = $app->handle($request);
        $this->assertStringContainsString($expected, (string) $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\Depends('testAppMainRequest')]
    #[\PHPUnit\Framework\Attributes\DataProvider('getExpectedRoutes')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testAppGetRequest($input, $output, $methods, $pattern, ...$args): void
    {
        $this->assertGreaterThan(0, count($args));
        if (is_string($methods) && $methods == 'GET') {
            $app = TestHelper::getApp();

            foreach ($input as $name => $value) {
                $pattern = str_replace('{' . $name . '}', (string) $value, $pattern);
            }
            $expected = $output;
            $request = RequestUtil::getServerRequest('GET', $pattern);
            $response = $app->handle($request);
            if (is_string($expected)) {
                $this->assertStringContainsString($expected, (string) $response->getBody());
            } elseif (is_numeric($expected)) {
                $this->assertEquals($expected, $response->getHeaderLine('Content-Length'));
                $this->assertEquals($expected, strlen((string) $response->getBody()));
            } elseif (is_array($expected)) {
                foreach ($expected as $header => $line) {
                    $this->assertEquals($line, $response->getHeaderLine($header));
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('getExpectedRoutes')]
    public function testMustLoginNoAuth($input, $output, $methods, $pattern, ...$args): void
    {
        $this->assertGreaterThan(0, count($args));
        if (is_string($methods) && $methods == 'GET') {
            $app = TestHelper::getAppWithContainer();
            $settings = $app->getContainer()->get(Settings::class);
            $settings->must_login = 1;
            $app->getContainer()->set(Settings::class, $settings);

            foreach ($input as $name => $value) {
                $pattern = str_replace('{' . $name . '}', (string) $value, $pattern);
            }
            $request = RequestUtil::getServerRequest('GET', $pattern);
            [$routeName, $callable] = $this->getRouteInfoForCase((string) $this->dataName());
            $request = $this->withMockRoute($request, $routeName, $callable);
            // Expect the handler to process if authorized
            if (is_string($output)) {
                $expected = $output;
            } elseif (is_numeric($output)) {
                $expected = (string) $output;
            } elseif (is_array($output)) {
                $expected = json_encode($output);
            } else {
                $expected = null;
            }
            $handler = TestHelper::getHandler($app, $expected);

            // Expect to be redirected here, except for login/logout and static resources
            $expected = ['Location' => 'vendor/bin/login/'];
            $noRedirect = ['/login/', '/logout/', '/cover/', '/thumbnail/', '/covers/', '/titlethumbs/'];
            foreach ($noRedirect as $skip) {
                if (str_contains((string) $pattern, $skip)) {
                    $expected = (string) $output;
                    break;
                }
            }
            // Expect to get authentication error for /opds
            if (str_contains((string) $pattern, '/opds')) {
                $expected = ['WWW-Authenticate' => 'Basic realm="BicBucStriim"'];
            }

            $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);
            $response = $middleware->process($request, $handler);
            $this->assertEquals(\Nyholm\Psr7\Response::class, $response::class);
            if (is_string($expected)) {
                $this->assertStringContainsString($expected, (string) $response->getBody());
            } elseif (is_array($expected)) {
                foreach ($expected as $header => $line) {
                    $this->assertEquals($line, $response->getHeaderLine($header));
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('getExpectedRoutes')]
    public function testMustLoginWithAuth($input, $output, $methods, $pattern, ...$args): void
    {
        $this->assertGreaterThan(0, count($args));
        if (is_string($methods) && $methods == 'GET') {
            $app = TestHelper::getAppWithContainer();
            $settings = $app->getContainer()->get(Settings::class);
            $settings->must_login = 1;
            $app->getContainer()->set(Settings::class, $settings);

            foreach ($input as $name => $value) {
                $pattern = str_replace('{' . $name . '}', (string) $value, $pattern);
            }
            $request = RequestUtil::getServerRequest('GET', $pattern);
            [$routeName, $callable] = $this->getRouteInfoForCase((string) $this->dataName());
            $request = $this->withMockRoute($request, $routeName, $callable);
            // Expect the handler to process when authorized
            if (is_string($output)) {
                $expected = $output;
            } elseif (is_numeric($output)) {
                $expected = (string) $output;
            } elseif (is_array($output)) {
                $expected = json_encode($output);
            } else {
                $expected = null;
            }
            $handler = TestHelper::getHandler($app, $expected);

            // Build mock LoginMiddleware with is_authenticated() == true
            $middleware = $this->getMockBuilder(LoginMiddleware::class)
                ->setConstructorArgs([$app->getContainer(), $settings['appname'], []])
                ->onlyMethods(['is_authenticated'])
                ->getMock();
            // Not expects($this->once()) because this will not be called for static resources
            if (in_array($this->dataName(), ['cover', 'thumbnail', 'cover2', 'thumbnail2'])) {
                $middleware->expects($this->never())->method('is_authenticated')->willReturn(true);
            } else {
                $middleware->expects($this->once())->method('is_authenticated')->willReturn(true);
            }

            $response = $middleware->process($request, $handler);
            $this->assertEquals(\Nyholm\Psr7\Response::class, $response::class);
            $this->assertStringContainsString($expected, (string) $response->getBody());
        }
    }

    public function testIsAuthorizedWithAuthValid(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $this->withMockRoute($request, 'admin-home', [AdminActions::class, 'admin']);
        // Make sure userData is considered "valid"
        $userData = [
            'id' => 1,
            'role' => 1,
        ];
        $auth = TestHelper::getAuth($request, $userData);
        // Set auth resume service for session
        //$app->getContainer()->set('resume_service', TestHelper::getAuthFactory($request)->newResumeService());
        $authFactory = TestHelper::getAuthFactory($request);
        $authServices = $app->getContainer()->get(AuthServicesInterface::class);
        $authServices->setAuthFactory($authFactory);

        // Build mock AuthProvider with makeAuthTracker == $auth
        $authProvider = $this->getMockBuilder(AuthProvider::class)
            ->setConstructorArgs([$authServices, $app->getContainer()->get(\BicBucStriim\AppData\BicBucStriim::class)->getDataDb()])
            ->onlyMethods(['makeAuthTracker'])
            ->getMock();
        $authProvider->expects($this->once())->method('makeAuthTracker')->willReturn($auth);
        $app->getContainer()->set(AuthProviderInterface::class, $authProvider);

        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);

        $expected = 'Expected!';
        $handler = TestHelper::getHandler($app, $expected);

        $response = $middleware->process($request, $handler);
        $this->assertEquals(\Nyholm\Psr7\Response::class, $response::class);
        $this->assertStringContainsString($expected, (string) $response->getBody());
    }

    public function testIsAuthorizedWithAuthInvalid(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $this->withMockRoute($request, 'admin-home', [AdminActions::class, 'admin']);
        // Make sure userData is considered "invalid" = missing id and role
        $userData = [
            'invalid' => true,
        ];
        $auth = TestHelper::getAuth($request, $userData);
        // Set auth resume service for session
        //$app->getContainer()->set('resume_service', TestHelper::getAuthFactory($request)->newResumeService());
        $authFactory = TestHelper::getAuthFactory($request);
        $authServices = $app->getContainer()->get(AuthServicesInterface::class);
        $authServices->setAuthFactory($authFactory);

        // Build mock AuthProvider with makeAuthTracker == $auth
        $authProvider = $this->getMockBuilder(AuthProvider::class)
            ->setConstructorArgs([$authServices, $app->getContainer()->get(\BicBucStriim\AppData\BicBucStriim::class)->getDataDb()])
            ->onlyMethods(['makeAuthTracker'])
            ->getMock();
        $authProvider->expects($this->once())->method('makeAuthTracker')->willReturn($auth);
        $app->getContainer()->set(AuthProviderInterface::class, $authProvider);

        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);

        $expected = 'Handled!';
        $handler = TestHelper::getHandler($app, $expected);

        // Expect to be redirected here
        $expected = ['Location' => 'vendor/bin/login/'];
        $response = $middleware->process($request, $handler);
        $this->assertEquals(\Nyholm\Psr7\Response::class, $response::class);
        foreach ($expected as $header => $line) {
            $this->assertEquals($line, $response->getHeaderLine($header));
        }
    }

    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testIsAuthorizedWithPhpAuthTrue(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $request->withHeader('PHP_AUTH_USER', 'admin')->withHeader('PHP_AUTH_PW', 'admin');
        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);
        $middleware->setRequester($request, $settings);

        $result = $middleware->is_authenticated($request);
        $this->assertTrue($result);
        unset($_SESSION[\Aura\Auth\Auth::class]);
    }

    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testIsAuthorizedWithPhpAuthFalse(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $request->withHeader('PHP_AUTH_USER', 'admin')->withHeader('PHP_AUTH_PW', 'wrong');
        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);
        $middleware->setRequester($request, $settings);

        $result = $middleware->is_authenticated($request);
        $this->assertFalse($result);
        unset($_SESSION[\Aura\Auth\Auth::class]);
    }

    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testIsAuthorizedWithHttpAuthTrue(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $request->withHeader('Authorization', 'Basic ' . base64_encode('admin:admin'));
        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);
        $middleware->setRequester($request, $settings);

        $result = $middleware->is_authenticated($request);
        $this->assertTrue($result);
        unset($_SESSION[\Aura\Auth\Auth::class]);
    }

    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testIsAuthorizedWithHttpAuthFalse(): void
    {
        $app = TestHelper::getAppWithContainer();
        $settings = $app->getContainer()->get(Settings::class);
        $settings->must_login = 1;
        $app->getContainer()->set(Settings::class, $settings);

        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $request = $request->withHeader('Authorization', 'Basic ' . base64_encode('admin:wrong'));
        $middleware = new LoginMiddleware($app->getContainer(), $settings['appname'], []);
        $middleware->setRequester($request, $settings);

        $result = $middleware->is_authenticated($request);
        $this->assertFalse($result);
        unset($_SESSION[\Aura\Auth\Auth::class]);
    }
}
