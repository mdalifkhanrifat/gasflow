<?php

namespace App\Console\Commands\Tenancy;

use App\Models\Tenancy\BuildingAccessGrant;
use Illuminate\Console\Command;

/**
 * Ends the access to buildings whose last day has passed, in every
 * organization, and with it the placements of the grantee's people (Phase
 * 10F). The scheduler runs it every hour.
 */
final class ExpireAccessGrantsCommand extends Command
{
    protected $signature = 'tenancy:expire-access-grants';

    protected $description = 'Expire the building access whose last day has passed';

    public function handle(): int
    {
        $expired = BuildingAccessGrant::expireEnded();
        $this->components->info("{$expired} building access grant(s) expired.");

        return self::SUCCESS;
    }
}
