<?php

declare(strict_types=1);

use AIArmada\Dune\AgentResources;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;

it('installs agent context without Boost and preserves consumer instructions', function (): void {
    duneFixture(duneApp([
        'AGENTS.md' => "# Project policy\n\nKeep consumer instructions.\n",
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect($installer->changes())->toHaveKeys(['AGENTS.md', '.agents/skills/dune-development/SKILL.md'])
            ->and(is_file($project->root.'/.agents/skills/dune-development/SKILL.md'))->toBeFalse();
        $installer->install();
        $guidelines = file_get_contents($project->root.'/AGENTS.md');
        expect($guidelines)->toStartWith("# Project policy\n\nKeep consumer instructions.\n")
            ->toContain('vendor/bin/dune rules', '<!-- dune:guidelines:start -->', 'Composer require alone does not publish agent context', 'vendor/bin/dune ci', 'bootstrap-and-conversion.md', 'Agent-first: minimize architectural ambiguity', 'One canonical path per responsibility')
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/SKILL.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/SKILL.md'))
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/references/bootstrap-and-conversion.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/references/bootstrap-and-conversion.md'))
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/references/rules-and-remediation.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/references/rules-and-remediation.md'))
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/references/verification-and-ci.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/references/verification-and-ci.md'))
            ->and($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([]);
        file_put_contents($project->root.'/AGENTS.md', str_replace('vendor/bin/dune rules', 'skip rules', (string) $guidelines));
        unlink($project->root.'/.agents/skills/dune-development/SKILL.md');
        unlink($project->root.'/.agents/skills/dune-development/references/rules-and-remediation.md');
        expect(implode("\n", $installer->drift()))->toContain('AGENTS.md', '.agents/skills/dune-development/SKILL.md', '.agents/skills/dune-development/references/rules-and-remediation.md');
        $installer->install();
        expect(file_get_contents($project->root.'/AGENTS.md'))->toBe($guidelines)
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/references/rules-and-remediation.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/references/rules-and-remediation.md'))
            ->and($installer->drift())->toBe([]);
    });
});

it('reconciles native and Boost guidelines while preserving other content and skills', function (): void {
    duneFixture(duneApp([
        'boost.json' => '{"agents":["codex","claude_code","cursor","copilot"],"guidelines":true,"skills":["dune-development"],"packages":["aiarmada/dune"]}',
        'AGENTS.md' => "Consumer policy\n",
        '.agents/skills/custom/SKILL.md' => 'Custom skill',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $file = $project->root.'/AGENTS.md';
        $native = (string) file_get_contents($file);
        $canonical = (string) file_get_contents(dirname(__DIR__).'/resources/boost/guidelines/core.blade.php');
        $boost = "<laravel-boost-guidelines>\nLaravel rules\n\n".$canonical."\nOther package rules\n</laravel-boost-guidelines>\n";
        file_put_contents($file, $native."\n".$boost);
        expect(implode("\n", $installer->drift()))->toContain('AGENTS.md');
        $installer->install();
        $content = (string) file_get_contents($file);
        expect(substr_count($content, '<!-- dune:guidelines:start -->'))->toBe(1)
            ->and($content)->toBe("Consumer policy\n\n".$boost)
            ->and(file_get_contents($project->root.'/CLAUDE.md'))->toContain('vendor/bin/dune rules')
            ->and(file_get_contents($project->root.'/.agents/skills/custom/SKILL.md'))->toBe('Custom skill')
            ->and($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([]);
        foreach (['.agents', '.claude', '.cursor', '.github'] as $directory) {
            expect(file_get_contents($project->root.'/'.$directory.'/skills/dune-development/SKILL.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/SKILL.md'))
                ->and(file_get_contents($project->root.'/'.$directory.'/skills/dune-development/references/rules-and-remediation.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/references/rules-and-remediation.md'));
        }
        file_put_contents($file, str_replace($canonical, '', $content));
        unlink($project->root.'/boost.json');
        $installer->install();
        expect(substr_count((string) file_get_contents($file), '<!-- dune:guidelines:start -->'))->toBe(1)
            ->and($installer->drift())->toBe([]);
    });
});

it('rejects malformed ownership boundaries and symlinked resources before writing', function (): void {
    duneFixture(duneApp([
        'AGENTS.md' => '<!-- dune:guidelines:start -->',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Malformed Dune guideline markers')
            ->and(is_dir($project->root.'/.dune'))->toBeFalse();
        unlink($project->root.'/AGENTS.md');
        symlink($project->root.'/composer.json', $project->root.'/AGENTS.md');
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource');
    });
});

it('removes deselected agent resources without leaving obsolete guidelines or deleting consumer instructions', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"agents":["claude_code","cursor"]}}}',
        'CLAUDE.md' => "Consumer Claude policy\n",
        '.cursor/skills/custom/SKILL.md' => 'Custom Cursor skill',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $manifest = $project->manifest();
        $manifest['extra']['dune']['agents'] = [];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($installer->changes())->toMatchArray([
            'CLAUDE.md' => 'update',
            '.claude/skills/dune-development/references/rules-and-remediation.md' => 'delete',
            '.claude/skills/dune-development/SKILL.md' => 'delete',
            '.cursor/skills/dune-development/references/rules-and-remediation.md' => 'delete',
            '.cursor/skills/dune-development/SKILL.md' => 'delete',
        ])->and(implode("\n", $installer->drift()))->toContain('CLAUDE.md', '.claude/skills/dune-development/SKILL.md', '.claude/skills/dune-development/references/rules-and-remediation.md');
        $installer->install();
        expect(is_dir($project->root.'/.claude/skills/dune-development'))->toBeFalse()
            ->and(is_dir($project->root.'/.cursor/skills/dune-development'))->toBeFalse()
            ->and(file_get_contents($project->root.'/CLAUDE.md'))->toBe("Consumer Claude policy\n")
            ->and(file_get_contents($project->root.'/.cursor/skills/custom/SKILL.md'))->toBe('Custom Cursor skill')
            ->and($installer->drift())->toBe([]);
    });
});

