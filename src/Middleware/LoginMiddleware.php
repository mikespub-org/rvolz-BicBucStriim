<?php

/**
 * BicBucStriim
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

namespace BicBucStriim\Middleware;

use BicBucStriim\Actions\DefaultActions;
use BicBucStriim\Security\AuthProvider;
use BicBucStriim\Security\AuthProviderInterface;
use BicBucStriim\Security\AuthServicesInterface;
use BicBucStriim\Utilities\InputUtil;
use BicBucStriim\Utilities\L10n;
use BicBucStriim\Utilities\ResponseUtil;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

class LoginMiddleware extends DefaultMiddleware
{
    /** @var string */
    protected $realm;
    /** @var array<string> */
    protected $static_resource_paths;

    /**
     * Initialize the configuration
     *
     * @param string $realm
     * @param array<string> $statics
     */
    public function __construct(ContainerInterface $container, $realm, $statics)
    {
        parent::__construct($container);
        $this->realm = $realm;
        $this->static_resource_paths = $statics;
    }

    /**
     * @param Request $request The request
     * @param RequestHandler $handler The handler
     * @return Response The response
     */
    public function process(Request $request, RequestHandler $handler): Response
    {
        $this->setRequester($request);
        try {
            // true if we have a response ready (= need to authenticate), false otherwise
            $response = $this->authBeforeDispatch($request);
            if ($response) {
                return $response;
            }
        } catch (\Exception $e) {
            $message = (string) ob_get_clean();
            $message .= "Done: " . $e->getMessage();
            $responder = new ResponseUtil(null);
            return $responder->error(500, $message);
        }
        // $this->request is updated in is_authenticated()
        $request = $this->requester->value();
        $this->setCurrentLanguage($request);
        return $handler->handle($request);
    }

    /**
     * Check if we need to authenticate before dispatching the request further
     * @param Request $request HTTP request
     * @return bool|Response true if we have a response ready (= need to authenticate), false otherwise
     */
    public function authBeforeDispatch(Request $request)
    {
        $settings = $this->settings();
        $mustLogin = (int) $settings->must_login;
        $resource = $this->requester->getPathInfo();
        $this->log()->debug('login resource: ' . $resource);

        if ($mustLogin === 1 && $this->is_static_resource($resource)) {
            return false;
        }

        [$routeName, $callable] = $this->requester->getRouteInfo();
        $actionClass = (is_array($callable) && is_string($callable[0] ?? null) && method_exists($callable[0], 'getLoginPolicy'))
            ? $callable[0]
            : DefaultActions::class;

        $policy = $actionClass::getLoginPolicy($routeName, $mustLogin, $request);

        switch ($policy) {
            case DefaultActions::LOGIN_ALLOW:
                return false;
            case DefaultActions::LOGIN_INIT:
                $this->is_authenticated($request);
                return false;
            case DefaultActions::LOGIN_BASIC:
                if (!$this->is_authenticated($request)) {
                    $this->log()->debug('login: unauthorized request');
                    return $this->makeAuthenticate();
                }
                return false;
            case DefaultActions::LOGIN_REDIRECT:
            default:
                if (!$this->is_authenticated($request)) {
                    return $this->makeRedirectLogin();
                }
                return false;
        }
    }

    /**
     * Summary of makeAuthenticate
     * @return Response
     */
    protected function makeAuthenticate()
    {
        $responder = new ResponseUtil(null);
        return $responder->authenticate($this->realm);
    }

    /**
     * Summary of makeRedirectLogin
     * @return Response
     */
    protected function makeRedirectLogin()
    {
        $this->log()->debug('login: redirecting to login');
        $responder = new ResponseUtil(null);
        return $responder->redirect($this->requester->getRootUrl() . '/login/');
    }

    /**
     * Static resources must not be protected. Return true if the requested resource
     * belongs to a static resource path, else false.
     * @return bool
     */
    protected function is_static_resource($resource)
    {
        $path_parts = preg_split('/\//', $resource);
        if (!empty($path_parts[1])) {
            // @internal static file resources should be handled by the web server, not by Slim
            foreach ($this->static_resource_paths as $static_resource_path) {
                if (strcasecmp($static_resource_path, $path_parts[1]) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Get the authentication provider for the current request.
     * @return AuthProviderInterface
     */
    protected function getAuthProvider(): AuthProviderInterface
    {
        return $this->container(AuthProviderInterface::class)
            ?? new AuthProvider($this->container(AuthServicesInterface::class), $this->bbs()->getDataDb(), $this->log());
    }

    /**
     * Check if the request is authenticated by a user. A request must either contain session data from
     * a previous login or contain a HTTP Basic authentication info, which is then used to
     * perform a login against the users table in the database.
     * @param Request $request HTTP request
     * @return bool true if authenticated else false
     */
    public function is_authenticated(Request $request)
    {
        if ($this->requester->isAuthenticated()) {
            return true;
        }
        $request = $this->getAuthProvider()->authenticate($request, $this->requester->getBasePath());
        $this->requester->value($request);
        return $this->requester->isAuthenticated();
    }

    /**
     * Set current language and load L10n messages
     * @param Request $request HTTP request
     * @return void
     */
    protected function setCurrentLanguage($request)
    {
        $settings = $this->settings();
        # Find the user language, either one of the allowed languages or
        # English as a fallback.
        $settings['lang'] = InputUtil::getUserLang($request);
        $settings['l10n'] = new L10n($settings['lang']);
        $this->setSettings($settings);
    }
}
