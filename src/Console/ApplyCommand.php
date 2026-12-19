<?php

namespace KareliaLabs\ScheduledChanges\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use KareliaLabs\ScheduledChanges\Applier;

class ApplyCommand extends Command
{
    public const HEARTBEAT = 'karelia-scheduled-changes:last-run';

    protected $signature = 'scheduled-changes:apply';

    protected $description = 'Put scheduled entry changes live when their time has come';

    public function handle(): int
    {
        Cache::forever(self::HEARTBEAT, Carbon::now()->getTimestamp());

        $results = Applier::applyDue();

        foreach ($results as ['change' => $change, 'result' => $result]) {
            $this->line(match ($result) {
                'applied' => "Applied change {$change->id} to entry {$change->entry}.",
                'missing' => "Dropped change {$change->id}: entry {$change->entry} no longer exists.",
                default => "<error>Could not apply change {$change->id} to entry {$change->entry}: {$change->error}</error>",
            });
        }

        if (! $results) {
            $this->line('No scheduled changes are due.');
        }

        return collect($results)->contains('result', 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
