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

    private const array BOOST_GUIDELINE_PATHS = [
        'amp' => 'AGENTS.md',
        'antigravity' => 'AGENTS.md',
        'claude_code' => 'CLAUDE.md',
        'codex' => 'AGENTS.md',
        'copilot' => 'AGENTS.md',
        'cursor' => 'AGENTS.md',
        'factory' => 'AGENTS.md',
        'grok_build' => 'AGENTS.md',
        'junie' => 'AGENTS.md',
        'kiro' => 'AGENTS.md',
        'opencode' => 'AGENTS.md',
        'pi' => 'AGENTS.md',
        'zed' => 'AGENTS.md',
    ];

    public const array SKILL_REFERENCES = [
        'bootstrap-and-conversion.md',
        'laravel-native-first.md',
        'rules-and-remediation.md',
        'verification-and-ci.md',
    ];

    public function __construct(private Project $project) {}

    /** @return array<string, string|null> */
    public function plannedFiles(): array
    {
        $self = ($this->project->manifest()['name'] ?? null) === 'aiarmada/dune';
        $guideline = $this->projectGuideline();
        $skillResources = self::canonicalSkillResources(dirname(__DIR__));
        if ($self) {
            foreach ($skillResources as $relative => $content) {
                $skillResources[$relative] = str_replace('vendor/bin/dune', 'bin/dune', $content);
            }
        }
        $boostManaged = $this->boostGuidelinesManaged();
        $boostPresent = $this->boostPresent();
        $agents = $this->agents();
        $files = [];
        $handoffReady = ! $boostManaged || $this->boostGuidelineDrift() === [];
        if (! $boostManaged) {
            $files['AGENTS.md'] = $this->guideline('AGENTS.md', $guideline, $boostPresent);
        } elseif ($handoffReady && $this->guidelineExists('AGENTS.md')) {
            $files['AGENTS.md'] = $this->guideline('AGENTS.md', $guideline, $boostPresent);
        }
        if (in_array('claude_code', $agents, true)) {
            if (! $boostManaged) {
                $files['CLAUDE.md'] = $this->guideline('CLAUDE.md', $guideline, $boostPresent);
            } elseif ($handoffReady && $this->guidelineExists('CLAUDE.md')) {
                $files['CLAUDE.md'] = $this->guideline('CLAUDE.md', $guideline, $boostPresent);
            }
        } elseif ($handoffReady && ! $this->project->hasSymlink('CLAUDE.md')) {
            $claude = $this->read('CLAUDE.md');
            if (str_contains($claude, self::START) || str_contains($claude, self::END)) {
                $remaining = $this->guideline('CLAUDE.md', null, $boostPresent);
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
        $boost = $this->boostConfig();
        if ($boost !== null) {
            $selection = self::agentList($boost, 'Boost agents');
            foreach ($selection as $agent) {
                if (array_key_exists($agent, self::SKILLS)) {
                    $agents[] = $agent;
                }
            }
        }

        return array_values(array_unique($agents));
    }

    public function boostGuidelinesManaged(): bool
    {
        return $this->boostPresent() && $this->boostGuidelinesEnabled();
    }

    private function boostPresent(): bool
    {
        if ($this->boostConfig() !== null || is_dir($this->project->root.'/.ai/guidelines')) {
            return true;
        }
        $manifest = $this->project->manifest();
        foreach (['require', 'require-dev'] as $section) {
            $packages = $manifest[$section] ?? [];
            if (is_array($packages) && array_key_exists('laravel/boost', $packages)) {
                return true;
            }
        }

        return false;
    }

    private function boostGuidelinesEnabled(): bool
    {
        $config = $this->boostConfig();
        if ($config === null || ! property_exists($config, 'guidelines')) {
            return true;
        }
        if (! is_bool($config->guidelines)) {
            throw new RuntimeException('Boost guidelines must be a boolean.');
        }

        return $config->guidelines;
    }

    private function boostConfig(): ?stdClass
    {
        $file = $this->project->root.'/boost.json';
        if (! is_file($file) && ! is_link($file)) {
            return null;
        }

        return JsonDocument::decodeObject($this->read('boost.json'), 'boost.json');
    }

    /**
     * @param  list<string>  $selected
     * @return list<string>
     */
    private function boostGuidelineDestinations(array $selected): array
    {
        $destinations = [];
        foreach ($selected as $agent) {
            $path = self::BOOST_GUIDELINE_PATHS[$agent] ?? throw new RuntimeException('Unresolved Boost guideline destination: '.$agent);
            if ($agent === 'claude_code' && ! file_exists($this->project->root.'/CLAUDE.md')) {
                $path = 'AGENTS.md';
            }
            $destinations[] = $path;
        }

        return array_values(array_unique($destinations));
    }

    /** @return array<string, string> */
    public function boostGuidelineDrift(): array
    {
        if (! $this->boostPresent()) {
            return [];
        }
        if (! $this->boostGuidelinesEnabled()) {
            return $this->disabledBoostGuidelineDrift();
        }
        $remedy = 'run php artisan boost:install or php artisan boost:update and review the diff.';
        $config = $this->boostConfig();
        if ($config === null) {
            return ['AGENTS.md' => 'AGENTS.md: Boost is detected but boost.json is missing; '.$remedy];
        }
        $selected = self::agentList($config, 'Boost agents');
        $packages = $config->packages ?? null;
        if (! is_array($packages) || ! array_is_list($packages) || ! in_array('aiarmada/dune', $packages, true)) {
            return ['AGENTS.md' => 'AGENTS.md: select aiarmada/dune in boost.json packages; '.$remedy];
        }
        foreach ($packages as $package) {
            if (! is_string($package) || trim($package) === '') {
                return ['AGENTS.md' => 'AGENTS.md: invalid Boost packages selection; '.$remedy];
            }
        }
        if ($selected === [] || array_diff($selected, array_keys(self::BOOST_GUIDELINE_PATHS)) !== []) {
            return ['AGENTS.md' => 'AGENTS.md: cannot resolve all configured Boost guideline destinations; '.$remedy];
        }
        foreach (['config/boost.php', 'bootstrap/cache/config.php'] as $path) {
            if (str_contains($this->read($path), 'guidelines_path')) {
                return ['AGENTS.md' => 'AGENTS.md: cannot verify custom Boost guidelines_path configuration without resolving the application configuration ('.$path.').'];
            }
        }
        $canonical = self::normalizeGuideline($this->projectGuideline());
        $errors = [];
        foreach ($this->boostGuidelineDestinations($selected) as $path) {
            $parsed = $this->parseGuideline($path, $this->read($path));
            if (! $parsed['hasBoostBlock']) {
                $errors[$path] = $path.': Boost guidelines block is missing; '.$remedy;

                continue;
            }
            $inside = array_values(array_filter($parsed['matches'], static fn (array $match): bool => $match['insideBoost']));
            if (count($inside) !== 1 || self::normalizeGuideline($inside[0]['block']) !== $canonical) {
                $errors[$path] = $path.': Boost guidelines do not contain exactly one canonical Dune guidelines block; '.$remedy;
            }
        }

        return $errors;
    }

    /** @return array<string, string> */
    private function disabledBoostGuidelineDrift(): array
    {
        $errors = [];
        foreach (['AGENTS.md', 'CLAUDE.md'] as $path) {
            if ($path === 'CLAUDE.md' && ! in_array('claude_code', $this->agents(), true) && $this->project->hasSymlink($path)) {
                continue;
            }
            $parsed = $this->parseGuideline($path, $this->read($path));
            foreach ($parsed['matches'] as $match) {
                if ($match['insideBoost']) {
                    $errors[$path] = $path.': Boost guidelines are disabled but a Boost-owned Dune block remains; remove the obsolete Boost block or re-enable Boost guidelines and run php artisan boost:update before dune sync.';

                    break;
                }
            }
        }

        return $errors;
    }

    private function projectGuideline(): string
    {
        $guideline = self::canonicalGuideline(dirname(__DIR__));
        if (($this->project->manifest()['name'] ?? null) === 'aiarmada/dune') {
            $guideline = str_replace('vendor/bin/dune', 'bin/dune', $guideline);
        }

        return $guideline;
    }

    private function guidelineExists(string $path): bool
    {
        $file = $this->project->root.'/'.$path;

        return file_exists($file) || is_link($file) || $this->project->hasSymlink($path);
    }

    private static function normalizeGuideline(string $content): string
    {
        $collapsed = preg_replace('/\n{3,}/', "\n\n", str_replace(["\r\n", "\r"], "\n", trim($content)));
        if ($collapsed === null) {
            throw new RuntimeException('Cannot normalize Dune guideline block.');
        }

        return $collapsed;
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

    public static function canonicalGuideline(string $packageRoot): string
    {
        return self::canonicalResource($packageRoot, 'guidelines/core.blade.php');
    }

    /** @return array<string, string> */
    public static function canonicalSkillResources(string $packageRoot): array
    {
        $resources = [];
        $referencesRelative = 'skills/dune-development/references';
        self::assertNoSymlinkPath($packageRoot, $referencesRelative);
        $referencesRoot = rtrim($packageRoot, '/').'/resources/boost/'.$referencesRelative;
        if (! is_dir($referencesRoot)) {
            throw new RuntimeException('Missing canonical Dune resource: '.$referencesRelative);
        }
        $entries = scandir($referencesRoot);
        if ($entries === false) {
            throw new RuntimeException('Cannot scan canonical Dune skill references directory.');
        }
        $actual = array_values(array_diff($entries, ['.', '..']));
        sort($actual, SORT_STRING);
        $expected = self::SKILL_REFERENCES;
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException('Missing or unexpected canonical Dune skill references.');
        }
        foreach ($expected as $entry) {
            $resources['references/'.$entry] = self::canonicalResource($packageRoot, $referencesRelative.'/'.$entry);
        }
        $resources['SKILL.md'] = self::canonicalResource($packageRoot, 'skills/dune-development/SKILL.md');

        return $resources;
    }

    private static function canonicalResource(string $packageRoot, string $path): string
    {
        self::assertNoSymlinkPath($packageRoot, $path);
        $cursor = rtrim($packageRoot, '/').'/resources/boost/'.$path;
        $content = is_file($cursor) ? file_get_contents($cursor) : false;
        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Missing canonical Dune resource: '.$path);
        }

        return $content;
    }

    private static function assertNoSymlinkPath(string $packageRoot, string $relative): void
    {
        $cursor = rtrim($packageRoot, '/').'/resources';
        foreach (['boost', ...explode('/', $relative)] as $segment) {
            if (is_link($cursor)) {
                throw new RuntimeException('Unsafe canonical Dune resource: '.$relative);
            }
            $cursor .= '/'.$segment;
        }
        if (is_link($cursor)) {
            throw new RuntimeException('Unsafe canonical Dune resource: '.$relative);
        }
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

    /**
     * @return array{matches: list<array{block: string, offset: int, insideBoost: bool}>, hasBoostBlock: bool}
     */
    private function parseGuideline(string $path, string $content): array
    {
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
        $parsed = [];
        foreach ($matches[0] as [$block, $offset]) {
            if (substr_count($block, self::START) !== 1 || substr_count($block, self::END) !== 1) {
                throw new RuntimeException('Nested Dune guideline markers: '.$path);
            }
            $insideBoost = false;
            if ($boostStart !== false && $boostEnd !== false && $offset > $boostStart && $offset < $boostEnd) {
                if ($offset + strlen($block) > $boostEnd) {
                    throw new RuntimeException('Dune guideline crosses Boost boundary: '.$path);
                }
                $insideBoost = true;
            } elseif ($boostStart !== false && $offset < $boostStart && $offset + strlen($block) > $boostStart) {
                throw new RuntimeException('Dune guideline crosses Boost boundary: '.$path);
            }
            $parsed[] = ['block' => $block, 'offset' => $offset, 'insideBoost' => $insideBoost];
        }

        return ['matches' => $parsed, 'hasBoostBlock' => $boostStart !== false && $boostEnd !== false];
    }

    private function guideline(string $path, ?string $canonical, bool $boostPresent): string
    {
        $content = $this->read($path);
        $canonical = $canonical === null ? null : rtrim($canonical);
        $parsed = $this->parseGuideline($path, $content);
        $matches = $parsed['matches'];
        if ($boostPresent && ! $this->boostGuidelinesEnabled()) {
            foreach ($matches as $match) {
                if ($match['insideBoost']) {
                    return $content;
                }
            }
        }
        if ($boostPresent && ($this->boostGuidelinesEnabled() || $canonical === null)) {
            foreach (array_reverse($matches, true) as $match) {
                if (! $match['insideBoost']) {
                    $content = self::removeBlock($content, $match['offset'], strlen($match['block']));
                }
            }

            return $content;
        }
        if ($matches === []) {
            if ($canonical === null) {
                return $content;
            }
            $separator = $content === '' || str_ends_with($content, "\n\n") ? '' : (str_ends_with($content, "\n") ? "\n" : "\n\n");

            return $content.$separator.$canonical."\n";
        }
        $keep = 0;
        foreach ($matches as $index => $match) {
            if ($match['insideBoost']) {
                $keep = $index;
            }
        }
        foreach (array_reverse($matches, true) as $index => $match) {
            $content = $index === $keep && $canonical !== null
                ? substr_replace($content, $canonical, $match['offset'], strlen($match['block']))
                : self::removeBlock($content, $match['offset'], strlen($match['block']));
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