it('refuses unowned files in a reserved Dune skill directory', function (): void {
    duneFixture(duneApp([
        '.agents/skills/dune-development/notes.md' => 'Consumer data',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory')
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/notes.md'))->toBe('Consumer data')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });
});

it('ignores unselected consumer symlinks but rejects selected destinations', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $root = $project->root;
        mkdir($root.'/.claude');
        mkdir($root.'/.cursor');
        symlink('AGENTS.md', $root.'/CLAUDE.md');
        symlink('../.agents/skills', $root.'/.claude/skills');
        symlink('../.agents/skills', $root.'/.cursor/skills');
        $installer = new Installer($project);
        $installer->install();
        expect($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([])
            ->and(readlink($root.'/CLAUDE.md'))->toBe('AGENTS.md')
            ->and(readlink($root.'/.claude/skills'))->toBe('../.agents/skills')
            ->and(readlink($root.'/.cursor/skills'))->toBe('../.agents/skills');
        $manifest = $project->manifestObject();
        $manifest->extra = (object) ['dune' => (object) ['agents' => ['claude_code']]];
        file_put_contents($root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: CLAUDE.md')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: CLAUDE.md');
        unlink($root.'/CLAUDE.md');
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: .claude/skills')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: .claude/skills');
        $manifest->extra->dune->agents = ['cursor'];
        file_put_contents($root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: .cursor/skills');
    });
});

it('deletes Dune-only Claude instructions and empty deselected skill directories', function (): void {
    duneFixture(duneApp([
        'boost.json' => '{"agents":["claude_code","cursor"]}',
    ]), function (Project $project): void {
        $root = $project->root;
        $installer = new Installer($project);
        $installer->install();
        unlink($root.'/.cursor/skills/dune-development/SKILL.md');
        array_map(unlink(...), glob($root.'/.cursor/skills/dune-development/references/*.md') ?: []);
        expect(is_dir($root.'/.cursor/skills/dune-development/references'))->toBeTrue();
        unlink($root.'/boost.json');
        expect($installer->changes())->toMatchArray([
            'CLAUDE.md' => 'delete',
            '.claude/skills/dune-development/references/rules-and-remediation.md' => 'delete',
            '.claude/skills/dune-development/SKILL.md' => 'delete',
            '.cursor/skills/dune-development/SKILL.md' => 'delete',
        ])->and(implode("\n", $installer->drift()))->toContain('CLAUDE.md', '.cursor/skills/dune-development/SKILL.md');
        $installer->install();
        expect(file_exists($root.'/CLAUDE.md'))->toBeFalse()
            ->and(is_dir($root.'/.claude/skills/dune-development'))->toBeFalse()
            ->and(is_dir($root.'/.cursor/skills/dune-development'))->toBeFalse()
            ->and($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([]);
    });
});

it('rejects unexpected content in deselected reserved skill directories', function (): void {
    duneFixture(duneApp([
        '.cursor/skills/dune-development/notes.md' => 'Unowned data',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->changes())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory')
            ->and(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory')
            ->and(file_get_contents($project->root.'/.cursor/skills/dune-development/notes.md'))->toBe('Unowned data')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });
});

it('preflights every managed ancestor before modifying any file', function (string $path): void {
    duneFixture(duneApp([$path => 'Consumer obstruction']), function (Project $project) use ($path): void {
        $root = $project->root;
        $installer = new Installer($project);
        $original = file_get_contents($root.'/composer.json');
        expect(fn () => $installer->changes())->toThrow(RuntimeException::class)
            ->and(fn () => $installer->install())->toThrow(RuntimeException::class)
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class)
            ->and(file_get_contents($root.'/composer.json'))->toBe($original)
            ->and(file_get_contents($root.'/'.$path))->toBe('Consumer obstruction')
            ->and(file_exists($root.'/.dune/phpstan.neon'))->toBeFalse()
            ->and(file_exists($root.'/AGENTS.md'))->toBeFalse();
    });
})->with(['.agents', '.agents/skills', '.agents/skills/dune-development', '.agents/skills/dune-development/references', '.dune', '.github/workflows']);

it('requires actual Composer JSON objects and lists', function (string $extra): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":'.$extra.'}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class)
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class)
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });
})->with(['null', '[]', '{"dune":null}', '{"dune":[]}', '{"dune":{"agents":null}}', '{"dune":{"agents":{}}}', '{"dune":{"agents":"codex"}}', '{"dune":{"agents":["junie"]}}', '{"dune":{"agents":[7]}}']);

