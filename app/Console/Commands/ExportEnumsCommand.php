<?php

namespace App\Console\Commands;

use App\Services\Frontend\EnumExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ExportEnumsCommand extends Command
{
    protected $signature = 'gpio:export-enums';

    protected $description = 'Write backend enum labels to resources/js/generated for the frontend';

    public function handle(EnumExportService $exporter): int
    {
        foreach ($exporter->files() as $path => $contents) {
            File::ensureDirectoryExists(dirname(base_path($path)));
            File::put(base_path($path), $contents);

            $this->components->info("Wrote {$path}");
        }

        return self::SUCCESS;
    }
}
