<?php

namespace App\Http\Requests\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Services\Notifications\SampleMessage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An organization's own text of a message to customers (organization.update).
 * It may use the placeholders of its event only: another would reach the
 * customer as it is written.
 */
class UpdateMessageTextRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('organization.update') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $email = $this->route('channel') === MessageChannel::Email;

        return [
            'subject' => [Rule::requiredIf($email), Rule::prohibitedIf(! $email), 'string', 'max:100', $this->knownPlaceholders(...)],
            'body' => ['required', 'string', $email ? 'max:1000' : 'max:300', $this->knownPlaceholders(...)],
        ];
    }

    private function knownPlaceholders(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var CustomerEvent $event */
        $event = $this->route('event');
        $left = str_replace(array_map(fn (string $name): string => '{'.$name.'}', array_keys(SampleMessage::values($event, 'en', ''))), '', (string) $value);
        if (preg_match('/\{[^{}]*\}?|\}/u', $left, $unknown) === 1) {
            $fail('notifications.unknown_placeholder')->translate(['placeholder' => $unknown[0]]);
        }
    }
}