it('rejects invalid Boost agent list types and elements', function (string $agents): void {
    duneFixture(duneApp(['boost.json' => '{"agents":'.$agents.'}']), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Boost agents')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Boost agents')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });
})->with(['null', '{}', '"codex"', '[1]', '[null]', '[""]']);

it('leaves Boost-only agent names to Boost and accepts empty JSON lists', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"agents":[]}}}',
        'boost.json' => '{"agents":["junie","opencode","zed","cursor"]}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        expect(is_file($project->root.'/.agents/skills/dune-development/SKILL.md'))->toBeTrue()
            ->and(is_file($project->root.'/.agents/skills/dune-development/references/rules-and-remediation.md'))->toBeTrue()
            ->and(is_file($project->root.'/.cursor/skills/dune-development/SKILL.md'))->toBeTrue()
            ->and(is_file($project->root.'/.cursor/skills/dune-development/references/rules-and-remediation.md'))->toBeTrue()
            ->and(is_file($project->root.'/CLAUDE.md'))->toBeFalse()
            ->and($installer->drift())->toBe([]);
    });
});

it('rejects malformed or overlapping guideline boundaries without writes', function (string $guidelines): void {
    duneFixture(duneApp(['AGENTS.md' => $guidelines]), function (Project $project) use ($guidelines): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class)
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class)
            ->and(file_get_contents($project->root.'/AGENTS.md'))->toBe($guidelines)
            ->and(is_dir($project->root.'/.dune'))->toBeFalse();
    });
})->with([
    '<!-- dune:guidelines:start --><!-- dune:guidelines:start --><!-- dune:guidelines:end --><!-- dune:guidelines:end -->',
    '<laravel-boost-guidelines>',
    '</laravel-boost-guidelines><laravel-boost-guidelines>',
    '<!-- dune:guidelines:start --><laravel-boost-guidelines><!-- dune:guidelines:end --></laravel-boost-guidelines>',
    '<laravel-boost-guidelines><!-- dune:guidelines:start --></laravel-boost-guidelines><!-- dune:guidelines:end -->',
]);

