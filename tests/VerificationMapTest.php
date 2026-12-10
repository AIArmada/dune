<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\VerificationMap;

it('checks the four feature-map sections without interpreting fenced code as headings', function (): void {
    $map = "# Greeting\n\n## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n~~~sh\n## Not a heading\n~~~\nRun the test.\n## Gotchas\nNone.\n";

    expect(VerificationMap::validate($map, 'greeting.md'))->toBe([])
        ->and(VerificationMap::validate(str_replace('Preconditions:', 'Setup:', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace('## Gotchas', '### Gotchas', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace("None.\n", '', $map), 'greeting.md'))->toHaveCount(1);
});

it('rejects false fence closures and additional indented headings', function (): void {
    $map = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n~~~sh\n~~~not a closing fence\n## Not a heading\n~~~\nRun the test.\n## Gotchas\nNone.\n";

    expect(VerificationMap::validate($map, 'greeting.md'))->toBe([])
        ->and(VerificationMap::validate($map."~~~sh\n", 'greeting.md'))->toContain('greeting.md [feature-map] Unclosed fenced code block.')
        ->and(VerificationMap::validate($map."   ## Extra\nText.\n", 'greeting.md'))->toHaveCount(1);
});

it('rejects symlinked feature maps rather than reading outside the designated path', function (): void {
    duneFixture(duneApp([
        'verify/feature-map/greeting.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n## Gotchas\nNone.\n",
    ]), function (Project $project): void {
        expect(VerificationMap::check($project))->toBe([]);
        symlink($project->root.'/verify/feature-map/greeting.md', $project->root.'/verify/feature-map/alias.md');
        expect(VerificationMap::check($project))->toBe(['verify/feature-map/alias.md [feature-map] Expected a regular feature-map file.']);
        rename($project->root.'/verify/feature-map', $project->root.'/verify/maps');
        symlink($project->root.'/verify/maps', $project->root.'/verify/feature-map');
        expect(VerificationMap::check($project))->toBe(['verify/feature-map [feature-map] Symlinked feature-map directory.']);
    });
});

it('fails the mandatory check for a dangling feature-map symlink', function (): void {
    duneFixture(duneApp([
        'verify/placeholder' => '',
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => '',
    ]), function (Project $project): void {
        new Installer($project)->install();
        symlink($project->root.'/missing', $project->root.'/verify/feature-map');
        $executor = new class implements ProcessExecutor
        {
            public function execute(array $command, string $directory, array $environment): int
            {
                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                return '{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}';
            }
        };
        expect(new Runner($project->root, $executor)->run(['check']))->toBe(1);
    });
});

it('handles inline backticks, code-only driving steps, HTML comments and empty Preconditions blocks', function (): void {
    $inlineTicks = "## Sub-features\nRun ```vendor/bin/dune``` safely.\n```inline``` code on start of line.\n## How to get to it (user POV)\nOpen the screen.\n## Driving it with Pest\nPreconditions:\nNone.\n~~~sh\npest\n~~~\n## Gotchas\nNo secrets.\n";
    expect(VerificationMap::validate($inlineTicks, 'inline.md'))->toBe([]);

    $commentOnly = str_replace('Open the screen.', "<!-- empty -->\n<!-- still empty -->", $inlineTicks);
    expect(VerificationMap::validate($commentOnly, 'comment.md'))->toContain('comment.md [feature-map] Empty section: How to get to it (user POV).');

    $preconditionsOnly = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($preconditionsOnly, 'preonly.md'))->toContain('preonly.md [feature-map] Driving section must include instructions after Preconditions:.');

    $commentWrappedFenceBefore = "<!--\n```text\nhidden\n-->\n## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($commentWrappedFenceBefore, 'wrapped-before.md'))->toBe([]);

    $commentedOutGotchas = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n## Gotchas\n<!--\n```text\nhidden\n```\n-->\n";
    expect(VerificationMap::validate($commentedOutGotchas, 'commented-gotchas.md'))->toContain('commented-gotchas.md [feature-map] Empty section: Gotchas.');

    $literalCommentInCode = "## Sub-features\nGreeting with `<!--` inline marker.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n```html\n<!-- literal inside visible fence\n```\nRun test.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($literalCommentInCode, 'literal-code.md'))->toBe([]);

    $multilineCodeSpan = "## Sub-features\nUse `line1\nmarker <!-- not a comment\nline3` here.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($multilineCodeSpan, 'multiline-span.md'))->toBe([]);

    $htmlBlockInterruptsCodeSpan = "## Sub-features\nUse `line1\n<!-- starts html block\nline3` here.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($htmlBlockInterruptsCodeSpan, 'html-block-interrupt.md'))->toContain('html-block-interrupt.md [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.');

    $unclosedTickBeforeComment = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun `test.\n## Gotchas\n<!-- hidden -->\n";
    expect(VerificationMap::validate($unclosedTickBeforeComment, 'unclosed-tick.md'))->toContain('unclosed-tick.md [feature-map] Empty section: Gotchas.');

    $htmlBlockHeading = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n<!-- hidden -->## Gotchas\nNone.\n";
    expect(VerificationMap::validate($htmlBlockHeading, 'html-block-heading.md'))
        ->toContain('html-block-heading.md [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.');

    $htmlBlockCloseHeading = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n<!--\nhidden\n-->## Gotchas\nNone.\n";
    expect(VerificationMap::validate($htmlBlockCloseHeading, 'html-block-close.md'))
        ->toContain('html-block-close.md [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.');

    $blockquoteBlankClose = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n> <!-- unclosed\n\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($blockquoteBlankClose, 'blockquote-blank-close.md'))->toBe([]);

    $blockquoteDirectClose = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\n> <!-- unclosed\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($blockquoteDirectClose, 'blockquote-direct-close.md'))->toBe([]);

    $inlineUnclosedComment = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\nRun test.\nText <!-- unclosed\n\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($inlineUnclosedComment, 'inline-unclosed.md'))->toBe([]);
});

it('handles HTML blocks inside lists, blockquotes, fenced code, indented code, and ATX closing hashes', function (): void {
    $accepted = [
        'list-blank.md' => "## Sub-features\n- item\n  <!-- unclosed\n\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'list-no-blank.md' => "## Sub-features\n- item\n  <!-- unclosed\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'list-fake-h2.md' => "## Sub-features\nVisible.\n\n- <!-- unclosed\n  ## Fake\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'list-wrapped-fake.md' => "## Sub-features\nVisible.\n\n- <!--\n  ## Fake\n  -->\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'ordered-list.md' => "## Sub-features\n1. item\n   <!-- unclosed\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'quoted-fence.md' => "## Sub-features\n> ```html\n> <!-- unclosed inside fence\n> ```\n> still quoted\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'list-fence.md' => "## Sub-features\n- item\n  ```html\n  <!-- literal in list fence\n  ```\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'indented-code.md' => "## Sub-features\n    <!-- literal code -->\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'quoted-unclosed-fence.md' => "## Sub-features\n> ```\n> code\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'list-unclosed-fence.md' => "## Sub-features\n- ```\n  code\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'closing-hashes.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas ##\nNone.\n",
        'nested-quote.md' => "## Sub-features\n> > <!-- unclosed\n> visible in outer quote\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
    ];
    foreach ($accepted as $name => $markdown) {
        expect(VerificationMap::validate($markdown, $name))->toBe([]);
    }

    $emptyQuote = "## Sub-features\nGreeting.\n## How to get to it (user POV)\n> <!-- comment -->\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($emptyQuote, 'empty-quote.md'))->toContain('empty-quote.md [feature-map] Empty section: How to get to it (user POV).');

    $emptyList = "## Sub-features\nGreeting.\n## How to get to it (user POV)\n- <!-- hidden -->\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($emptyList, 'empty-list.md'))->toContain('empty-list.md [feature-map] Empty section: How to get to it (user POV).');

    $quotedHtmlHeading = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n> <!-- x -->## Gotchas\nNone.\n";
    expect(VerificationMap::validate($quotedHtmlHeading, 'quoted-html-h2.md'))
        ->toContain('quoted-html-h2.md [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.');
});

