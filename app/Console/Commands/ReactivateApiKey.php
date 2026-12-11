<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesApiKey;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('apikey:reactivate {--name= : The name of the key} {--tenant= : The tenant the key belongs to}')]
#[Description('Reactivate an API key')]
class ReactivateApiKey extends Command
{
    use ResolvesApiKey;

    public function handle(): int
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === null) {
            return self::FAILURE;
        }

        $apiKey->update(['is_active' => true]);
        $this->info("API key {$apiKey->name} has been reactivated.");

        return self::SUCCESS;
    }
}
