<?php

/**
 * BicBucStriim
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

namespace BicBucStriim\Actions;

use BicBucStriim\Utilities\RequestUtil;
use BicBucStriim\Utilities\ResponseUtil;
use BicBucStriim\Framework\ContainerAdapter;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/*********************************************************************
 * Default actions
 ********************************************************************/
class DefaultActions implements \BicBucStriim\Traits\AppInterface
{
    use \BicBucStriim\Traits\AppTrait;

    public const PREFIX = null;

    /**
     * Roles required to access the action methods of this class.
     *
     * An empty array means the routes are available to everyone, while
     * e.g. ['admin'] restricts them to admin users. This is used for
     * framework-agnostic role checks as well as for the framework-specific
     * group middleware applied by RouteUtil::addActionRoutes().
     *
     * @var array<int, string>
     */
    public const ROLES = [];

    public const LOGIN_ALLOW = 'allow';
    public const LOGIN_INIT = 'init';
    public const LOGIN_REDIRECT = 'redirect';
    public const LOGIN_BASIC = 'basic';

    /** @var RequestUtil|null */
    protected $requester = null;
    /** @var ResponseUtil|null */
    protected $responder = null;

    /** @var string|null */
    protected $templatesDir = null;

    /**
     * Whether the group middleware ($gatekeeper) should be applied to all
     * routes of this action class. Defaults to true for classes requiring
     * admin access (see ROLES), but may be overridden.
     *
     * This is framework-agnostic policy used by the framework-specific routers
     * (e.g. RouteUtil::addActionRoutes()) to decide whether to wrap the whole
     * group of routes in the gatekeeper middleware.
     *
     * @return bool
     */
    public static function usesGroupGatekeeper(): bool
    {
        return in_array('admin', static::ROLES, true);
    }

    /**
     * Determine the login policy for a route of this action class.
     *
     * Returns one of the LOGIN_* constants telling LoginMiddleware how to
     * handle authentication for the matched route and current must_login
     * setting.
     *
     * @param ?string $routeName
     * @param int $mustLogin
     * @param ?Request $request
     * @return string
     */
    public static function getLoginPolicy(?string $routeName, int $mustLogin, ?Request $request = null): string
    {
        if ($mustLogin == 1) {
            if ($request !== null && $request->getMethod() !== 'GET' && $request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest') {
                return self::LOGIN_BASIC;
            }
            return self::LOGIN_REDIRECT;
        }
        return self::LOGIN_ALLOW;
    }

    /**
     * Get extra routes to be registered at the application root (i.e. *not*
     * under the class' URL prefix), beyond those in getRoutes(). For example
     * the API CORS preflight route.
     *
     * The returned value uses the same tuple format as getRoutes():
     * name => method(s), path, ...middleware(s), callable.
     *
     * @param self|class-string $self
     * @return array<mixed> list of [method(s), path, ...middleware(s), callable] for each extra route
     */
    public static function getExtraRoutes($self)
    {
        return [];
    }

    /**
     * Get routes for default actions
     * @param self|class-string $self
     * @return array<mixed> list of [method(s), path, ...middleware(s), callable] for each action
     */
    public static function getRoutes($self)
    {
        return [
            // name => method(s), path, ...middleware(s), callable
            'hello' => ['GET', '/', [$self, 'hello']],
            'hello-name' => ['GET', '/{name}', [$self, 'hello']],
        ];
    }

    /**
     * This will be instantiated by callable route resolver with dependency injection
     */
    public function __construct(ContainerInterface $container)
    {
        // Ensure the container is always our adapter, which provides the non-standard set() method.
        // This makes the Action class self-sufficient and independent of how it was instantiated.
        if (!method_exists($container, 'set')) {
            $container = new ContainerAdapter($container);
        }
        $this->container = $container;
    }

    /**
     * Initialize actions with ActionsWrapperStrategy
     * @param ?Request $request
     * @param ?Response $response
     * @return void
     */
    public function initialize($request, $response)
    {
        $this->requester = new RequestUtil($request, $this->settings());
        // Slim\App contains responseFactory as mandatory first param in constructor
        $response ??= $this->getResponseFactory()->createResponse();
        //$response ??= new \Slim\Psr7\Response();
        $this->responder = new ResponseUtil($response);
    }

    /**
     * Hello function (example)
     * @param ?string $name
     * @return Response
     */
    public function hello($name = null)
    {
        return $this->helloResponse($name);
    }

    /**
     * Hello function (example) - new-style = returning response
     * @param ?string $name
     * @return Response
     */
    public function helloResponse($name = null)
    {
        $name ??= 'world';
        $answer = 'Hello, ' . $name . '!';
        return $this->responder->respond($answer, 'text/plain');
    }

    /**
     * Get filter based on user languages and tags
     * @return \BicBucStriim\Calibre\CalibreFilter
     */
    public function getFilter()
    {
        $lang = null;
        $tag = null;
        if ($this->requester->isAuthenticated()) {
            $user = $this->requester->getAuth()->getUserData();
            $this->log()->debug('getFilter: ' . var_export($user, true));
            if (!empty($user['languages'])) {
                $lang = $this->calibre()->getLanguageId($user['languages']);
            }
            if (!empty($user['tags'])) {
                $tag = $this->calibre()->getTagId($user['tags']);
            }
            $this->log()->debug('getFilter: Using language ' . $lang . ', tag ' . $tag);
        }
        return new \BicBucStriim\Calibre\CalibreFilter($lang, $tag);
    }

