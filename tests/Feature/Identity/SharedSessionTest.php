<?php

/** Requests of one session at the same time keep each other's changes (Phase 11H). */

use App\Services\Sessions\SharedSessionStore;
use Illuminate\Session\ArraySessionHandler;

beforeEach(function () {
    $this->handler = new ArraySessionHandler(120);
    $this->request = function (?string $id = null): SharedSessionStore {
        $session = new SharedSessionStore('test', $this->handler, $id);
        $session->start();

        return $session;
    };
    $first = ($this->request)();
    $first->put(['locale' => 'bn', 'tenancy' => ['organization' => 1], 'old' => true]);
    $first->save();
    $this->id = $first->getId();
});

describe('two requests at the same time', function () {
    it('keep what the quick one chose when the slow one ends after it', function () {
        // Arrange
        $slow = ($this->request)($this->id);
        $quick = ($this->request)($this->id);
        $quick->put('locale', 'en');
        $quick->forget('old');
        $quick->save();
        $slow->put('seen', true);

        // Act
        $slow->save();

        // Assert
        expect(($this->request)($this->id)->all())->toMatchArray(['locale' => 'en', 'seen' => true, 'tenancy' => ['organization' => 1]])->not->toHaveKey('old');
    });

    it('do not bring back a session that was signed out', function () {
        // Arrange
        $slow = ($this->request)($this->id);
        ($this->request)($this->id)->invalidate();

        // Act
        $slow->save();

        // Assert
        expect($this->handler->read($this->id))->toBe('');
    });

    it('drop what a request removed itself', function () {
        // Arrange
        $session = ($this->request)($this->id);
        $session->forget('old');

        // Act
        $session->save();

        // Assert
        expect(($this->request)($this->id)->has('old'))->toBeFalse();
    });
});

it('is the session of the application', function () {
    // Arrange
    $manager = $this->app->make('session');

    // Act
    $store = $manager->driver();

    // Assert
    expect($store)->toBeInstanceOf(SharedSessionStore::class);
});
