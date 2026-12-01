<?php

namespace BicBucStriim\Session;

/**
 * Framework-agnostic session interface.
 */
interface SessionInterface
{
    /**
     * Returns the value of a key in the session cookies
     * @param string $key The key in the session cookies.
     * @param mixed $alt An alternative value to return if the key is not set.
     * @return mixed
     */
    public function getCookie(string $key, mixed $alt = null): mixed;

    /**
     * Sets the value of a key in the session cookies
     * @param string $key The key to set.
     * @param mixed $val The value to set it to.
     * @return void
     */
    public function setCookie(string $key, mixed $val): void;

    /**
     * Gets the flash value for a key in the *current* request.
     * @param string $key The key for the flash value.
     * @param mixed $alt An alternative value to return if the key is not set.
     * @return mixed The flash value itself.
     */
    public function getFlash(string $key, mixed $alt = null): mixed;

    /**
     * Sets a flash value for the *next* request.
     * @param string $key The key for the flash value.
     * @param mixed $val The flash value itself.
     * @return void
     */
    public function setFlash(string $key, mixed $val): void;
}