    /**
     * Create json response for template data (if hasapi with Accept header)
     * @param  array  $data     Associative array of data made available to the view
     * @param  ?int    $status   The HTTP response status code to use (optional)
     * @return Response
     */
    public function renderJson($data = [], $status = null)
    {
        if (array_key_exists('page', $data) && is_array($data['page'])) {
            unset($data['page']['glob']);
            unset($data['page']['admin']);
        }
        if (array_key_exists('users', $data) && is_array($data['users'])) {
            foreach (array_keys($data['users']) as $id) {
                unset($data['users'][$id]['email']);
                unset($data['users'][$id]['password']);
            }
        }
        // Add Allow-Origin + Allow-Credentials to response for non-preflighted requests
        $origin = $this->requester->getCorsOrigin();
        return $this->responder->json($data, $origin);
    }

    /**
     * Render a template (or json response if hasapi with Accept header)
     * @param  string $template The name of the template passed into the view's render() method
     * @param  array  $data     Associative array of data made available to the view
     * @param  ?int    $status   The HTTP response status code to use (optional)
     * @return Response
     */
    public function render($template, $data = [], $status = null)
    {
        if ($this->requester->isJsonApi()) {
            return $this->renderJson($data, $status);
        }
        // Initialize renderer if needed
        $this->setTemplatesDir();
        try {
            // Get the renderer via the AppTrait method
            $content = $this->renderer()->render($template, $data);
        } catch (\Exception $e) {
            return $this->responder->error(500, $e->getMessage());
        }
        return $this->responder->html($content);
    }

    /**
     * Set custom templates directory + add link functions (once)
     * @return void
     */
    public function setTemplatesDir()
    {
        if ($this->templatesDir === null) {
            // Get custom templates directory (if any)
            $settings = $this->settings();
            $this->templatesDir = $settings->templates_dir ?? '';
            // Use default-style links (v1)
            $linkVersion = 1;
            if (!empty($this->templatesDir)) {
                $path = realpath($this->templatesDir);
                if ($path) {
                    // Use the new AppTrait method to get the renderer
                    $this->renderer()->prependPath($path);
                    // Use tailwind-style links (v2)
                    if (str_contains($path, 'tailwind')) {
                        $linkVersion = 2;
                    }
                }
            }
            // Add link functions to renderer
            $generator = $this->getLinkGenerator();
            $generator->addFunctions($this->renderer(), $linkVersion);
            // Set dir for bbs db and thumbnails (relative to root)
            $generator->setDataUri($this->thumbs()->dataUri);
        }
    }

    /**
     * 400 Bad parameter response for invalid parameters
     * @return Response
     */
    public function badParameter()
    {
        return $this->responder->error(400, "Bad parameter");
    }

    /**
     * Utility function to fill the page array
     */
    public function buildPage($messageId = '', $menu = 0, $level = 0)
    {
        $settings = $this->settings();

        $subtitle = $this->getMessageString($messageId);
        if ($subtitle == '') {
            $title = $settings->display_app_name;
        } else {
            $title = $settings->display_app_name . $settings['sep'] . $subtitle;
        }
        $templatesDirName = '';
        if (!empty($settings->templates_dir)) {
            $templatesDirName = basename($settings->templates_dir);
        }
        $root = $this->requester->getRootUrl();
        $auth = $this->requester->isAuthenticated();
        if ($settings->must_login == 1) {
            $adm = $this->requester->isAdmin();
        } else {
            $adm = true;
        }    # the admin button should be always visible if no login is required
        $page = ['title' => $title,
            'rot' => $root,
            'h1' => $subtitle,
            'version' => $settings['version'],
            'custom' => $templatesDirName,
            'glob' => $settings,
            'menu' => $menu,
            'level' => $level,
            'auth' => $auth,
            'admin' => $adm];
        return $page;
    }

    /**
     * Return a localized message string for $id.
     *
     * If there is no defined message for $id in the current language the function
     * looks for an alterantive in English. If that also fails an error message
     * is returned.
     *
     * @param  string $id message id
     * @return string     localized message string
     */
    public function getMessageString($id)
    {
        $settings = $this->settings();
        $msg = $settings['l10n']->message($id);
        return $msg;
    }

    /**
     * Set flash message for next request
     * @param  string   $key
     * @param  mixed    $value
     * @return void
     */
    public function setFlash($key, $value)
    {
        $session = $this->requester->getSession();
        if (empty($session)) {
            return;
        }
        $session->getLocalSegment()->setFlash($key, $value);
    }

    /**
     * Get flash from previous request
     * @param  string   $key
     * @return mixed
     */
    public function getFlash($key)
    {
        $session = $this->requester->getSession();
        if (empty($session)) {
            return null;
        }
        return $session->getLocalSegment()->getFlash($key);
    }
}
