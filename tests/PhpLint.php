<?php

declare(strict_types=1);

namespace Tests;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

final class PhpLint
{
    public static function run(): void
    {
        $files = Finder::create()
            ->files()
            ->name('*.php')
            ->in(['app', 'bootstrap', 'config', 'database', 'routes', 'tests'])
            ->exclude('cache');

        $command = [PHP_BINARY, '-l', 'artisan', 'public/index.php'];

        foreach ($files as $file) {
            $command[] = $file->getPathname();
        }

        (new Process($command))->setTimeout(null)->mustRun(
            static function (string $type, string $output): void {
                echo $output;
            },
        );
    }
}
