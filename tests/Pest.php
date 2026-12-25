<?php

declare(strict_types=1);

use AIArmada\Dune\Project;

function duneFixture(array $files, Closure $test): void
{
    $root = sys_get_temp_dir().'/dune-'.bin2hex(random_bytes(8));
    mkdir($root);
    try {
        foreach ($files as $path => $content) {
            $file = $root.'/'.$path;
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, $content);
        }
        $test(new Project($root));
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
}
