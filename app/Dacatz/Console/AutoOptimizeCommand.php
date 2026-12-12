<?php

namespace Pterodactyl\Dacatz\Console;

use Illuminate\Console\Command;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

class AutoOptimizeCommand extends Command
{
    protected $signature = 'dacatz:auto-optimize';

    protected $description = 'Optimize newly created or reinstalled Minecraft servers and watch their first boot.';

    public function handle(ExtensionManager $extensions, AutoOptimizer $optimizer): int
    {
        if ($extensions->enabled(Feature::AUTO_OPTIMIZE)) {
            $optimizer->tick();
        }

        return self::SUCCESS;
    }
}
