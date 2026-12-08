<?php

/**
 * Each sign-in is an access session (design 04, RecordAccessSession): started
 * at sign-in with the device and place, tied to every later request of that
 * sign-in, last seen at most once a minute, ended at sign-out.
 */

use App\Actions\Identity\StartAccessSession;
use App\Models\User;
use App\Services\RequestContext\IpLocation;
use App\Services\RequestContext\IpLocator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

const SESSION_PASSWORD = 'correct horse battery staple';
const SESSION_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

beforeEach(function () {
    Carbon::setTestNow('2026-11-28 10:00:00');

    app()->instance(IpLocator::class, new class implements IpLocator
    {
        public function locate(string $ip): ?IpLocation
        {
            return $ip === '103.4.145.2' ? new IpLocation('BD', 'Dhaka') : null;
        }
    });

    Route::middleware('web')->group(function () {
        Route::get('/_test/session-context', fn () => [
            'session_id' => (string) DB::scalar("select current_setting('app.session_id', true)"),
        ]);
        Route::post('/_test/sign-in/{user}', function (int $user) {
            Auth::loginUsingId($user);

            return ['session_id' => (string) DB::scalar("select current_setting('app.session_id', true)")];
        });
        Route::post('/_test/sign-out', fn () => Auth::guard('web')->logout());
    });
});

/**
 * An active user with the test password, then the runtime role for the requests.
 *
 * @param  array<string, mixed>  $attributes
 */
function sessionUser(array $attributes = []): User
{
    $user = User::factory()->create(['email' => 'rahim@example.com', 'password' => SESSION_PASSWORD, ...$attributes]);
    useAppRole();

    return $user;
}

/**
 * Signs in through Fortify's JSON route from a laptop browser.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $extra
 */
function signInFromLaptop(array $headers = [], string $ip = '103.4.145.2', array $extra = []): void
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders(['User-Agent' => SESSION_BROWSER, ...$headers])
        ->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => SESSION_PASSWORD, ...$extra])
        ->assertOk();
}

/**
 * The access sessions of a user, read past row-level security.
 *
 * @return list<object>
 */
function accessSessionsOf(User $user): array
{
    DB::statement('reset role');

    return DB::table('access_sessions')->where('user_id', $user->id)->orderBy('id')->get()->all();
}

describe('signing in', function () {
    it('starts an access session with the device and the IP place', function () {
        // Arrange
        $user = sessionUser();

        // Act
        signInFromLaptop();

        // Assert
        $session = accessSessionsOf($user)[0];
        expect([$session->status, $session->login_method, $session->client_type, $session->device_kind])
            ->toBe(['active', 'password', 'browser', 'desktop'])
            ->and([$session->os_name, $session->browser_name, $session->user_agent])
            ->toBe(['Windows', 'Chrome', SESSION_BROWSER])
            ->and([$session->ip_address, $session->ip_city, $session->ip_country, $session->geo_source])
            ->toBe(['103.4.145.2', 'Dhaka', 'BD', 'ip'])
            ->and($session->ended_at)->toBeNull();
    });

    it('keeps a consented GPS fix with the moment it was taken', function () {
        // Arrange
        $user = sessionUser();

        // Act
        signInFromLaptop(['X-Geo' => '23.810331,90.412521,25']);

        // Assert
        $session = accessSessionsOf($user)[0];
        expect([(float) $session->geo_lat, (float) $session->geo_lon, (float) $session->geo_accuracy_m, $session->geo_source])
            ->toBe([23.810331, 90.412521, 25.0, 'gps'])
            ->and($session->geo_captured_at)->not->toBeNull()
            ->and(Carbon::parse($session->geo_captured_at)->equalTo(now()))->toBeTrue();
    });

    it('records the installed app as the client', function () {
        // Arrange
        $user = sessionUser();

        // Act
        signInFromLaptop(['X-Client' => 'pwa']);

        // Assert
        expect(accessSessionsOf($user)[0]->client_type)->toBe('pwa');
    });

    it('is written as the signing-in user, whatever the context says', function () {
        // Arrange
        $user = sessionUser();
        nextRequest();

        // Act
        $session = app(StartAccessSession::class)->handle($user, 'password', null, null);

        // Assert
        expect($session->user_id)->toBe($user->id);
    });

    it('records nothing for a refused sign-in', function () {
        // Arrange
        $user = sessionUser();

        // Act
        $this->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => 'wrong password']);

        // Assert
        expect(accessSessionsOf($user))->toBe([]);
    });

    it('records a sign-in from the remember-me cookie as a token sign-in', function () {
        // Arrange
        $user = sessionUser(['remember_token' => null]);
        $recaller = Auth::guard('web')->getRecallerName();
        $cookie = $this->withHeaders(['User-Agent' => SESSION_BROWSER])
            ->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => SESSION_PASSWORD, 'remember' => true])
            ->getCookie($recaller);
        $this->flushSession();
        Auth::forgetGuards();

        // Act
        $this->withCredentials()->withCookie($recaller, (string) $cookie?->getValue())
            ->getJson('/api/v1/auth/user/confirmed-password-status')
            ->assertOk();

        // Assert
        expect(array_column(accessSessionsOf($user), 'login_method'))->toBe(['password', 'token']);
    });
});

