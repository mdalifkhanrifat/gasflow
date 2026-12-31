<?php

namespace Tests\Support;

use App\Services\Notifications\PushGateway;
use App\Services\Notifications\PushSubscription;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;

/**
 * A push service that answers with the given statuses instead of the real
 * ones, and keeps the requests it got. Nothing leaves the machine.
 */
final class PushService
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    public static function answering(int ...$statuses): self
    {
        $service = new self;
        $keys = VAPID::createVapidKeys();
        config(['push.public_key' => $keys['publicKey'], 'push.private_key' => $keys['privateKey'], 'push.subject' => 'https://gasflow.test']);

        $stack = HandlerStack::create(new MockHandler(array_map(fn (int $status): Response => new Response($status), array_values($statuses))));
        $stack->push(Middleware::tap(function (RequestInterface $request) use ($service): void {
            $service->requests[] = $request;
        }));
        app()->instance(PushGateway::class, new PushGateway(new Client(['handler' => $stack, 'http_errors' => false])));

        return $service;
    }

    /** A subscription with working keys, as a browser would make it. */
    public static function subscription(string $endpoint = 'https://fcm.googleapis.com/fcm/send/phone-1'): PushSubscription
    {
        return new PushSubscription($endpoint, VAPID::createVapidKeys()['publicKey'], rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='));
    }

    /**
     * What the browser hands to the app for it.
     *
     * @return array{endpoint: string, keys: array{p256dh: string, auth: string}}
     */
    public static function body(PushSubscription $subscription): array
    {
        return ['endpoint' => $subscription->endpoint, 'keys' => ['p256dh' => $subscription->publicKey, 'auth' => $subscription->authToken]];
    }
}
