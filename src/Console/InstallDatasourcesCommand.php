<?php

namespace ESolution\DataSources\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use ESolution\DataSources\Support\AppRuntimeVariableRegistryStub;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class InstallDatasourcesCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'datasources:install {--force : Overwrite already published files}';

    protected $description = 'Publish the data sources config, create the app runtime variable registry and print the next setup steps.';

    public function __construct(
        protected AppRuntimeVariableRegistryStub $stub
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->publishTags(['datasources-config']);

        // The registry is app code once created: never overwritten, not even with --force.
        $targetPath = app_path('Runtime/AppRuntimeVariableRegistry.php');
        if (File::exists($targetPath)) {
            $this->components->warn('AppRuntimeVariableRegistry already exists, skipping generation.');
        } else {
            File::ensureDirectoryExists(dirname($targetPath));
            if (File::put($targetPath, $this->stub->contents()) === false) {
                $this->components->error('Unable to create AppRuntimeVariableRegistry.');

                return self::FAILURE;
            }
            $this->components->info("Created {$targetPath}");
        }

        $this->permissionsHint('datasources');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Set LARAVEL_FORM_BUILDER_QUERY_CONNECTION to a connection whose DB user has SELECT-only grants (raw SQL data sources)',
        ]);

        return self::SUCCESS;
    }
}
