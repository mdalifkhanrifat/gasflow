<?php

/**
 * The API's own messages (sign-in, password reset, validation, emails) in the
 * session's language, Bangla by default (SetLocale), and emails in the
 * user's own language.
 */

use App\Models\User;
use Illuminate\Support\Facades\Notification;

/**
 * The keys of a language file, nested keys joined with dots; field names
 * ("attributes") only exist where they need translating.
 *
 * @return list<string>
 */
function translationKeys(string $locale, string $file): array
{
    $keys = [];
    $walk = function (array $lines, string $prefix) use (&$walk, &$keys): void {
        foreach ($lines as $key => $value) {
            is_array($value) ? $walk($value, "{$prefix}{$key}.") : $keys[] = "{$prefix}{$key}";
        }
    };
    $lines = require lang_path("{$locale}/{$file}.php");
    unset($lines['attributes']);
    $walk($lines, '');
    sort($keys);

    return $keys;
}

describe('server messages', function () {
    it('refuse a sign-in in Bangla by default', function () {
        // Arrange
        useAppRole();

        // Act
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'karim@example.com', 'password' => 'wrong password']);

        // Assert
        $response->assertJsonValidationErrors(['email' => 'ইমেইল বা পাসওয়ার্ড মেলেনি।']);
    });

    it('refuse a sign-in in English when the session chose English', function () {
        // Arrange
        useAppRole();
        $this->withSession(['locale' => 'en']);

        // Act
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'karim@example.com', 'password' => 'wrong password']);

        // Assert
        $response->assertJsonValidationErrors(['email' => 'These credentials do not match our records.']);
    });

    it('name the field in Bangla when it is missing', function () {
        // Arrange
        useAppRole();

        // Act
        $response = $this->postJson('/api/v1/auth/forgot-password', []);

        // Assert
        $response->assertJsonValidationErrors(['email' => 'ইমেইল দিতে হবে।']);
    });

    it('answer a reset link request in Bangla', function () {
        // Arrange
        Notification::fake();
        useAppRole();

        // Act
        $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'karim@example.com']);

        // Assert
        $response->assertExactJson(['message' => 'এই ইমেইলে কোনো অ্যাকাউন্ট থাকলে পাসওয়ার্ড রিসেটের লিংক পাঠানো হয়েছে।']);
    });

    it('have a Bangla line for every English line', function (string $file) {
        // Act
        $bangla = translationKeys('bn', $file);

        // Assert
        expect($bangla)->toBe(translationKeys('en', $file));
    })->with(['auth', 'pagination', 'passwords', 'tenancy', 'two_factor', 'validation']);
});

/**
 * Asks for a reset link for rahim@example.com and returns the subject of the
 * email that really went out (array mail transport).
 */
function resetEmailSubject(): string
{
    config(['mail.default' => 'array']);
    test()->postJson('/api/v1/auth/forgot-password', ['email' => 'rahim@example.com']);

    return (string) app('mailer')->getSymfonyTransport()->messages()->last()?->getOriginalMessage()->getSubject();
}

describe('emails', function () {
    it('go out in the user\'s own language', function () {
        // Arrange
        User::factory()->locale('en')->create(['email' => 'rahim@example.com']);
        useAppRole();

        // Act
        $subject = resetEmailSubject();

        // Assert
        expect($subject)->toBe('Reset your password');
    });

    it('go out in the language of the request for a user without one', function () {
        // Arrange
        User::factory()->create(['email' => 'rahim@example.com', 'locale' => null]);
        useAppRole();

        // Act
        $subject = resetEmailSubject();

        // Assert
        expect($subject)->toBe('আপনার পাসওয়ার্ড রিসেট করুন');
    });
});
