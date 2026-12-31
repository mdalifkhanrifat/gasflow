<?php

namespace App\Services\Notifications;

use App\Enums\Notifications\PushOutcome;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Sends messages to phones through the push service of their browser,
 * encrypted for that browser and signed with the installation's keys
 * (config/push.php). Off without keys.
 */
final class PushGateway
{
    private ?WebPush $webPush = null;

    public function __construct(private readonly ?ClientInterface $client = null) {}

    public function isOn(): bool
    {
        return (bool) config('push.public_key') && (bool) config('push.private_key');
    }

    /** The key a browser subscribes with; null while push is off. */
    public function publicKey(): ?string
    {
        return $this->isOn() ? (string) config('push.public_key') : null;
    }

    /**
     * Whether an address is one of a known push service. The browser names
     * it and this server posts to it, so nothing else is accepted.
     */
    public static function serves(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || array_intersect_key($parts, ['port' => 1, 'user' => 1, 'pass' => 1]) !== []) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');

        return array_any(
            (array) config('push.hosts'),
            fn (string $known): bool => str_starts_with($known, '.') ? str_ends_with($host, $known) : $host === $known,
        );
    }

    /**
     * @param  string  $topic  a later message about the same takes the place of one not shown yet
     */
    public function send(PushSubscription $to, string $payload, string $topic): PushOutcome
    {
        if (! self::serves($to->endpoint)) {
            return PushOutcome::Refused;
        }
        $webPush = $this->webPush();

        try {
            $response = $webPush->sendOneNotification(
                new Subscription($to->endpoint, $to->publicKey, $to->authToken, ContentEncoding::aes128gcm),
                $payload,
                ['topic' => substr(hash('sha256', $topic), 0, 32)],
            )->getResponse();
        } catch (Throwable $exception) {
            report($exception);

            return PushOutcome::Refused;
        }

        return match (true) {
            $response === null, $response->getStatusCode() === 429, $response->getStatusCode() >= 500 => PushOutcome::Later,
            in_array($response->getStatusCode(), [404, 410], true) => PushOutcome::Gone,
            $response->getStatusCode() < 300 => PushOutcome::Accepted,
            default => PushOutcome::Refused,
        };
    }

    private function webPush(): WebPush
    {
        $factory = new HttpFactory;

        return $this->webPush ??= new WebPush(
            ['VAPID' => [
                'subject' => (string) config('push.subject'),
                'publicKey' => (string) config('push.public_key'),
                'privateKey' => (string) config('push.private_key'),
            ]],
            ['TTL' => (int) config('push.ttl')],
            $this->client ?? new Client(['timeout' => (int) config('push.timeout'), 'connect_timeout' => 5, 'allow_redirects' => false]),
            $factory,
            $factory,
        );
    }
}
