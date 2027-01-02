<?php

namespace App\Console\Commands\Notifications;

use App\Actions\Notifications\TellCustomers;
use Illuminate\Console\Command;

/**
 * Reminds customers of every organization that switched it on about bills
 * that are due soon or overdue (Phase 10C-3). The scheduler runs it once a
 * day; running it again sends nothing twice.
 */
final class RemindCustomersCommand extends Command
{
    protected $signature = 'notifications:remind-customers';

    protected $description = 'Remind customers about bills that are due soon or overdue';

    public function handle(TellCustomers $tell): int
    {
        $this->components->info("{$tell->billsUnpaid()} reminder(s) queued.");

        return self::SUCCESS;
    }
}
