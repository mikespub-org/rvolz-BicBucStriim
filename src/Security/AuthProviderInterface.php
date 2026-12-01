<?php

namespace BicBucStriim\Security;

use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Framework-agnostic authentication provider.
 */
interface AuthProviderInterface
{
    /**
     * Authenticate the request via existing session cookie or HTTP/PHP Basic auth headers.
     * Attaches '_bbs_auth' and '_bbs_session' attributes to the returned request.
     *
     * @param Request $request HTTP request
     * @param string $basePath Base path for the session cookie
     * @return Request Updated request with '_bbs_auth' and '_bbs_session' attributes
     */
    public function authenticate(Request $request, string $basePath = ''): Request;
}
