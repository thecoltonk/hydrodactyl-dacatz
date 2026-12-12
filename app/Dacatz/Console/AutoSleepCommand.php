<?php

namespace Pterodactyl\Dacatz\Console;

use Illuminate\Console\Command;
use Pterodactyl\Dacatz\Sleep\SleepMonitor;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

class AutoSleepCommand extends Command
{
    protected $signature = 'dacatz:auto-sleep';

    protected $description = 'Stop servers that have had nobody online for their auto-sleep time.';

    public function handle(ExtensionManager $extensions, SleepMonitor $monitor): int
    {
        if ($extensions->enabled(Feature::AUTO_SLEEP)) {
            $monitor->run();
        }

        return self::SUCCESS;
    }
}
