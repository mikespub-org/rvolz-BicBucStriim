<?php

declare(strict_types=1);

namespace BicBucStriim\Tests\Security;

use Aura\Auth\Session\NullSegment;
use Aura\Auth\Session\NullSession;
use Aura\Auth\Status;
use BicBucStriim\Security\Auth;
use BicBucStriim\Security\AuthFactory;
use BicBucStriim\Security\AuthProvider;
use BicBucStriim\Security\AuthServices;
use BicBucStriim\Session\Session;
use BicBucStriim\Session\SessionFactory;
use BicBucStriim\Utilities\RequestUtil;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuthFactory::class)]
#[CoversClass(AuthProvider::class)]
#[CoversClass(AuthServices::class)]
#[CoversClass(Session::class)]
#[CoversClass(SessionFactory::class)]
class AuthProviderTest extends TestCase
{
    protected function setUp(): void
    {
        ini_set('session.gc_maxlifetime', '3600');
        ini_set('session.save_path', sys_get_temp_dir());
    }

    private function createPdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE user (id INTEGER PRIMARY KEY, username TEXT, password TEXT, email TEXT, role INTEGER, languages TEXT, tags TEXT)');
        $hash = password_hash('secret', PASSWORD_BCRYPT);
        $stmt = $pdo->prepare('INSERT INTO user (id, username, password, email, role, languages, tags) VALUES (1, ?, ?, ?, 1, "", "")');
        $stmt->execute(['admin', $hash, 'admin@example.com']);
        return $pdo;
    }

    public function testPreAuthenticatedRequestIsReturnedUnchanged(): void
    {
        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $authFactory = new AuthFactory($request->getCookieParams(), new NullSession(), new NullSegment());
        $auth = $authFactory->newInstance();
        $auth->setStatus(Status::VALID);
        $request = $request->withAttribute(RequestUtil::BBS_AUTH, $auth);

        $provider = new AuthProvider(new AuthServices(), $this->createPdo());
        $result = $provider->authenticate($request);

        $this->assertSame($request, $result);
        $this->assertTrue($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
    }

    public function testValidResumedSessionRemainsValid(): void
    {
        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $authFactory = new AuthFactory($request->getCookieParams(), new NullSession(), new NullSegment());
        $auth = $authFactory->newInstance();
        $auth->setStatus(Status::VALID);
        $auth->setUserName('admin');
        $auth->setUserData(['id' => 1, 'role' => 1]);
        $auth->setFirstActive(time() - 60);
        $auth->setLastActive(time());

        $authServices = new AuthServices();
        $authServices->setAuthFactory($authFactory);

        $provider = $this->getMockBuilder(AuthProvider::class)
            ->setConstructorArgs([$authServices, $this->createPdo()])
            ->onlyMethods(['makeAuthTracker'])
            ->getMock();
        $provider->expects($this->once())->method('makeAuthTracker')->willReturn($auth);

        $result = $provider->authenticate($request);

        $this->assertTrue($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        $this->assertInstanceOf(Session::class, $result->getAttribute(RequestUtil::BBS_SESSION));
    }

    public function testInvalidCookieContentsDestroysSessionAndResetsStatus(): void
    {
        $request = RequestUtil::getServerRequest('GET', '/admin/');
        $authFactory = new AuthFactory($request->getCookieParams(), new NullSession(), new NullSegment());
        $auth = $authFactory->newInstance();
        $auth->setStatus(Status::VALID);
        $auth->setUserName('admin');
        $auth->setUserData(['invalid' => true]);
        $auth->setFirstActive(time() - 60);
        $auth->setLastActive(time());

        $authServices = new AuthServices();
        $authServices->setAuthFactory($authFactory);

        $provider = $this->getMockBuilder(AuthProvider::class)
            ->setConstructorArgs([$authServices, $this->createPdo()])
            ->onlyMethods(['makeAuthTracker'])
            ->getMock();
        $provider->expects($this->once())->method('makeAuthTracker')->willReturn($auth);

        $result = $provider->authenticate($request);

        $this->assertFalse($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        $this->assertSame(Status::ANON, $result->getAttribute(RequestUtil::BBS_AUTH)->getStatus());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPhpBasicAuthValid(): void
    {
        $provider = new AuthProvider(new AuthServices(), $this->createPdo());

        $validRequest = RequestUtil::getServerRequest('GET', '/admin/')
            ->withHeader('PHP_AUTH_USER', 'admin')
            ->withHeader('PHP_AUTH_PW', 'secret');
        $result = $provider->authenticate($validRequest);
        $this->assertTrue($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        unset($_SESSION[Auth::class]);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPhpBasicAuthInvalid(): void
    {
        $provider = new AuthProvider(new AuthServices(), $this->createPdo());

        $invalidRequest = RequestUtil::getServerRequest('GET', '/admin/')
            ->withHeader('PHP_AUTH_USER', 'admin')
            ->withHeader('PHP_AUTH_PW', 'wrong');
        $result = $provider->authenticate($invalidRequest);
        $this->assertFalse($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        unset($_SESSION[Auth::class]);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testHttpBasicAuthValid(): void
    {
        $provider = new AuthProvider(new AuthServices(), $this->createPdo());

        $validRequest = RequestUtil::getServerRequest('GET', '/admin/')
            ->withHeader('Authorization', 'Basic ' . base64_encode('admin:secret'));
        $result = $provider->authenticate($validRequest);
        $this->assertTrue($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        unset($_SESSION[Auth::class]);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testHttpBasicAuthInvalid(): void
    {
        $provider = new AuthProvider(new AuthServices(), $this->createPdo());

        $invalidRequest = RequestUtil::getServerRequest('GET', '/admin/')
            ->withHeader('Authorization', 'Basic ' . base64_encode('admin:wrong'));
        $result = $provider->authenticate($invalidRequest);
        $this->assertFalse($result->getAttribute(RequestUtil::BBS_AUTH)->isValid());
        unset($_SESSION[Auth::class]);
    }

    public function testHttpBasicPasswordMayContainColons(): void
    {
        $provider = new AuthProvider(new AuthServices(), $this->createPdo());
        $request = RequestUtil::getServerRequest('GET', '/admin/')
            ->withHeader('Authorization', 'Basic ' . base64_encode('admin:p:a:ss'));

        $method = new \ReflectionMethod($provider, 'checkHttpAuth');
        $this->assertSame(['admin', 'p:a:ss'], $method->invoke($provider, $request));
    }
}
