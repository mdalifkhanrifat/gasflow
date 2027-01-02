<?php

namespace App\Services\Licensing;

use App\Enums\Licensing\LicenseStatus;
use Carbon\CarbonImmutable;

/**
 * The evaluated license of this installation (design 09 §8), shared by the
 * HTTP gate, the queue workers and the scheduler.
 *
 * The result is kept in this process for a minute, so a long-running worker
 * notices an expiry or a renewed license file without reading the file for
 * every job. It is deliberately not put in the shared cache: whoever could
 * write to Redis could otherwise mark the installation as licensed.
 */
final class LicenseState
{
    public const int RECHECK_SECONDS = 60;

    private ?LicenseCheck $check = null;

    private ?CarbonImmutable $checkedAt = null;

    public function __construct(
        private readonly LicenseVerifier $verifier,
        private readonly string $licenseFile,
        private readonly ?string $site = null,
    ) {}

    public function check(): LicenseCheck
    {
        $now = CarbonImmutable::now();

        if ($this->check === null || $this->checkedAt === null || $this->isStale($now)) {
            $this->check = $this->evaluate($now);
            $this->checkedAt = $now;
        }

        return $this->check;
    }

    public function status(): LicenseStatus
    {
        return $this->check()->status;
    }

    /**
     * Active or in grace: the installation may write, run jobs and scheduled tasks.
     */
    public function allowsOperation(): bool
    {
        return $this->status()->allowsOperation();
    }

    /**
     * What a license document would mean here: the signature, the dates, and
     * that it names the domain of this installation (APP_URL).
     */
    public function examine(string $document, ?CarbonImmutable $now = null): LicenseCheck
    {
        $check = $this->verifier->verify($document, $now ?? CarbonImmutable::now());

        return $check->license === null || $this->isForThisSite($check->license)
            ? $check
            : new LicenseCheck(LicenseStatus::Invalid, 'The license is for another domain.', $check->license);
    }

    public function isForThisSite(License $license): bool
    {
        return $this->site === null || in_array($this->site, array_map(mb_strtolower(...), $license->domains), true);
    }

    /**
     * The day the installation stops when the license has less than a month
     * left, grace included after its last day; null otherwise.
     */
    public function endsSoon(): ?string
    {
        $license = $this->check()->license;

        return $license !== null && $license->validUntil->lessThan(CarbonImmutable::now()->addDays(30))
            ? $license->validUntil->addDays($license->offlineGraceDays)->toDateString() : null;
    }

    /** The domain of this installation; null when it is not checked. */
    public function site(): ?string
    {
        return $this->site;
    }

    public function file(): string
    {
        return $this->licenseFile;
    }

    /** The next check reads the file again. */
    public function forget(): void
    {
        $this->check = null;
    }

    private function isStale(CarbonImmutable $now): bool
    {
        // A clock set back also counts as stale, so an old result never sticks.
        return $now->lessThan($this->checkedAt)
            || $now->greaterThanOrEqualTo($this->checkedAt?->addSeconds(self::RECHECK_SECONDS));
    }

    private function evaluate(CarbonImmutable $now): LicenseCheck
    {
        if (! is_file($this->licenseFile)) {
            return LicenseCheck::invalid('No license is installed.');
        }

        $document = is_readable($this->licenseFile) ? file_get_contents($this->licenseFile) : false;

        if ($document === false) {
            return LicenseCheck::invalid('The license file cannot be read.');
        }

        return $this->examine($document, $now);
    }
}
