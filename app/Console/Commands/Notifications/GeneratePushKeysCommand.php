<?php

namespace App\Console\Commands\Notifications;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

#[Signature('push:keys')]
#[Description('Make the keys push messages are signed with, to copy into .env')]
final class GeneratePushKeysCommand extends Command
{
    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line("VAPID_PUBLIC_KEY={$keys['publicKey']}");
        $this->line("VAPID_PRIVATE_KEY={$keys['privateKey']}");
        if (config('push.public_key')) {
            $this->components->warn('This installation has keys. With new ones every user has to switch notices on again.');
        }

        return self::SUCCESS;
    }
}
