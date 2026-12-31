<?php

declare(strict_types=1);

namespace Compleno\Console;

use Compleno\Support\ReadsSwitches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'compleno:install')]
final class InstallCommand extends Command
{
    use ReadsSwitches;

    protected $signature = 'compleno:install {--force : Overwrite an existing config file}';

    protected $description = 'Publish the Compleno configuration and print the next steps.';

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        // vendor:publish leaves a file that is already there unless it is forced, and says so only
        // in its own output, which callSilently() swallows. The line printed below tells the two
        // outcomes apart, so a second run does not claim a publish that did not happen.
        $kept = ! $force && is_file($this->laravel->configPath('compleno.php'));

        $this->callSilently('vendor:publish', [
            '--tag' => 'compleno-config',
            '--force' => $force,
        ]);

        $this->components->info($this->translate($kept ? 'kept' : 'published'));
        $this->components->bulletList([
            $this->translate('steps.site_id'),
            $this->translate('steps.directive'),
            $this->translate('steps.csp'),
            $this->translate('steps.signature'),
        ]);

        return self::SUCCESS;
    }

    private function translate(string $key): string
    {
        // Lang::get(), not __(): the global is a laravel/framework Foundation helper,
        // and this package declares slim illuminate/* components. The facade lives in
        // illuminate/support, which is declared, and resolves the same translator.
        $line = Lang::get('compleno::messages.install.'.$key);

        return is_string($line) ? $line : $key;
    }
}
