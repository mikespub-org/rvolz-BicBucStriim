<?php

/**
 * BicBucStriim
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

namespace BicBucStriim\Security;

use Aura\Auth\Status;
use Aura\Auth\Verifier\PasswordVerifier;
use BicBucStriim\Session\Session;
use BicBucStriim\Session\SessionFactory;
use BicBucStriim\Utilities\RequestUtil;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Framework-agnostic authentication provider handling session resume and HTTP/PHP Basic auth.
 */
class AuthProvider implements AuthProviderInterface
{
    protected AuthServices $authService;
    protected \PDO $pdo;
    protected LoggerInterface $logger;

    public function __construct(AuthServices $authService, \PDO $pdo, ?LoggerInterface $logger = null)
    {
        $this->authService = $authService;
        $this->pdo = $pdo;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Authenticate the request via existing session cookie or HTTP/PHP Basic auth headers.
     * Attaches '_bbs_auth' and '_bbs_session' attributes to the returned request.
     *
     * @param Request $request HTTP request
     * @param string $basePath Base path for the session cookie
     * @return Request Updated request with '_bbs_auth' and '_bbs_session' attributes
     */
    public function authenticate(Request $request, string $basePath = ''): Request
    {
        // pre-authenticated request e.g. for AdminActionsTest
        if ($request->getAttribute(RequestUtil::BBS_AUTH)?->isValid()) {
            return $request;
        }
        $session = $this->makeSession($request, $basePath);
        $authTracker = $this->makeAuthTracker($request, $session);
        // @internal this sets '_bbs_auth' attribute on $request
        $request = $request->withAttribute(RequestUtil::BBS_AUTH, $authTracker);
        try {
            $this->authService->resume($authTracker);
            // @internal this sets '_bbs_session' attribute on $request
            $request = $request->withAttribute(RequestUtil::BBS_SESSION, $session);
        } catch (\ErrorException $e) {
            $this->logger->warning('login error: bad cookie data ' . var_export($e::class, true));
        }
        $this->logger->debug("after resume: " . $authTracker->getStatus());
        if ($authTracker->isValid()) {
            // already logged in -- check for bad cookie contents
            $ud = $authTracker->getUserData();
            if (!empty($ud) && array_key_exists('role', $ud) && array_key_exists('id', $ud)) {
                // contents seems ok
                return $request;
            }
            $this->logger->warning("bad cookie contents: killing session");
            // bad cookie contents, kill it
            $session->destroy();
            $authTracker->setStatus(Status::ANON);
            return $request;
        }
        // not logged in - check for login info
        $authArray = $this->checkPhpAuth($request);
        $authArray ??= $this->checkHttpAuth($request);
        $this->logger->debug('login auth: ' . var_export($authArray, true));
        // if auth info found check the database
        if (is_null($authArray)) {
            return $request;
        }
        try {
            $this->authService->login($authTracker, [
                'username' => $authArray[0],
                'password' => $authArray[1],
            ]);
            $this->logger->debug('login status: ' . var_export($authTracker->getStatus(), true));
        } catch (\Aura\Auth\Exception $e) {
            $this->logger->debug('login error: ' . var_export($e::class, true));
        }
        return $request;
    }

    /**
     * Get session manager for current request
     * @param Request $request HTTP request
     * @param string $basePath
     * @return Session
     */
    protected function makeSession(Request $request, string $basePath = ''): Session
    {
        $sessionFactory = new SessionFactory();
        $session = $sessionFactory->newInstance($request->getCookieParams());
        // this can only happen once - see https://github.com/auraphp/Aura.Session/pull/80
        $session->setCookieParams(['path' => $basePath . '/']);
        return $session;
    }

    /**
     * Get authentication tracker for current request and session manager
     * @param Request $request HTTP request
     * @param Session $session
     * @return Auth
     */
    protected function makeAuthTracker(Request $request, Session $session): Auth
    {
        $authFactory = new AuthFactory($request->getCookieParams(), $session);
        $hash = new PasswordVerifier(PASSWORD_BCRYPT);
        $cols = ['username', 'password', 'id', 'email', 'role', 'languages', 'tags'];
        $pdoAdapter = $authFactory->newPdoAdapter($this->pdo, $hash, $cols, 'user');
        // Set auth factory and adapter for auth services
        $this->authService->setAuthFactory($authFactory);
        $this->authService->setAdapter($pdoAdapter);
        return $authFactory->newInstance();
    }

    /**
     * Look for PHP authentication headers
     * @param Request $request HTTP request
     * @return ?array{0: string, 1: string} with username and password, or null
     */
    protected function checkPhpAuth(Request $request): ?array
    {
        $authUser = $request->getHeaderLine('PHP_AUTH_USER');
        $authPass = $request->getHeaderLine('PHP_AUTH_PW');
        if (!empty($authUser) && !empty($authPass)) {
            return [$authUser, $authPass];
        }
        return null;
    }

    /**
     * Look for a HTTP Authorization header and decode it
     * @param Request $request HTTP request
     * @return ?array<string> with username and password, or null
     */
    protected function checkHttpAuth(Request $request): ?array
    {
        $b64auth = $request->getHeaderLine('Authorization');
        if (!empty($b64auth)) {
            $auth_array1 = preg_split('/ /', $b64auth);
            if (empty($auth_array1) || strcasecmp('Basic', $auth_array1[0]) != 0) {
                return null;
            }
            if (sizeof($auth_array1) != 2 || empty($auth_array1[1])) {
                return null;
            }
            $auth = base64_decode($auth_array1[1]);
            return preg_split('/:/', $auth, 2);
        }
        return null;
    }
}