it('cleans only local separators while leaving unrelated consumer formatting intact', function (): void {
    $before = "Heading\n\n\n    indented consumer text";
    $after = "Another section\n\n\n\n  preserved trailing spaces  \n";
    $canonical = (string) file_get_contents(dirname(__DIR__).'/resources/boost/guidelines/core.blade.php');
    duneFixture(duneApp([
        'CLAUDE.md' => $before."\n\n".$canonical."\n\n".$after,
    ]), function (Project $project) use ($before, $after): void {
        $installer = new Installer($project);
        $installer->install();
        expect(file_get_contents($project->root.'/CLAUDE.md'))->toBe($before."\n\n".$after)
            ->and($installer->drift())->toBe([]);
    });
});

it('rejects unexpected files and symlinks inside reserved skill references directories before writing', function (): void {
    duneFixture(duneApp([
        '.agents/skills/dune-development/references/custom.md' => 'Consumer reference notes',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->changes())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .agents/skills/dune-development/references')
            ->and(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .agents/skills/dune-development/references')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .agents/skills/dune-development/references')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });

    duneFixture(duneApp([
        '.cursor/skills/dune-development/references/custom.md' => 'Deselected reference notes',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->changes())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .cursor/skills/dune-development/references')
            ->and(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .cursor/skills/dune-development/references')
            ->and(fn () => $installer->drift())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory: .cursor/skills/dune-development/references')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });

    duneFixture(duneApp(), function (Project $project): void {
        $root = $project->root;
        mkdir($root.'/.agents/skills/dune-development', 0775, true);
        symlink($root, $root.'/.agents/skills/dune-development/references');
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: .agents/skills/dune-development/references')
            ->and(is_file($root.'/AGENTS.md'))->toBeFalse();

        unlink($root.'/.agents/skills/dune-development/references');
        mkdir($root.'/.cursor/skills/dune-development/references', 0775, true);
        symlink($root.'/composer.json', $root.'/.cursor/skills/dune-development/references/rules-and-remediation.md');
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource: .cursor/skills/dune-development/references/rules-and-remediation.md')
            ->and(is_file($root.'/AGENTS.md'))->toBeFalse();
    });
});

it('validates canonical reference completeness and rejects symlinked canonical package resources', function (): void {
    duneFixture([], function (Project $project): void {
        $pkg = $project->root.'/pkg';
        $refsDir = $pkg.'/resources/boost/skills/dune-development/references';
        mkdir($pkg.'/resources/boost/guidelines', 0775, true);
        mkdir($refsDir, 0775, true);
        copy(dirname(__DIR__).'/resources/boost/guidelines/core.blade.php', $pkg.'/resources/boost/guidelines/core.blade.php');
        copy(dirname(__DIR__).'/resources/boost/skills/dune-development/SKILL.md', $pkg.'/resources/boost/skills/dune-development/SKILL.md');
        foreach (AgentResources::SKILL_REFERENCES as $name) {
            copy(dirname(__DIR__).'/resources/boost/skills/dune-development/references/'.$name, $refsDir.'/'.$name);
        }

        expect(array_keys(AgentResources::canonicalSkillResources($pkg)))->toContain('SKILL.md', 'references/verification-and-ci.md');

        $missingTarget = $refsDir.'/verification-and-ci.md';
        unlink($missingTarget);
        expect(fn () => AgentResources::canonicalSkillResources($pkg))
            ->toThrow(RuntimeException::class, 'Missing or unexpected canonical Dune skill references.');

        symlink(dirname(__DIR__).'/resources/boost/skills/dune-development/references/verification-and-ci.md', $missingTarget);
        expect(fn () => AgentResources::canonicalSkillResources($pkg))
            ->toThrow(RuntimeException::class, 'Unsafe canonical Dune resource: skills/dune-development/references/verification-and-ci.md');
    });
});
