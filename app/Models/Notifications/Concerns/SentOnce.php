<?php

namespace App\Models\Notifications\Concerns;

/**
 * A notification that is tried until it is sent, and then not again.
 */
trait SentOnce
{
    /**
     * Moves it to sending; false when it was sent or cancelled before.
     */
    public function startSending(): bool
    {
        if (in_array($this->status, ['sent', 'delivered', 'cancelled'], true)) {
            return false;
        }
        if ($this->status === 'failed') {
            $this->transitionTo('queued');
        }
        // One left at sending was cut off: it may go again.
        if ($this->status !== 'sending') {
            $this->transitionTo('sending');
        }

        return true;
    }
}
