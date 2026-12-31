<?php

namespace App\Http\Requests\Notifications;

use App\Services\Notifications\PushGateway;
use App\Services\Notifications\PushSubscription;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A subscription as the browser gives it (PushSubscription.toJSON()).
 */
class SubscribeDeviceRequest extends FormRequest
{
    /** What comes before a P-256 point in a public key file (SubjectPublicKeyInfo). */
    private const string P256_HEADER = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'endpoint' => ['bail', 'required', 'string', 'max:2000', function (string $attribute, string $value, Closure $fail): void {
                if (! PushGateway::serves($value)) {
                    $fail(__('notifications.push_service_unknown'));
                }
            }],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['bail', 'required', 'string', 'max:200', function (string $attribute, string $value, Closure $fail): void {
                $point = self::decoded($value);
                $pem = "-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin(self::P256_HEADER).$point)."\n-----END PUBLIC KEY-----";
                if (strlen($point) !== 65 || openssl_pkey_get_public($pem) === false) {
                    $fail(__('notifications.push_key_bad'));
                }
            }],
            'keys.auth' => ['bail', 'required', 'string', 'max:100', function (string $attribute, string $value, Closure $fail): void {
                if (strlen(self::decoded($value)) !== 16) {
                    $fail(__('notifications.push_key_bad'));
                }
            }],
        ];
    }

    public function subscription(): PushSubscription
    {
        return new PushSubscription($this->string('endpoint')->value(), $this->string('keys.p256dh')->value(), $this->string('keys.auth')->value());
    }

    private static function decoded(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
