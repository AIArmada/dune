<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final class ComposerInstallation
{
    /**
     * @param  array<string, array{directory: string, manifest: string, package: ?string, application: bool}>  $coordinates
     * @param  array<string, array<string, array{constraint: string, candidates: list<string>, status: string}>>  $declared
     * @return array<string, array<string, mixed>>
     */
    public static function evidence(Project $project, array $coordinates, array $declared): array
    {
        $contexts = self::contexts($project, $coordinates);

        $result = [];
        foreach ($coordinates as $member => $coordinate) {
            $result[$member] = [];
            foreach ($contexts as $context => $installation) {
                $ownContext = $context === $member;
                $installedMember = $coordinate['package'] !== null && ($installation['packages'][$coordinate['package']]['member'] ?? null) === $member;
                if (! $ownContext && ! $installedMember) {
                    continue;
                }

                $dependencies = [];
                foreach ($declared[$member] as $name => $requirement) {
                    $matches = [];
                    foreach ($installation['packages'] as $package) {
                        if ($package['package'] === $name || isset($package['aliases'][$name])) {
                            $matches[] = $package;
                        }
                    }
                    $dependencies[$name] = [
                        'constraint' => $requirement['constraint'],
                        'status' => $installation['status'] !== 'installed-metadata' ? 'unknown' : ($matches === [] ? 'not-observed' : (count($matches) === 1 && $matches[0]['package'] === $name ? 'installed-direct' : 'installed-provider-candidates')),
                        'packages' => $matches,
                    ];
                }
                $result[$member][$context] = ['status' => $installation['status'], 'dependencies' => $dependencies];
            }
            ksort($result[$member], SORT_STRING);
        }

        return $result;
    }

    /**
     * @param  array<string, array{directory: string, manifest: string, package: ?string, application: bool}>  $coordinates
     * @return array<string, array{status: string, packages: array<string, array{package: string, version: string, member: ?string, status: string, aliases: array<string, array<string, string>>}>}>
     */
    public static function contexts(Project $project, array $coordinates): array
    {
        $contexts = [];
        foreach ($coordinates as $context => $coordinate) {
            $manifest = $project->manifest($coordinate['manifest']);
            $prefix = $context === '.' ? '' : $context.'/';
            $vendor = self::vendorDirectory($manifest);
            if ($vendor === null) {
                $contexts[$context] = ['status' => 'unsupported-vendor-directory', 'packages' => []];

                continue;
            }

            $file = $prefix.$vendor.'/composer/installed.json';
            if ($project->hasSymlink($file) || ! is_file($project->root.'/'.$file)) {
                $contexts[$context] = ['status' => 'installation-unavailable', 'packages' => []];

                continue;
            }

            $installed = $project->manifest($file);
            $records = $installed['packages'] ?? null;
            if (! is_array($records) || ! array_is_list($records)) {
                throw new RuntimeException('Invalid Composer 2 installation metadata: '.$file);
            }

            $packages = [];
            foreach ($records as $record) {
                if (! is_array($record) || ! is_string($record['name'] ?? null) || ! is_string($record['version'] ?? null) || isset($packages[$record['name']])) {
                    throw new RuntimeException('Invalid or duplicate installed package identity: '.$file);
                }

                $name = $record['name'];
                $path = $record['install-path'] ?? null;
                $local = null;
                $status = 'external-or-mirrored';
                if (is_string($path) && $path !== '') {
                    $absolute = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
                    $resolved = realpath($absolute ? $path : $project->root.'/'.dirname($file).'/'.$path);
                    if ($resolved === false) {
                        $status = 'missing-install-path';
                    } else {
                        $resolved = str_replace('\\', '/', $resolved);
                        foreach ($coordinates as $member => $candidate) {
                            if ($candidate['package'] === $name && $resolved === ($member === '.' ? $project->root : $project->root.'/'.$member)) {
                                $local = $member;
                                $status = 'local-source';

                                break;
                            }
                        }
                    }
                } else {
                    $status = 'no-install-path';
                }
                $aliases = [];
                foreach (['provide', 'replace'] as $kind) {
                    $values = $record[$kind] ?? [];
                    if (! is_array($values)) {
                        throw new RuntimeException('Invalid installed package aliases: '.$name);
                    }
                    foreach ($values as $alias => $constraint) {
                        if (! is_string($alias) || ! is_string($constraint)) {
                            throw new RuntimeException('Invalid installed package alias: '.$name);
                        }
                        $aliases[$alias][$kind] = $constraint;
                    }
                }
                ksort($aliases, SORT_STRING);
                $packages[$name] = ['package' => $name, 'version' => $record['version'], 'member' => $local, 'status' => $status, 'aliases' => $aliases];
            }
            ksort($packages, SORT_STRING);
            $contexts[$context] = ['status' => 'installed-metadata', 'packages' => $packages];
        }

        return $contexts;
    }

    /** @param array<string, mixed> $manifest */
    public static function vendorDirectory(array $manifest): ?string
    {
        $vendor = $manifest['config']['vendor-dir'] ?? 'vendor';
        if (! is_string($vendor) || $vendor === '' || preg_match('~[\\\\:*?\[\]\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~', $vendor) === 1 || str_starts_with($vendor, '/') || str_ends_with($vendor, '/') || str_contains($vendor, '//')) {
            return null;
        }

        return $vendor;
    }
}
