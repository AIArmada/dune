<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use stdClass;

final readonly class AgentResources
{
    private const string START = '<!-- dune:guidelines:start -->';

    private const string END = '<!-- dune:guidelines:end -->';

    private const string BOOST_START = '<laravel-boost-guidelines>';

    private const string BOOST_END = '</laravel-boost-guidelines>';

    private const array SKILLS = [
        'codex' => '.agents/skills',
        'claude_code' => '.claude/skills',
        'cursor' => '.cursor/skills',
        'copilot' => '.github/skills',
    ];

    public function __construct(private Project $project) {}

    /** @return array<string, string|null> */
    public function plannedFiles(): array
    {
        $self = ($this->project->manifest()['name'] ?? null) === 'aiarmada/dune';
        $guideline = $this->resource('guidelines/core.blade.php');
        if ($self) {
            $guideline = str_replace('vendor/bin/dune', 'bin/dune', $guideline);
        }
        $skillResources = $this->skillResources($self);
        $files = ['AGENTS.md' => $this->guideline('AGENTS.md', $guideline)];
        $agents = $this->agents();
        if (in_array('claude_code', $agents, true)) {
            $files['CLAUDE.md'] = $this->guideline('CLAUDE.md', $guideline);
        } elseif (! $this->project->hasSymlink('CLAUDE.md')) {
            $claude = $this->read('CLAUDE.md');
            if (str_contains($claude, self::START) || str_contains($claude, self::END)) {
                $remaining = $this->guideline('CLAUDE.md', null);
                $files['CLAUDE.md'] = trim($remaining) === '' ? null : $remaining;
            }
        }
        foreach (self::SKILLS as $agent => $directory) {
            $skillDir = $directory.'/dune-development';
            $skillPath = $skillDir.'/SKILL.md';
            $selected = in_array($agent, $agents, true);
            if (! $selected && $this->project->hasSymlink($skillPath)) {
                continue;
            }
            $existing = $this->read($skillPath);
            $this->assertSkillDirectory($skillDir, array_keys($skillResources));
            if (! $selected && ! is_dir($this->project->root.'/'.$skillDir)) {
                continue;
            }
            if (is_file($this->project->root.'/'.$skillPath) && ! str_starts_with($existing, "---\nname: dune-development\n")) {
                throw new RuntimeException('Conflicting reserved Dune skill: '.$skillPath);
            }
            foreach ($skillResources as $relative => $content) {
                $files[$skillDir.'/'.$relative] = $selected ? $content : null;
            }
        }

        return $files;
    }

    /** @return list<key-of<self::SKILLS>> */
    private function agents(): array
    {
        $manifest = $this->project->manifestObject();
        $extra = self::objectProperty($manifest, 'extra', 'Composer extra');
        $dune = self::objectProperty($extra, 'dune', 'Composer extra.dune');
        $configured = self::agentList($dune, 'Composer extra.dune.agents');
        $agents = ['codex'];
        foreach ($configured as $agent) {
            if (! array_key_exists($agent, self::SKILLS)) {
                throw new RuntimeException('Unsupported Dune agent in Composer extra.dune.agents.');
            }
            $agents[] = $agent;
        }
        $boost = $this->read('boost.json');
        if (is_file($this->project->root.'/boost.json')) {
            $selection = self::agentList(JsonDocument::decodeObject($boost, 'boost.json'), 'Boost agents');
            foreach ($selection as $agent) {
                if (array_key_exists($agent, self::SKILLS)) {
                    $agents[] = $agent;
                }
            }
        }

        return array_values(array_unique($agents));
    }

    private static function objectProperty(stdClass $object, string $key, string $label): stdClass
    {
        $value = property_exists($object, $key) ? $object->{$key} : new stdClass;
        if (! $value instanceof stdClass) {
            throw new RuntimeException($label.' must be a JSON object.');
        }

        return $value;
    }

    /** @return list<string> */
    private static function agentList(stdClass $object, string $label): array
    {
        $value = property_exists($object, 'agents') ? $object->agents : [];
        if (! is_array($value) || ! array_is_list($value)) {
            throw new RuntimeException($label.' must be a JSON array of agent names.');
        }
        $agents = [];
        foreach ($value as $agent) {
            if (! is_string($agent) || trim($agent) === '') {
                throw new RuntimeException($label.' must contain nonempty agent names.');
            }
            $agents[] = $agent;
        }

        return $agents;
    }

    /** @return array<string, string> */
    private function skillResources(bool $self): array
    {
        $resources = [];
        $referencesRoot = dirname(__DIR__).'/resources/boost/skills/dune-development/references';
        if (is_dir($referencesRoot)) {
            $entries = scandir($referencesRoot);
            if ($entries === false) {
                throw new RuntimeException('Cannot scan canonical Dune skill references directory.');
            }
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $file = $referencesRoot.'/'.$entry;
                if (is_link($file) || ! is_file($file) || ! str_ends_with($entry, '.md')) {
                    throw new RuntimeException('Invalid canonical Dune resource: skills/dune-development/references/'.$entry);
                }
                $resources['references/'.$entry] = $this->resource('skills/dune-development/references/'.$entry);
            }
        }
        $resources['SKILL.md'] = $this->resource('skills/dune-development/SKILL.md');
        if ($self) {
            foreach ($resources as $relative => $content) {
                $resources[$relative] = str_replace('vendor/bin/dune', 'bin/dune', $content);
            }
        }

        return $resources;
    }

    /** @param list<string> $canonicalRelativePaths */
    private function assertSkillDirectory(string $skillDir, array $canonicalRelativePaths): void
    {
        $directory = $this->project->root.'/'.$skillDir;
        if (! is_dir($directory)) {
            if (file_exists($directory) || is_link($directory)) {
                throw new RuntimeException('Unsafe Dune agent resource: '.$skillDir);
            }

            return;
        }
        $hasReferences = array_any($canonicalRelativePaths, static fn (string $path): bool => str_starts_with($path, 'references/'));
        $allowed = $hasReferences ? ['.', '..', 'SKILL.md', 'references'] : ['.', '..', 'SKILL.md'];
        $entries = scandir($directory);
        if ($entries === false || array_diff($entries, $allowed) !== []) {
            throw new RuntimeException('Unexpected files in reserved Dune skill directory: '.$skillDir);
        }
        if (! in_array('references', $entries, true)) {
            return;
        }
        $referencesDir = $skillDir.'/references';
        $absoluteReferencesDir = $directory.'/references';
        if ($this->project->hasSymlink($referencesDir) || ! is_dir($absoluteReferencesDir)) {
            throw new RuntimeException('Unsafe Dune agent resource: '.$referencesDir);
        }
        $allowedReferences = ['.', '..'];
        foreach ($canonicalRelativePaths as $relativePath) {
            if (str_starts_with($relativePath, 'references/')) {
                $allowedReferences[] = substr($relativePath, strlen('references/'));
            }
        }
        $referenceEntries = scandir($absoluteReferencesDir);
        if ($referenceEntries === false || array_diff($referenceEntries, $allowedReferences) !== []) {
            throw new RuntimeException('Unexpected files in reserved Dune skill directory: '.$referencesDir);
        }
        foreach ($referenceEntries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($this->project->hasSymlink($referencesDir.'/'.$entry) || ! is_file($absoluteReferencesDir.'/'.$entry)) {
                throw new RuntimeException('Unsafe Dune agent resource: '.$referencesDir.'/'.$entry);
            }
        }
    }

    private function resource(string $path): string
    {
        $content = file_get_contents(dirname(__DIR__).'/resources/boost/'.$path);
        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Missing canonical Dune resource: '.$path);
        }

        return $content;
    }

    private function read(string $path): string
    {
        $file = $this->project->root.'/'.$path;
        if ($this->project->hasSymlink($path) || (file_exists($file) && ! is_file($file))) {
            throw new RuntimeException('Unsafe Dune agent resource: '.$path);
        }
        if (! is_file($file)) {
            return '';
        }
        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException('Cannot read Dune agent resource: '.$path);
        }

        return $content;
    }

    private function guideline(string $path, ?string $canonical): string
    {
        $content = $this->read($path);
        $canonical = $canonical === null ? null : rtrim($canonical);
        $pattern = '~'.preg_quote(self::START, '~').'.*?'.preg_quote(self::END, '~').'~s';
        $count = preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);
        if ($count === false || substr_count($content, self::START) !== $count || substr_count($content, self::END) !== $count) {
            throw new RuntimeException('Malformed Dune guideline markers: '.$path);
        }
        $boostStart = strpos($content, self::BOOST_START);
        $boostEnd = strpos($content, self::BOOST_END);
        if (($boostStart === false) !== ($boostEnd === false) || ($boostStart !== false && $boostEnd !== false && ($boostStart >= $boostEnd || substr_count($content, self::BOOST_START) !== 1 || substr_count($content, self::BOOST_END) !== 1))) {
            throw new RuntimeException('Malformed Boost guideline markers: '.$path);
        }
        $keep = 0;
        foreach ($matches[0] as $index => [$block, $offset]) {
            if (substr_count($block, self::START) !== 1 || substr_count($block, self::END) !== 1) {
                throw new RuntimeException('Nested Dune guideline markers: '.$path);
            }
            if ($boostStart !== false && $boostEnd !== false && $offset > $boostStart && $offset < $boostEnd) {
                if ($offset + strlen($block) > $boostEnd) {
                    throw new RuntimeException('Dune guideline crosses Boost boundary: '.$path);
                }
                $keep = $index;
            } elseif ($boostStart !== false && $offset < $boostStart && $offset + strlen($block) > $boostStart) {
                throw new RuntimeException('Dune guideline crosses Boost boundary: '.$path);
            }
        }
        if ($count === 0) {
            if ($canonical === null) {
                return $content;
            }
            $separator = $content === '' || str_ends_with($content, "\n\n") ? '' : (str_ends_with($content, "\n") ? "\n" : "\n\n");

            return $content.$separator.$canonical."\n";
        }
        foreach (array_reverse($matches[0], true) as $index => [$block, $offset]) {
            $content = $index === $keep && $canonical !== null
                ? substr_replace($content, $canonical, $offset, strlen($block))
                : self::removeBlock($content, $offset, strlen($block));
        }

        return $content;
    }

    private static function removeBlock(string $content, int $offset, int $length): string
    {
        $before = substr($content, 0, $offset);
        $after = substr($content, $offset + $length);
        $left = rtrim($before, "\r\n");
        $right = ltrim($after, "\r\n");
        $separators = substr($before, strlen($left)).substr($after, 0, strlen($after) - strlen($right));
        $newline = str_contains($separators, "\r\n") ? "\r\n" : "\n";
        if ($left === '') {
            return $right;
        }
        if ($right === '') {
            return $left.($separators === '' ? '' : $newline);
        }
        $count = min(2, substr_count($separators, "\n"));

        return $left.str_repeat($newline, $count).$right;
    }
}
