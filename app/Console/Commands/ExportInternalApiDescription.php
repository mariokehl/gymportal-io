<?php

namespace App\Console\Commands;

use Dedoc\Scramble\Scramble;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Exports the internal API description (docs/api/specs/internal.json).
 *
 * Scramble reads the column types of the models from the database. To get the
 * same file on every machine and in CI, the export runs against a fresh
 * in-memory SQLite database with all migrations, never against the configured
 * database.
 */
class ExportInternalApiDescription extends Command
{
    private const CONNECTION = 'api_docs';

    protected $signature = 'api-docs:export
        {--path=docs/api/specs/internal.json : Where to write the OpenAPI document}';

    protected $description = 'Export the internal API description (needs the dev dependency dedoc/scramble)';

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

        return $this->call('scramble:export', [
            '--api' => 'internal',
            '--path' => $this->option('path'),
        ]);
    }
}
