<?php

namespace BicBucStriim\Security;

/**
 * Framework-agnostic authentication tracker.
 */
interface AuthInterface
{
    /**
     *
     * Is the user authenticated?
     *
     * @return bool
     *
     */
    public function isValid(): bool;

    /**
     *
     * Gets the current authentication status.
     *
     * @return string
     *
     */
    public function getStatus(): string;

    /**
     *
     * Gets the current user name.
     *
     * @return ?string
     *
     */
    public function getUserName(): ?string;

    /**
     *
     * Gets the current user data.
     *
     * @return array
     *
     */
    public function getUserData(): array;
}
