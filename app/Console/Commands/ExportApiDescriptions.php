<?php

namespace App\Console\Commands;

use App\Providers\ApiDocsServiceProvider;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Exports the generated API descriptions (docs/api/specs/<name>.json), one per
 * API registered in ApiDocsServiceProvider.
 *
 * Scramble reads the column types of the models from the database. To get the
 * same files on every machine and in CI, the export runs against a fresh
 * in-memory SQLite database with all migrations, never against the configured
 * database.
 */
class ExportApiDescriptions extends Command
{
    private const CONNECTION = 'api_docs';

    protected $signature = 'api-docs:export
        {--dir=docs/api/specs : Directory to write the OpenAPI documents to}';

    protected $description = 'Export the generated API descriptions (needs the dev dependency dedoc/scramble)';

    public function handle(): int
    {
        if (! class_exists(Scramble::class)) {
            $this->error('dedoc/scramble is not installed (dev dependency).');

            return self::FAILURE;
        }

        config([
            'database.connections.'.self::CONNECTION => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => self::CONNECTION,
        ]);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);

        $this->callSilently('migrate', ['--database' => self::CONNECTION, '--force' => true]);

        $dir = rtrim($this->option('dir'), '/');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        foreach (array_keys(ApiDocsServiceProvider::APIS) as $api) {
            $result = $this->call('scramble:export', [
                '--api' => $api,
                '--path' => "{$dir}/{$api}.json",
            ]);

            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        return self::SUCCESS;
    }
}