it('rejects non-rendering Markdown constructs after Preconditions while allowing autolinks and paragraph text', function (): void {
    $accepted = [
        'autolink-code.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nNo login.\nOpen <https://example.com> and check `<br>`.\n## Gotchas\nNone.\n",
        'para-link-def.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n[ref]: https://example.com\n## Gotchas\nNone.\n",
        'visible-colon-text.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[sample]: choose one option\n## Gotchas\nNone.\n",
        'pre-extra-h2.md' => "## Sub-features\nGreeting.\n\n<pre>\n## Fake heading inside pre\n</pre>\n\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'cross-tag-pre-script.md' => "## Sub-features\nGreeting.\n\n<pre>\n## Fake heading inside pre\n</script>\n\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'custom-html-block.md' => "## Sub-features\nGreeting.\n\n<custom-box>\n## Fake heading inside custom tag\n</custom-box>\n\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'lazy-quote-hr.md' => "## Sub-features\n> Sample quote\nA continuation\n---\n\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'lazy-bullet-hr.md' => "## Sub-features\n- Bullet item\nA continuation\n---\n\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'lazy-ordered-hr.md' => "## Sub-features\n1. Ordered item\nA continuation\n---\n\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'lazy-quote-code-span.md' => "## Sub-features\n> `alpha\nbeta`\n\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'closing-pre-type7.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n</pre>\n## Extra\n\nRun.\n## Gotchas\nNone.\n",
        'undefined-ref-link.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[][missing]\n## Gotchas\nNone.\n",
        'malformed-inline-tag.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n<a h*#ref=\"hi\">\n## Gotchas\nNone.\n",
        'setext-h1-visible.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\nRun\n===\n## Gotchas\nNone.\n",
        'utf8-angstrom-heading.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Ångström\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
    ];
    foreach ($accepted as $name => $markdown) {
        expect(VerificationMap::validate($markdown, $name))->toBe([]);
    }

    $rejected = [
        'div-fake-h2.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\nRun.\n<div>\n## Gotchas\nBody\n</div>\n", 'Required H2 sections'],
        'title-interrupted-by-h2.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[ref]: /docs \"Title\n## Extra\nMore title\"\n\nRun.\n## Gotchas\nNone.\n", 'Required H2 sections'],
        'setext-h2.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n---\n## Gotchas\nNone.\n", 'Required H2 sections'],
        'setext-h1.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n===\n## Gotchas\nNone.\n", 'Driving section must begin with Preconditions:.'],
        'hr.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n---\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'link-def.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[ref]: https://example.com\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'multiline-link-def.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[ref]:\n  https://example.com\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'link-def-multiline-label.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[release\n notes]: /docs\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'link-def-multibyte-label.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[".str_repeat('é', 600)."]: /docs\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'link-def-multiline-title.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[sample]: https://example.com\n  \"Sample title\"\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'link-def-spanning-title.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[sample]: https://example.com\n  \"Line 1\n  Line 2\"\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'empty-atx.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n###\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'empty-tags.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n<div></div>\n<br />\n\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'pi-decl.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n<?xml version=\"1.0\"?>\n<!DOCTYPE html>\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'empty-link.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[]()\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'multiline-empty-link.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[](\n  /docs\n)\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'empty-link-parens.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n[](<https://example.com/a(b)>)\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'multiline-inline-tag.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n<a\nhref=\"/docs\">\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'nbsp-entity.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n&nbsp;\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'whitespace-code-span.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n`   \n   `\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
        'style-block.md' => ["## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n<style>\nbody { color: red; }\n</style>\n## Gotchas\nNone.\n", 'Driving section must include instructions after Preconditions:.'],
    ];
    foreach ($rejected as $name => [$markdown, $expected]) {
        expect(implode("\n", VerificationMap::validate($markdown, $name)))->toContain($expected);
    }

    foreach ([
        'zwsp-entity.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n&ZeroWidthSpace;\n## Gotchas\nNone.\n",
        'zwnj-entity.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n&zwnj;\n## Gotchas\nNone.\n",
        'zwsp-literal.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n\u{200B}\u{FEFF}\n## Gotchas\nNone.\n",
        'zwsp-heading.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with &ZeroWidthSpace;\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'vs16-heading-literal.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with \u{FE0F}\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'vs16-heading-entity.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with &#xFE0F;\nPreconditions:\nRun.\n## Gotchas\nNone.\n",
        'vs16-preconditions-entity.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n&#xFE0F;\n## Gotchas\nNone.\n",
        'bare-combining-mark.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\n\u{0301}\n## Gotchas\nNone.\n",
    ] as $name => $markdown) {
        expect(VerificationMap::validate($markdown, $name))->not->toBe([]);
    }

    $zwjText = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen.\n## Driving it with Pest\nPreconditions:\n\nRun 👨‍👩‍👧 \u{26A0}\u{FE0F} A\u{030A} check.\n## Gotchas\nNone.\n";
    expect(VerificationMap::validate($zwjText, 'zwj-visible.md'))->toBe([]);
});
