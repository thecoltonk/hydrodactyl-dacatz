<?php

namespace Pterodactyl\Dacatz\Console;

use Illuminate\Console\Command;
use Pterodactyl\Dacatz\BoxGuard\BoxMonitor;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

class BoxMonitorCommand extends Command
{
    protected $signature = 'dacatz:box-monitor';

    protected $description = 'Sample node and server load and alert on Discord when a machine runs hot (box guard).';

    public function handle(ExtensionManager $extensions, BoxMonitor $monitor): int
    {
        if (!$extensions->enabled(Feature::BOX_GUARD)) {
            return self::SUCCESS;
        }

        foreach ($monitor->run() as $nodeId => $sample) {
            $this->line(sprintf(
                'node %d: %d running, CPU %s%%, RAM %s%%, steal %s%% (%s)',
                $nodeId,
                $sample['running'],
                $sample['cpu_percent'] ?? '?',
                $sample['ram_percent'] ?? '?',
                $sample['steal_percent'] ?? '?',
                $sample['source'],
            ));
        }

        return self::SUCCESS;
    }
}
