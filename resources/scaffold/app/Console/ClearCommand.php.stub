<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\FeatureCatalog;
use Illuminate\Console\Command;
use RuntimeException;

final class ClearCommand extends Command
{
    protected $signature = 'platform:clear';

    protected $description = 'Remove the cached Platform feature catalog';

    public function handle(): int
    {
        $root = base_path();
        $target = FeatureCatalog::cachePath($root);
        FeatureCatalog::assertNoSymlink($target, $root);
        if (is_file($target) && ! unlink($target)) {
            throw new RuntimeException('Unable to clear platform cache safely.');
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($target, true);
        }
        FeatureCatalog::flushMemory();

        $this->components->info('Platform feature catalog cache cleared.');

        return self::SUCCESS;
    }
}
