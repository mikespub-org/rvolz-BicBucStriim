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

use BicBucStriim\Session\AuthProvider;
use BicBucStriim\Utilities\InputUtil;
use BicBucStriim\Utilities\L10n;
use BicBucStriim\Utilities\ResponseUtil;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Routing\RouteContext;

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
        $resource = $this->requester->getPathInfo();
        $this->log()->debug('login resource: ' . $resource);
        // @todo as we know the route here, we could check roles for gatekeeper, or methods for isAuthenticated() etc.
        //$routeContext = RouteContext::fromRequest($request);
        if ($settings->must_login == 1) {
            if ($this->is_static_resource($resource)) {
                return false;
            }
            // we need to initialize $this->setAuth() here to identify the user
            if ($this->is_authenticated($request)) {
                return false;
            }
            if ($resource === '/login/') {
                // special case login page
                $this->log()->debug('login: login page authorized');
                return false;
            }
            // see opds-* routes in OpdsActions
            if (str_starts_with($resource, '/opds/')) {
                // for OPDS clients with basic authentication
                $this->log()->debug('login: unauthorized OPDS request');
                return $this->makeAuthenticate();
            }
            // see meta-* routes in MetadataActions
            if ($request->getMethod() != 'GET' && $this->requester->isXhr()) {
                $this->log()->debug('login: unauthorized XMLHttpRequest = Ajax request');
                return $this->makeAuthenticate();
            }
            // app->redirect not useable in middleware
            return $this->makeRedirectLogin();
        }
        if ($settings->must_login == 2) {
            // see main-book route in MainActions
            if (str_starts_with($resource, '/titles/') && preg_match('~^/titles/\d+/file/~', $resource)) {
                // we need to initialize $this->setAuth() if we want to check in MainActions
                $this->is_authenticated($request);
                // special case book page
                $this->log()->debug('login: file page authorized');
                return false;
            }
            // see main-kindle route in MainActions
            if (str_starts_with($resource, '/titles/') && preg_match('~^/titles/\d+/kindle/~', $resource)) {
                // we need to initialize $this->setAuth() if we want to check in MainActions
                $this->is_authenticated($request);
                // special case kindle page
                $this->log()->debug('login: kindle page authorized');
                return false;
            }
            // see main-book-v2 route in MainActions
            if (str_starts_with($resource, '/static/files/')) {
                // we need to initialize $this->setAuth() if we want to check in MainActions
                $this->is_authenticated($request);
                // special case book-v2 page
                $this->log()->debug('login: static files page authorized');
                return false;
            }
            // continue with rules below
        }
        // see main-access route in MainActions
        if (str_starts_with($resource, '/titles/') && preg_match('~^/titles/\d+/access/~', $resource)) {
            if (!$this->is_authenticated($request)) {
                // for OPDS clients with basic authentication
                $this->log()->debug('login: unauthorized access request');
                return $this->makeAuthenticate();
            }
            return false;
        }
        if ($resource === '/login/') {
            // we need to initialize $this->setAuth() if we want to login in MainActions
            $this->is_authenticated($request);
            // special case login page
            $this->log()->debug('login: login page authorized');
            return false;
        }
        if ($resource === '/logout/') {
            // we need to initialize $this->setAuth() if we want to logout in MainActions
            $this->is_authenticated($request);
            // special case logout page
            $this->log()->debug('login: logout page authorized');
            return false;
        }
        // see admin-* routes in AdminActions
        if (str_starts_with($resource, '/admin/')) {
            if (!$this->is_authenticated($request)) {
                return $this->makeRedirectLogin();
            }
            return false;
        }
        // see extra-* routes in ExtraActions
        if (str_starts_with($resource, '/extra/')) {
            if (!$this->is_authenticated($request)) {
                return $this->makeRedirectLogin();
            }
            return false;
        }
        // see main-author-v1 and main-author-v2 routes in MainActions
        if (str_starts_with($resource, '/authors/') && preg_match('~^/authors/\d+/~', $resource)) {
            // we need to initialize $this->setAuth() if we want to edit authors in MainActions
            $this->is_authenticated($request);
            // special case author details page
            $this->log()->debug('login: author details page authorized');
            return false;
        }
        // see main-serie-v1 and main-serie-v2 routes in MainActions
        if (str_starts_with($resource, '/series/') && preg_match('~^/series/\d+/~', $resource)) {
            // we need to initialize $this->setAuth() if we want to edit series in MainActions
            $this->is_authenticated($request);
            // special case series details page
            $this->log()->debug('login: series details page authorized');
            return false;
        }
        // see meta-* routes in MetadataActions
        if (str_starts_with($resource, '/metadata/')) {
            // we need to initialize $this->setAuth() if we want to edit authors or series in MetadataActions
            $this->is_authenticated($request);
            // special case edit metadata page
            $this->log()->debug('login: edit metadata page authorized');
            return false;
        }
        // we do not want/need to initialize $this->setAuth() here = anonymous user without session
        return false;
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
        if (!empty($path_parts)) {
            # Some OPDS clients like Aldiko don't send auth information for image resources so we have to handle them here
            # FIXME better solution for resources
            // see main-cover-v1 and main-thumbnail-v1 routes in MainActions
            if (sizeof($path_parts) == 5 && $path_parts[1] == 'titles' && ($path_parts[3] == 'cover' || $path_parts[3] == 'thumbnail')) {
                return true;
            }
            // see main-cover-v2 and main-thumbnail-v2 routes in MainActions
            if (sizeof($path_parts) == 5 && $path_parts[1] == 'static' && ($path_parts[2] == 'covers' || $path_parts[2] == 'titlethumbs')) {
                return true;
            }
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
     * @return AuthProvider
     */
    protected function getAuthProvider(): AuthProvider
    {
        return $this->container(AuthProvider::class)
            ?? new AuthProvider($this->getAuthService(), $this->bbs()->mydb, $this->log());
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
