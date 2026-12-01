<?php

namespace BicBucStriim\Session;

use Aura\Session_Interface\SessionInterface as AuraSessionInterface;
use Aura\Session\Session as AuraSession;
use Aura\Auth\Auth as AuraAuth;

/**
 *
 * Session that integrates Aura Auth and Session.
 *
 */
class Session extends AuraSession implements AuraSessionInterface, SessionInterface
{
    /**
     * Returns the value of a key in the session cookies instead of auth segment - $_COOKIE[$key]
     * @param string $key The key in the session cookies.
     * @param mixed $alt An alternative value to return if the key is not set.
     * @return mixed
     */
    public function getCookie(string $key, mixed $alt = null): mixed
    {
        return $this->cookies[$key] ?? $alt;
    }

    /**
     * Sets the value of a key in the session cookies instead of auth segment - $_COOKIE[$key] = $val
     * @param string $key The key to set.
     * @param mixed $val The value to set it to.
     * @return void
     */
    public function setCookie(string $key, mixed $val): void
    {
        $this->cookies[$key] = $val;
    }

    /**
     * Gets the flash value for a key in the *current* request.
     * @param string $key The key for the flash value.
     * @param mixed $alt An alternative value to return if the key is not set.
     * @return mixed The flash value itself.
     */
    public function getFlash(string $key, mixed $alt = null): mixed
    {
        return $this->getLocalSegment()->getFlash($key);
    }

    /**
     * Sets a flash value for the *next* request.
     * @param string $key The key for the flash value.
     * @param mixed $val The flash value itself.
     * @return void
     */
    public function setFlash(string $key, mixed $val): void
    {
        $this->getLocalSegment()->setFlash($key, $val);
    }

    /**
     * Get local session segment
     * @return \Aura\Session\Segment
     */
    public function getLocalSegment()
    {
        return $this->getSegment(self::class);
    }

    /**
     * Get the session segment used by Aura\Auth
     * @see \Aura\Auth\AuthFactory
     * @see \Aura\Auth\Session\Segment
     * @return \Aura\Session\Segment
     */
    public function getAuthSegment()
    {
        return $this->getSegment(AuraAuth::class);
    }
}
