<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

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
        $guideline = $this->resource('guidelines/core.blade.php');
        $skill = $this->resource('skills/dune-development/SKILL.md');
        if (($this->project->manifest()['name'] ?? null) === 'aiarmada/dune') {
            $guideline = str_replace('vendor/bin/dune', 'bin/dune', $guideline);
            $skill = str_replace('vendor/bin/dune', 'bin/dune', $skill);
        }
        $files = ['AGENTS.md' => $this->guideline('AGENTS.md', $guideline)];
        $agents = $this->agents();
        $claude = $this->read('CLAUDE.md');
        if (in_array('claude_code', $agents, true)) {
            $files['CLAUDE.md'] = $this->guideline('CLAUDE.md', $guideline);
        } elseif (str_contains($claude, self::START) || str_contains($claude, self::END)) {
            $remaining = $this->guideline('CLAUDE.md', null);
            $files['CLAUDE.md'] = trim($remaining) === '' ? null : $remaining;
        }
        foreach (self::SKILLS as $agent => $directory) {
            $path = $directory.'/dune-development/SKILL.md';
            $existing = $this->read($path);
            $selected = in_array($agent, $agents, true);
            if (! $selected && ! is_file($this->project->root.'/'.$path)) {
                continue;
            }
            if (is_file($this->project->root.'/'.$path) && ! str_starts_with($existing, "---\nname: dune-development\n")) {
                throw new RuntimeException('Conflicting reserved Dune skill: '.$path);
            }
            $this->assertSkillDirectory($path);
            $files[$path] = $selected ? $skill : null;
        }

        return $files;
    }

    /** @return list<key-of<self::SKILLS>> */
    private function agents(): array
    {
        $manifest = $this->project->manifest();
        $extra = $manifest['extra'] ?? [];
        $dune = is_array($extra) ? ($extra['dune'] ?? []) : null;
        $configured = is_array($dune) ? ($dune['agents'] ?? []) : null;
        if (! is_array($configured) || ! array_is_list($configured)) {
            throw new RuntimeException('Composer extra.dune.agents must be a list of supported agent names.');
        }
        $agents = ['codex'];
        foreach ($configured as $agent) {
            if (! is_string($agent) || ! array_key_exists($agent, self::SKILLS)) {
                throw new RuntimeException('Unsupported Dune agent in Composer extra.dune.agents.');
            }
            $agents[] = $agent;
        }
        $boost = $this->read('boost.json');
        if ($boost !== '') {
            $selection = JsonDocument::decode($boost, 'boost.json')['agents'] ?? [];
            if (! is_array($selection) || ! array_is_list($selection)) {
                throw new RuntimeException('Boost agents must be a list.');
            }
            foreach ($selection as $agent) {
                if (is_string($agent) && array_key_exists($agent, self::SKILLS)) {
                    $agents[] = $agent;
                }
            }
        }

        return array_values(array_unique($agents));
    }

    private function assertSkillDirectory(string $path): void
    {
        $directory = dirname($this->project->root.'/'.$path);
        if (! is_dir($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries === false || array_diff($entries, ['.', '..', 'SKILL.md']) !== []) {
            throw new RuntimeException('Unexpected files in reserved Dune skill directory: '.dirname($path));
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
            $content = substr_replace($content, $index === $keep && $canonical !== null ? $canonical : '', $offset, strlen($block));
        }

        return $content;
    }
}
