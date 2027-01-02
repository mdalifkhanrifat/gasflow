<?php

namespace App\Services\Sessions;

use Illuminate\Session\Store;

/**
 * A session several requests of one page use at the same time. Laravel writes
 * back everything a request read, so a slow one undid the language or the
 * building chosen meanwhile. Here each request writes only what it changed
 * itself, over what the session holds by then.
 */
class SharedSessionStore extends Store
{
    /** @var array<string, mixed> as read at the start */
    private array $read = [];

    private ?string $readFrom = null;

    protected function loadSession()
    {
        parent::loadSession();

        $this->read = $this->readFromHandler();
        $this->readFrom = $this->getId();
    }

    public function save()
    {
        // A new session, or one under a new id (signing in and out), is all this request's own.
        if ($this->read !== [] && $this->readFrom === $this->getId()) {
            $now = $this->readFromHandler();
            if ($now === []) {
                // Ended meanwhile, by signing out: it stays ended.
                $this->started = false;

                return;
            }
            $changed = array_filter($this->attributes, fn (mixed $value, string $key): bool => ! array_key_exists($key, $this->read)
                || serialize($value) !== serialize($this->read[$key]), ARRAY_FILTER_USE_BOTH);
            $this->attributes = [...array_diff_key($now, array_diff_key($this->read, $this->attributes)), ...$changed];
            if (is_array($this->get('errors'))) {
                $this->marshalErrorBag();
            }
        }

        parent::save();
    }
}
