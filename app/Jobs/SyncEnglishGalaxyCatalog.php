<?php

namespace App\Jobs;

use App\EnglishGalaxy\ProfileSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncEnglishGalaxyCatalog implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $userId, public readonly string $run) {}

    public function handle(ProfileSync $profile): void
    {
        $profile->run($this->userId, $this->run);
    }
}
