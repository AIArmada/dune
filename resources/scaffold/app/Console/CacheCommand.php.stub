<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\FeatureCatalog;
use Illuminate\Console\Command;
use RuntimeException;

final class CacheCommand extends Command
{
    protected $signature = 'platform:cache';

    protected $description = 'Validate and cache platform feature manifests and extension slots';

    public function handle(): int
    {
        $root = base_path();
        $catalog = FeatureCatalog::scan($root);
        $target = FeatureCatalog::cachePath($root);
        FeatureCatalog::assertNoSymlink($target, $root);
        $directory = dirname($target);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create platform cache directory.');
        }
        $temp = $target.'.'.bin2hex(random_bytes(16)).'.tmp';
        $payload = "<?php\n\nreturn ".var_export($catalog, true).";\n";
        try {
            if (file_put_contents($temp, $payload, LOCK_EX) !== strlen($payload) || ! rename($temp, $target)) {
                throw new RuntimeException('Unable to write platform cache.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($target, true);
        }
        FeatureCatalog::flushMemory();

        $this->components->info(sprintf(
            'Cached %d feature(s), %d owned resource(s), and %d extension slot(s).',
            count($catalog['features']),
            count($catalog['owners']),
            count($catalog['extensions']),
        ));

        return self::SUCCESS;
    }
}
