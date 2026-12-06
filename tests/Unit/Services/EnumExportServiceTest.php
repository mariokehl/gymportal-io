<?php

namespace Tests\Unit\Services;

use App\Services\Frontend\EnumExportService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EnumExportServiceTest extends TestCase
{
    /**
     * Guards against backend and frontend labels drifting apart: the checked-in
     * JSON files must match what the backend enums currently produce.
     */
    #[Test]
    public function generated_frontend_files_are_up_to_date(): void
    {
        $root = dirname(__DIR__, 3);

        foreach ((new EnumExportService)->files() as $path => $expected) {
            $this->assertFileExists($root.'/'.$path);
            $this->assertSame(
                $expected,
                file_get_contents($root.'/'.$path),
                "{$path} is out of date. Run `ddev artisan gpio:export-enums` and commit the result.",
            );
        }
    }
}
