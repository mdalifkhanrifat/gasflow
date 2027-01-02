<?php

namespace App\Models;

use App\Actions\Identity\UseRecoveryCode;
use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A person who signs in: platform staff, vendor and building staff,
 * caretakers (design 02 §1, identity group). Lives in the lifecycle standard
 * as a master record: statuses active / invited / suspended / closed, soft
 * delete only, and the password, remember token and two-factor secrets never
 * reach the activity trail.
 * URLs and the API use public_id, never id.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string|null $locale preferred language (supported_locales), else the organization's
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $phone_verified_at
 * @property bool $mfa_enabled generated: the two-factor secret is confirmed
 * @property string|null $two_factor_secret encrypted TOTP secret (Fortify)
 * @property string|null $two_factor_recovery_codes encrypted JSON list of recovery codes (Fortify)
 * @property Carbon|null $two_factor_confirmed_at when the user confirmed the secret with a first code
 * @property Carbon|null $location_consent_at
 * @property string $status active / invited / suspended / closed (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property string $password
 * @property string|null $remember_token
 * @property int|null $created_by who created the account (an inviter, or the super admin for a first admin)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasLifecycle, HasPublicId, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * Emails are stored trimmed and in lower case: one account per address (D59).
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => mb_strtolower(trim($value)),
        );
    }

    /**
     * The id of the user with this email, whoever may see them: asked
     * through the sign-in lookup (an invitation names a person by email,
     * D64-1). Only the id, never the row.
     */
    public static function idForEmail(string $email): ?int
    {
        $id = DB::scalar('select auth_user_id_for_email(?)', [mb_strtolower(trim($email))]);

        return is_int($id) ? $id : null;
    }

    /**
     * Fortify's hook after a recovery code let the user in: the code is
     * removed, not replaced (D63).
     *
     * @param  string  $code
     */
    public function replaceRecoveryCode($code): void
    {
        app(UseRecoveryCode::class)->handle($this, $code);
    }

    /**
     * The forgotten password email goes out after the answer: the time it takes
     * would tell which emails have an account.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        defer(fn () => $this->notify(new ResetPassword($token)));
    }

    /**
     * Emails and notifications go out in the user's own language; without
     * one, in the language of the request that sends them.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * The codes of the user's active platform roles.
     *
     * @return list<string>
     */
    public function platformRoleCodes(): array
    {
        /** @var list<string> */
        return DB::table('platform_user_roles')
            ->join('roles', 'roles.id', '=', 'platform_user_roles.role_id')
            ->where('platform_user_roles.user_id', $this->id)
            ->where('platform_user_roles.is_active', true)->where('platform_user_roles.is_deleted', false)
            ->where('roles.is_active', true)->where('roles.is_deleted', false)
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->all();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'location_consent_at' => 'datetime',
            'mfa_enabled' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
