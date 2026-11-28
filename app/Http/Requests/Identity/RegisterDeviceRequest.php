<?php

namespace App\Http\Requests\Identity;

use App\Enums\I18n\Locale;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the app says about itself when it registers (design 11). A Flutter
 * app runs on Android or iOS only, like the database check.
 */
class RegisterDeviceRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $platforms = $this->input('client_type') === 'flutter' ? ['android', 'ios'] : ['web', 'android', 'ios', 'desktop'];

        return [
            'client_type' => ['required', Rule::in(['browser', 'pwa', 'flutter'])],
            'platform' => ['required', Rule::in($platforms)],
            'device_name' => ['nullable', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'locale' => ['nullable', Rule::enum(Locale::class)],
        ];
    }
}
