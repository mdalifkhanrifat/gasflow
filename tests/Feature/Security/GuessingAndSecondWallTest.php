<?php

/**
 * What the security review closed (Phase 11F, V7.88): guessing from one
 * address under many names, and the tables that had no second wall.
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

describe('guessing from one address', function () {
    it('stops after a number of tries, whatever email is named', function (string $path, int $allowed) {
        // Arrange
        foreach (range(1, $allowed) as $number) {
            $this->postJson("/api/v1/auth/{$path}", ['email' => "person{$number}@example.com", 'password' => 'wrong', 'token' => 'wrong'])->assertStatus($path === 'forgot-password' ? 200 : 422);
        }

        // Act
        $response = $this->postJson("/api/v1/auth/{$path}", ['email' => 'another@example.com', 'password' => 'wrong', 'token' => 'wrong']);

        // Assert
        $response->assertTooManyRequests();
    })->with(['sign-in' => ['login', 30], 'reset link' => ['forgot-password', 10], 'new password' => ['reset-password', 10]]);

    it('stops the guessing of the current password of a signed-in user', function () {
        // Arrange
        $this->actingAs(User::factory()->create());
        $guess = fn () => $this->putJson('/api/v1/auth/user/password', ['current_password' => 'wrong', 'password' => 'Another#2027', 'password_confirmation' => 'Another#2027']);
        foreach (range(1, 6) as $number) {
            $guess()->assertUnprocessable();
        }

        // Act
        $response = $guess();

        // Assert
        $response->assertTooManyRequests();
    });
});

describe('the second wall', function () {
    it('lets a member change no shared catalogue', function (string $table) {
        // Arrange
        setDatabaseContext(['user_id' => User::factory()->create()->id]);
        useAppRole();

        // Act
        $change = fn () => DB::table($table)->update(['is_active' => false]);

        // Assert
        expect($change)->toThrow(QueryException::class, 'platform.catalogue.manage');
    })->with(['setup_area_catalog', 'supported_locales']);

    it('lets the application write neither API tokens nor migrations', function (string $table) {
        // Arrange
        useAppRole();

        // Act
        $change = fn () => DB::table($table)->delete();

        // Assert
        expect($change)->toThrow(QueryException::class, 'permission denied');
    })->with(['personal_access_tokens', 'migrations']);
});
