<?php

declare(strict_types=1);

namespace AIArmada\Dune;

final class VerificationMap
{
    /** @return list<string> */
    public static function check(Project $project): array
    {
        if ($project->hasSymlink('verify/feature-map')) {
            return ['verify/feature-map [feature-map] Symlinked feature-map directory.'];
        }
        $files = array_values(array_filter(glob($project->root.'/verify/feature-map/*.md') ?: [], static fn (string $path): bool => strtolower(basename($path)) !== 'readme.md'));
        if ($files === []) {
            return ['verify/feature-map [feature-map] No feature maps found.'];
        }
        $errors = [];
        foreach ($files as $file) {
            $relative = substr($file, strlen($project->root) + 1);
            if ($project->hasSymlink($relative) || ! is_file($file)) {
                $errors[] = $relative.' [feature-map] Expected a regular feature-map file.';

                continue;
            }
            $contents = file_get_contents($file);
            if ($contents === false) {
                $errors[] = $relative.' [feature-map] Cannot read feature map.';

                continue;
            }
            array_push($errors, ...self::validate($contents, $relative));
        }

        return $errors;
    }

    /** @return list<string> */
    public static function validate(string $contents, string $path): array
    {
        $headings = [];
        $sections = [];
        $fence = '';
        $index = -1;
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if ($fence !== '') {
                if (preg_match('/^ {0,3}(\x60{3,}|~{3,})[ \t]*$/D', $line, $match) === 1 && $match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence)) {
                    $fence = '';
                }

                continue;
            }
            if (preg_match('/^ {0,3}(\x60{3,}|~{3,})/', $line, $match) === 1) {
                $fence = $match[1];

                continue;
            }
            if (preg_match('/^ {0,3}##[ \t]+(.+?)[ \t]*$/D', $line, $match) === 1) {
                $headings[] = $match[1];
                $index++;
                $sections[$index] = [];

                continue;
            }
            if ($index >= 0 && trim($line) !== '') {
                $sections[$index][] = trim($line);
            }
        }
        if ($fence !== '') {
            return [$path.' [feature-map] Unclosed fenced code block.'];
        }
        if (count($headings) !== 4 || $headings[0] !== 'Sub-features' || $headings[1] !== 'How to get to it (user POV)' || preg_match('/^Driving it with \S.*$/D', $headings[2]) !== 1 || $headings[3] !== 'Gotchas') {
            return [$path.' [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.'];
        }
        $errors = [];
        foreach ($sections as $i => $section) {
            if ($section === []) {
                $errors[] = $path.' [feature-map] Empty section: '.$headings[$i].'.';
            }
        }
        if (($sections[2][0] ?? null) !== 'Preconditions:') {
            $errors[] = $path.' [feature-map] Driving section must begin with Preconditions:.';
        }

        return $errors;
    }
}
