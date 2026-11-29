<?php

namespace App\Services\Identity;

use Illuminate\Contracts\Session\Session;

/**
 * The access session a browser session belongs to, kept in the Laravel
 * session from sign-in to sign-out: its id, its user, its registered device
 * (if any), the organization it was last used in (if any), and when it was
 * last marked as seen (a Unix time), so most requests need no query.
 */
final readonly class TrackedAccessSession
{
    public const string SESSION_KEY = 'access_session';

    public function __construct(
        public int $id,
        public int $userId,
        public int $seenAt,
        public ?int $deviceId = null,
        public ?int $organizationId = null,
    ) {}

    public static function from(Session $session): ?self
    {
        $value = $session->get(self::SESSION_KEY);

        if (! is_array($value) || ! is_int($value['id'] ?? null) || ! is_int($value['user_id'] ?? null)
            || ! is_int($value['seen_at'] ?? null)) {
            return null;
        }

        $deviceId = $value['device_id'] ?? null;
        $organizationId = $value['organization_id'] ?? null;

        return new self(
            $value['id'],
            $value['user_id'],
            $value['seen_at'],
            is_int($deviceId) ? $deviceId : null,
            is_int($organizationId) ? $organizationId : null,
        );
    }

    public function keepIn(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'id' => $this->id, 'user_id' => $this->userId, 'seen_at' => $this->seenAt,
            'device_id' => $this->deviceId, 'organization_id' => $this->organizationId,
        ]);
    }

    public function seenAt(int $seenAt): self
    {
        return new self($this->id, $this->userId, $seenAt, $this->deviceId, $this->organizationId);
    }

    public function onDevice(int $deviceId): self
    {
        return new self($this->id, $this->userId, $this->seenAt, $deviceId, $this->organizationId);
    }

    public function inOrganization(?int $organizationId): self
    {
        return new self($this->id, $this->userId, $this->seenAt, $this->deviceId, $organizationId);
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
