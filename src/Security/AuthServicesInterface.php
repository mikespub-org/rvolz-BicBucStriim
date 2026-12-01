<?php

namespace BicBucStriim\Security;

/**
 * Framework-agnostic authentication services.
 */
interface AuthServicesInterface
{
    public function login(AuthInterface $auth, array $input): void;

    public function logout(AuthInterface $auth): void;

    public function resume(AuthInterface $auth): void;
}
