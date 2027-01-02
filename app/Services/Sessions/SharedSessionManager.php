<?php

namespace App\Services\Sessions;

use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use SessionHandlerInterface;

/** Gives every session driver the store that requests can share. */
class SharedSessionManager extends SessionManager
{
    /**
     * @param  SessionHandlerInterface  $handler
     */
    protected function buildSession($handler): Store
    {
        return $this->config->get('session.encrypt')
            ? parent::buildSession($handler)
            : new SharedSessionStore($this->config->get('session.cookie'), $handler, null, $this->config->get('session.serialization', 'php'));
    }
}
