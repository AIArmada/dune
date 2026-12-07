<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Input\MarkdownInput;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

final class VerificationMap
{
    /** @return list<string> */
    public static function check(Project $project): array
    {
        if ($project->hasSymlink('verify/feature-map')) {
            return ['verify/feature-map [feature-map] Symlinked feature-map directory.'];
        }
        $mapDir = $project->root.'/verify/feature-map';
        $files = [];
        if (is_dir($mapDir)) {
            $entries = scandir($mapDir);
            if ($entries === false) {
                return ['verify/feature-map [feature-map] Cannot read feature-map directory.'];
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || ! str_ends_with($entry, '.md') || strtolower($entry) === 'readme.md') {
                    continue;
                }
                $candidate = $mapDir.'/'.$entry;
                if (is_file($candidate) || is_link($candidate)) {
                    $files[] = $candidate;
                }
            }
        }
        sort($files, SORT_STRING);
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
        $environment = new Environment;
        $environment->addExtension(new CommonMarkCoreExtension);
        $parser = new MarkdownParser($environment);

        try {
            $lines = iterator_to_array(new MarkdownInput($contents)->getLines());
            $document = $parser->parse($contents);
        } catch (CommonMarkException) {
            return [$path.' [feature-map] Invalid UTF-8 or Markdown feature map.'];
        }

        $headings = [];
        /** @var array<int, list<Node>> $sections */
        $sections = [];
        $index = -1;

        for ($child = $document->firstChild(); $child !== null; $child = $child->next()) {
            if ($child instanceof FencedCode) {
                $start = $child->getStartLine();
                $end = $child->getEndLine();
                $closingLine = $end !== null ? ($lines[$end] ?? '') : '';
                $closingPattern = '/^ {0,3}'.preg_quote($child->getChar(), '/').'{'.$child->getLength().',}[ \t]*$/D';
                if ($start === null || $end === null || $end <= $start || preg_match($closingPattern, $closingLine) !== 1) {
                    return [$path.' [feature-map] Unclosed fenced code block.'];
                }
            }

            if ($child instanceof Heading && $child->getLevel() === 2) {
                $headings[] = trim(self::inlineText($child));
                $index++;
                $sections[$index] = [];

                continue;
            }

            if ($index >= 0) {
                $sections[$index][] = $child;
            }
        }

        if (count($headings) !== 4
            || $headings[0] !== 'Sub-features'
            || $headings[1] !== 'How to get to it (user POV)'
            || preg_match('/^Driving it with \S.*$/Du', $headings[2]) !== 1
            || ! self::hasNonWhitespace(substr($headings[2], strlen('Driving it with ')))
            || $headings[3] !== 'Gotchas') {
            return [$path.' [feature-map] Required H2 sections: Sub-features; How to get to it (user POV); Driving it with <harness>; Gotchas.'];
        }

        $errors = [];
        /** @var array<int, list<Node>> $visibleBySection */
        $visibleBySection = [];
        foreach ($sections as $i => $blocks) {
            $visible = array_values(array_filter($blocks, self::nodeHasVisibleText(...)));
            $visibleBySection[$i] = $visible;
            if ($visible === []) {
                $errors[] = $path.' [feature-map] Empty section: '.$headings[$i].'.';
            }
        }

        $drivingVisible = $visibleBySection[2];
        if ($drivingVisible === []) {
            $errors[] = $path.' [feature-map] Driving section must begin with Preconditions:.';

            return $errors;
        }

        $firstBlock = $drivingVisible[0];
        if (! $firstBlock instanceof Paragraph) {
            $errors[] = $path.' [feature-map] Driving section must begin with Preconditions:.';

            return $errors;
        }

        [$firstLineText, $paragraphHasInstructions] = self::inspectDrivingParagraph($firstBlock);
        if ($firstLineText !== 'Preconditions:') {
            $errors[] = $path.' [feature-map] Driving section must begin with Preconditions:.';
        } elseif (! $paragraphHasInstructions && count($drivingVisible) < 2) {
            $errors[] = $path.' [feature-map] Driving section must include instructions after Preconditions:.';
        }

        return $errors;
    }

    /** @return array{0: string, 1: bool} */
    private static function inspectDrivingParagraph(Paragraph $paragraph): array
    {
        /** @var list<list<Node>> $lines */
        $lines = [[]];
        $lineIndex = 0;
        for ($child = $paragraph->firstChild(); $child !== null; $child = $child->next()) {
            if ($child instanceof Newline) {
                $lineIndex++;
                $lines[$lineIndex] = [];

                continue;
            }
            $lines[$lineIndex][] = $child;
        }

        $firstLineText = '';
        $foundFirst = false;
        $hasInstructions = false;
        foreach ($lines as $nodes) {
            $lineVisible = array_any($nodes, self::nodeHasVisibleText(...));
            if (! $foundFirst) {
                if ($lineVisible) {
                    $firstLineText = trim(implode('', array_map(self::inlineText(...), $nodes)));
                    $foundFirst = true;
                }

                continue;
            }
            if ($lineVisible) {
                $hasInstructions = true;

                break;
            }
        }

        return [$firstLineText, $hasInstructions];
    }

    private static function hasNonWhitespace(string $text): bool
    {
        return (preg_replace('/[\p{Z}\p{C}\p{M}\s\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2800}\x{3164}\x{FFA0}]+/u', '', $text) ?? '') !== '';
    }

    private static function nodeHasVisibleText(Node $node): bool
    {
        if ($node instanceof HtmlBlock || $node instanceof ThematicBreak || $node instanceof HtmlInline || $node instanceof Newline) {
            return false;
        }
        if ($node instanceof FencedCode || $node instanceof IndentedCode || $node instanceof Text || $node instanceof Code) {
            return self::hasNonWhitespace($node->getLiteral());
        }
        for ($child = $node->firstChild(); $child !== null; $child = $child->next()) {
            if (self::nodeHasVisibleText($child)) {
                return true;
            }
        }

        return false;
    }

    private static function inlineText(Node $node): string
    {
        if ($node instanceof Text || $node instanceof Code) {
            return $node->getLiteral();
        }
        if ($node instanceof Newline) {
            return ' ';
        }
        if ($node instanceof HtmlInline) {
            return '';
        }
        $buffer = '';
        for ($child = $node->firstChild(); $child !== null; $child = $child->next()) {
            $buffer .= self::inlineText($child);
        }

        return $buffer;
    }
}