describe('signed-in requests', function () {
    it('run in the access session of their sign-in', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        nextRequest();

        // Act
        $context = $this->getJson('/_test/session-context')->json();

        // Assert
        expect($context['session_id'])->toBe((string) accessSessionsOf($user)[0]->id);
    });

    it('include the rest of the request that signs in', function () {
        // Arrange
        $user = sessionUser();

        // Act
        $context = $this->postJson("/_test/sign-in/{$user->id}")->json();

        // Assert
        expect($context['session_id'])->toBe((string) accessSessionsOf($user)[0]->id);
    });

    it('mark the session as seen once a minute has passed', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        $this->travel(61)->seconds();
        nextRequest();

        // Act
        $this->getJson('/_test/session-context');

        // Assert
        expect(Carbon::parse(accessSessionsOf($user)[0]->last_seen_at)->equalTo(now()))->toBeTrue();
    });

    it('leave the last seen time alone within that minute', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        $signedInAt = now();
        $this->travel(59)->seconds();
        nextRequest();

        // Act
        $this->getJson('/_test/session-context');

        // Assert
        expect(Carbon::parse(accessSessionsOf($user)[0]->last_seen_at)->equalTo($signedInAt))->toBeTrue();
    });

    it('wait another minute after marking the session as seen', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        $this->travel(61)->seconds();
        $this->getJson('/_test/session-context');
        $markedAt = now();
        $this->travel(30)->seconds();
        nextRequest();

        // Act
        $this->getJson('/_test/session-context');

        // Assert
        expect(Carbon::parse(accessSessionsOf($user)[0]->last_seen_at)->equalTo($markedAt))->toBeTrue();
    });
});

describe('a session that is no longer open (D65-5)', function () {
    it('signs its request out', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        DB::table('access_sessions')->where('user_id', $user->id)->update(['status' => 'revoked', 'ended_at' => now(), 'end_reason' => 'revoked']);
        nextRequest();

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        $response->assertUnauthorized();
    });

    it('leaves the next request without a session', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        DB::table('access_sessions')->where('user_id', $user->id)->update(['status' => 'revoked', 'ended_at' => now(), 'end_reason' => 'revoked']);
        nextRequest();
        $this->getJson('/api/v1/me');
        nextRequest();

        // Act
        $context = $this->getJson('/_test/session-context')->json();

        // Assert
        expect($context['session_id'])->toBe('');
    });

    it('signs out only its own device (D74)', function (string $status) {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();
        $token = DB::table('users')->where('id', $user->id)->value('remember_token');
        DB::table('access_sessions')->where('user_id', $user->id)
            ->update(['status' => $status, 'ended_at' => now(), 'end_reason' => $status]);
        nextRequest();

        // Act
        $this->getJson('/api/v1/me');

        // Assert: the remember-me token of the user's other devices is still valid
        DB::statement('RESET ROLE');
        expect($token)->not->toBeNull()
            ->and(DB::table('users')->where('id', $user->id)->value('remember_token'))->toBe($token);
    })->with(['expired', 'revoked']);

    it('keeps an open session signed in', function () {
        // Arrange
        sessionUser();
        signInFromLaptop();
        nextRequest();

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        $response->assertOk();
    });
});

describe('signing out', function () {
    it('ends the access session', function () {
        // Arrange
        $user = sessionUser();
        signInFromLaptop();

        // Act
        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        // Assert
        $session = accessSessionsOf($user)[0];
        expect([$session->status, $session->end_reason])->toBe(['ended', 'logout'])
            ->and($session->ended_at)->not->toBeNull()
            ->and(Carbon::parse($session->ended_at)->equalTo(now()))->toBeTrue();
    });

    it('leaves later requests without a session', function () {
        // Arrange
        sessionUser();
        signInFromLaptop();
        $this->postJson('/api/v1/auth/logout');
        nextRequest();

        // Act
        $context = $this->getJson('/_test/session-context')->json();

        // Assert
        expect($context['session_id'])->toBe('');
    });

    it('forgets the access session even when the browser session lives on', function () {
        // Arrange
        sessionUser();
        signInFromLaptop();
        $this->postJson('/_test/sign-out');
        nextRequest();

        // Act
        $context = $this->getJson('/_test/session-context')->json();

        // Assert
        expect($context['session_id'])->toBe('');
    });
});
