<?php

namespace BicBucStriim\Security;

class AuthFactory extends \Aura\Auth\AuthFactory
{
    /**
     *
     * Returns a new authentication tracker.
     *
     * @return Auth
     *
     */
    public function newInstance(): Auth
    {
        return new Auth($this->segment);
    }
}
