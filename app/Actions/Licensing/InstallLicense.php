<?php

namespace App\Actions\Licensing;

use App\Actions\Audit\RecordAuditEntry;
use App\Models\User;
use App\Services\Licensing\LicenseState;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Puts a license in the place of the one there. Only one that lets this
 * installation work is taken: signed by the owner, for its domain and not
 * over. The other processes notice within a minute (LicenseState).
 */
final readonly class InstallLicense
{
    public function __construct(private LicenseState $state, private RecordAuditEntry $audit) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, string $document, ?string $ipAddress, ?string $userAgent): void
    {
        $check = $this->state->examine($document);

        if (! $check->status->allowsOperation() || $check->license === null) {
            throw ValidationException::withMessages(['document' => match (true) {
                $check->license === null => __('license.not_ours'),
                ! $this->state->isForThisSite($check->license) => __('license.other_domain', ['domains' => implode(', ', $check->license->domains)]),
                default => __('license.not_valid_now', ['from' => $check->license->validFrom->toDateString(), 'until' => $check->license->validUntil->toDateString()]),
            }]);
        }

        $this->audit->handle(null, 'platform.license_install', 'user', $user->id, $ipAddress, $userAgent, $check->license->licenseNo);
        File::ensureDirectoryExists(dirname($this->state->file()));
        File::replace($this->state->file(), $document, 0640);
        $this->state->forget();
    }
}
