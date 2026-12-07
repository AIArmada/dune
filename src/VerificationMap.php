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
        $headings = [];
        $sections = [];
        /** @var list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}> $containers */
        $containers = [];
        $fence = '';
        $fenceDepth = 0;
        $htmlBlockDepth = null;
        $htmlBlockEnd = null;
        $inInlineComment = false;
        $codeSpanTicks = 0;
        $codeSpanHasContent = false;
        $inParagraph = false;
        $paragraphLines = 0;
        $expectLinkDefDest = false;
        $expectLinkDefTitle = false;
        $skipUntilLine = -1;
        $index = -1;
        $lines = preg_split('/\R/', $contents) ?: [];
        foreach ($lines as $lineIdx => $line) {
            if ($lineIdx <= $skipUntilLine) {
                continue;
            }
            $prevDepth = count($containers);
            $matched = 0;
            $rest = $line;
            $col = 0;
            $blankInsideList = false;

            for ($i = 0; $i < $prevDepth; $i++) {
                $container = $containers[$i];
                if ($container['kind'] === 'blockquote') {
                    $bq = self::matchBlockquoteMarker($rest, $col);
                    if ($bq === null) {
                        break;
                    }
                    $rest = $bq['rest'];
                    $col = $bq['col'];
                    $matched++;
                } else {
                    if (trim($rest) === '') {
                        $blankInsideList = true;
                        $matched = $prevDepth;

                        break;
                    }
                    $indented = self::consumeLeadingIndent($rest, $col, $container['indent']);
                    if ($indented === null) {
                        break;
                    }
                    $rest = $indented['rest'];
                    $col = $indented['col'];
                    $matched++;
                }
            }

            $lazyContinuation = false;
            if ($matched < $prevDepth) {
                if ($inParagraph && $fence === '' && $htmlBlockEnd === null && self::isLazyContinuation($rest, $col)) {
                    $lazyContinuation = true;
                } else {
                    $containers = array_slice($containers, 0, $matched);
                    $inParagraph = false;
                    $paragraphLines = 0;
                    $codeSpanTicks = 0;
                    $codeSpanHasContent = false;
                    $inInlineComment = false;
                    $expectLinkDefDest = false;
                    $expectLinkDefTitle = false;
                    if ($htmlBlockDepth !== null && $matched < $htmlBlockDepth) {
                        $htmlBlockDepth = null;
                        $htmlBlockEnd = null;
                    }
                    if ($fence !== '' && $matched < $fenceDepth) {
                        $fence = '';
                    }
                }
            }

            $depth = count($containers);
            if ($fence !== '' && $fenceDepth === $depth) {
                if (! $blankInsideList && preg_match('/^ {0,3}(\x60{3,}|~{3,})[ \t]*$/D', $rest, $match) === 1 && $match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence)) {
                    $fence = '';

                    continue;
                }
                if ($index >= 0 && trim($rest) !== '') {
                    $sections[$index][] = $depth === 0 ? trim($rest) : '> '.trim($rest);
                }

                continue;
            }

            if ($htmlBlockEnd !== null && $htmlBlockDepth === $depth) {
                if ($htmlBlockEnd === '') {
                    if (! $blankInsideList && trim($rest) !== '') {
                        continue;
                    }
                    $htmlBlockDepth = null;
                    $htmlBlockEnd = null;
                } else {
                    if (! $blankInsideList && self::htmlBlockEndsOnLine($rest, $htmlBlockEnd)) {
                        $htmlBlockDepth = null;
                        $htmlBlockEnd = null;
                    }

                    continue;
                }
            }

            if ($blankInsideList || trim($rest) === '') {
                $inParagraph = false;
                $paragraphLines = 0;
                $codeSpanTicks = 0;
                $codeSpanHasContent = false;
                $inInlineComment = false;
                $expectLinkDefDest = false;
                $expectLinkDefTitle = false;

                continue;
            }

            if ($codeSpanTicks > 0) {
                $closePos = self::findClosingBackticks($rest, 0, $codeSpanTicks);
                if ($closePos === null) {
                    $trimmedLine = trim($rest);
                    if ($trimmedLine !== '') {
                        $codeSpanHasContent = true;
                        if ($index >= 0) {
                            $sections[$index][] = $depth === 0 ? $trimmedLine : '> '.$trimmedLine;
                            if ($inParagraph) {
                                $paragraphLines++;
                            }
                        }
                    }

                    continue;
                }
                $spanBeforeClose = substr($rest, 0, $closePos);
                if (trim($spanBeforeClose) !== '') {
                    $codeSpanHasContent = true;
                }
                $endSpan = $closePos + $codeSpanTicks;
                $tail = substr($rest, $endSpan);
                $closedHasContent = $codeSpanHasContent;
                $codeSpanTicks = 0;
                $codeSpanHasContent = false;
                $visible = self::stripInlineHtmlComments($tail, $inInlineComment, $lines, $lineIdx, $codeSpanTicks, $containers, $codeSpanHasContent);
                if ($index >= 0 && ($closedHasContent || self::hasVisibleInlineText($visible))) {
                    $combined = trim($spanBeforeClose.$visible);
                    $entry = $combined !== '' ? $combined : '`';
                    $sections[$index][] = $depth === 0 ? $entry : '> '.$entry;
                    if ($inParagraph) {
                        $paragraphLines++;
                    }
                }

                continue;
            }

            if ($inInlineComment) {
                $visible = self::stripInlineHtmlComments($rest, $inInlineComment, $lines, $lineIdx, $codeSpanTicks, $containers, $codeSpanHasContent);
                if ($index >= 0 && self::hasVisibleInlineText($visible)) {
                    $sections[$index][] = $depth === 0 ? trim($visible) : '> '.trim($visible);
                    if ($inParagraph) {
                        $paragraphLines++;
                    }
                }

                continue;
            }

            if ($expectLinkDefDest) {
                $expectLinkDefDest = false;
                $destResult = self::parseLinkDefDestinationAndOptionalTitle($rest, $lines, $lineIdx, $containers);
                if ($destResult !== null) {
                    $expectLinkDefTitle = ! $destResult['hasTitle'];
                    $skipUntilLine = $destResult['endLine'];

                    continue;
                }
            }

            if ($expectLinkDefTitle) {
                $expectLinkDefTitle = false;
                $titleInput = ltrim($rest, " \t");
                $titleEnd = $titleInput !== '' ? self::findMultilineLinkTitleEnd($titleInput, $lines, $lineIdx, $containers) : null;
                if ($titleEnd !== null) {
                    $skipUntilLine = $titleEnd;

                    continue;
                }
            }

            if (! $lazyContinuation) {
                if ($depth === 0 && $inParagraph && preg_match('/^ {0,3}(=+|-+)[ \t]*$/D', $rest, $setext) === 1) {
                    $inParagraph = false;
                    $popped = [];
                    if ($index >= 0 && $paragraphLines > 0) {
                        $popped = array_splice($sections[$index], -$paragraphLines);
                    }
                    $paragraphLines = 0;
                    if ($setext[1][0] === '-' && $popped !== []) {
                        $headings[] = trim(implode(' ', $popped));
                        $index++;
                        $sections[$index] = [];
                    }

                    continue;
                }

                while (trim($rest) !== '') {
                    $bq = self::matchBlockquoteMarker($rest, $col);
                    if ($bq !== null) {
                        $containers[] = ['kind' => 'blockquote'];
                        $rest = $bq['rest'];
                        $col = $bq['col'];
                        $inParagraph = false;
                        $paragraphLines = 0;

                        continue;
                    }
                    $list = self::matchListMarker($rest, $col, $inParagraph);
                    if ($list !== null) {
                        $containers[] = ['kind' => 'list', 'indent' => $list['indent']];
                        $rest = $list['rest'];
                        $col = $list['col'];
                        $inParagraph = false;
                        $paragraphLines = 0;

                        continue;
                    }

                    break;
                }

                $depth = count($containers);
                if (trim($rest) === '') {
                    continue;
                }

                if (! $inParagraph && self::leadingIndentWidth($rest, $col) >= 4) {
                    if ($index >= 0) {
                        $sections[$index][] = $depth === 0 ? trim($rest) : '> '.trim($rest);
                    }

                    continue;
                }

                if (preg_match('/^ {0,3}(\x60{3,})[^\x60]*$/D', $rest, $match) === 1 || preg_match('/^ {0,3}(~{3,})/', $rest, $match) === 1) {
                    $fence = $match[1];
                    $fenceDepth = $depth;
                    $inParagraph = false;
                    $paragraphLines = 0;

                    continue;
                }

                if (self::isThematicBreak($rest)) {
                    $inParagraph = false;
                    $paragraphLines = 0;

                    continue;
                }

                if (! $inParagraph) {
                    $linkDef = self::parseLinkReferenceDefinitionLine($rest, $lines, $lineIdx, $containers);
                    if ($linkDef !== null) {
                        $expectLinkDefDest = $linkDef['status'] === 'expect_dest';
                        $expectLinkDefTitle = $linkDef['status'] === 'expect_title';
                        $skipUntilLine = $linkDef['endLine'];
                        $inParagraph = false;
                        $paragraphLines = 0;

                        continue;
                    }
                }

                $htmlEnd = self::htmlBlockEndMarker($rest, $inParagraph);
                if ($htmlEnd !== null) {
                    $inParagraph = false;
                    $paragraphLines = 0;
                    if ($htmlEnd === '' || ! self::htmlBlockEndsOnLine($rest, $htmlEnd)) {
                        $htmlBlockDepth = $depth;
                        $htmlBlockEnd = $htmlEnd;
                    }

                    continue;
                }
            }

            $visible = self::stripInlineHtmlComments($rest, $inInlineComment, $lines, $lineIdx, $codeSpanTicks, $containers, $codeSpanHasContent);
            if ($depth === 0 && preg_match('/^ {0,3}##[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/D', $visible, $match) === 1) {
                $headings[] = $match[1];
                $index++;
                $sections[$index] = [];
                $inParagraph = false;
                $paragraphLines = 0;

                continue;
            }
            if (! $lazyContinuation && preg_match('/^ {0,3}#{1,6}(?:[ \t]+#+)?[ \t]*$/D', $visible) === 1) {
                $inParagraph = false;
                $paragraphLines = 0;

                continue;
            }
            if (! $lazyContinuation && preg_match('/^ {0,3}#{1,6}[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/D', $visible, $headingMatch) === 1) {
                $inParagraph = false;
                $paragraphLines = 0;
                if ($index >= 0 && self::hasVisibleInlineText($headingMatch[1])) {
                    $sections[$index][] = $depth === 0 ? trim($visible) : '> '.trim($visible);
                }

                continue;
            }
            if (! $inParagraph) {
                $paragraphLines = 0;
            }
            $inParagraph = true;
            if ($index >= 0 && self::hasVisibleInlineText($visible)) {
                $sections[$index][] = $depth === 0 ? trim($visible) : '> '.trim($visible);
                $paragraphLines++;
            }
        }
        if ($fence !== '' && $fenceDepth === 0) {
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
        } elseif (count($sections[2]) < 2) {
            $errors[] = $path.' [feature-map] Driving section must include instructions after Preconditions:.';
        }

        return $errors;
    }

    private static function htmlBlockEndMarker(string $line, bool $inParagraph = false): ?string
    {
        if (preg_match('/^ {0,3}<(?:pre|script|style|textarea)(?:[ \t>]|$)/i', $line) === 1) {
            return '__TYPE1__';
        }
        if (preg_match('/^ {0,3}<!--/', $line) === 1) {
            return '-->';
        }
        if (preg_match('/^ {0,3}<\?/', $line) === 1) {
            return '?>';
        }
        if (preg_match('/^ {0,3}<!\[CDATA\[/', $line) === 1) {
            return ']]>';
        }
        if (preg_match('/^ {0,3}<![A-Za-z]/', $line) === 1) {
            return '>';
        }
        if (preg_match('/^ {0,3}<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h1|h2|h3|h4|h5|h6|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:[ \t]|$|\/>|>)/i', $line) === 1) {
            return '';
        }
        if (! $inParagraph && (
            preg_match('/^ {0,3}<(?!(?:pre|script|style|textarea)(?:[ \t\/>]|$))[A-Za-z][A-Za-z0-9-]*(?:[ \t]+[A-Za-z_:][A-Za-z0-9_.:-]*(?:[ \t]*=[ \t]*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*[ \t]*\/?>[ \t]*$/Di', $line) === 1
            || preg_match('/^ {0,3}<\/(?!(?:pre|script|style|textarea)[ \t]*>)[A-Za-z][A-Za-z0-9-]*[ \t]*>[ \t]*$/Di', $line) === 1
        )) {
            return '';
        }

        return null;
    }

    private static function htmlBlockEndsOnLine(string $line, string $endMarker): bool
    {
        if ($endMarker === '__TYPE1__') {
            return preg_match('/<\/(?:pre|script|style|textarea)>/i', $line) === 1;
        }

        return stripos($line, $endMarker) !== false;
    }

    private static function isLazyContinuation(string $rest, int $col): bool
    {
        if (trim($rest) === '') {
            return false;
        }
        if (self::matchBlockquoteMarker($rest, $col) !== null) {
            return false;
        }
        if (self::matchListMarker($rest, $col, true) !== null) {
            return false;
        }
        if (preg_match('/^ {0,3}#{1,6}(?:[ \t]|$)/D', $rest) === 1) {
            return false;
        }
        if (preg_match('/^ {0,3}(?:\x60{3,}|~{3,})/', $rest) === 1) {
            return false;
        }
        if (self::isThematicBreak($rest)) {
            return false;
        }

        return self::htmlBlockEndMarker($rest, true) === null;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     * @return array{status: string, endLine: int}|null
     */
    private static function parseLinkReferenceDefinitionLine(string $rest, array $lines, int $lineIdx, array $containers): ?array
    {
        $afterLabel = self::parseLinkLabelPrefix($rest);
        if ($afterLabel === null) {
            return null;
        }
        if (trim($afterLabel) === '') {
            $nextRest = self::containerLineRest($lines[$lineIdx + 1] ?? null, $containers);
            if ($nextRest === null || trim($nextRest) === '' || self::parseLinkDefDestinationAndOptionalTitle($nextRest, $lines, $lineIdx + 1, $containers) === null) {
                return null;
            }

            return ['status' => 'expect_dest', 'endLine' => $lineIdx];
        }
        $parsed = self::parseLinkDefDestinationAndOptionalTitle($afterLabel, $lines, $lineIdx, $containers);
        if ($parsed === null) {
            return null;
        }

        return ['status' => $parsed['hasTitle'] ? 'done' : 'expect_title', 'endLine' => $parsed['endLine']];
    }

    private static function parseLinkLabelPrefix(string $line): ?string
    {
        $length = strlen($line);
        $pos = 0;
        $spaces = 0;
        while ($pos < $length && $line[$pos] === ' ' && $spaces < 3) {
            $pos++;
            $spaces++;
        }
        if ($pos >= $length || $line[$pos] !== '[') {
            return null;
        }
        $pos++;
        $labelStart = $pos;
        $nonSpace = false;
        $closed = false;
        while ($pos < $length && ($pos - $labelStart) <= 999) {
            $ch = $line[$pos];
            if ($ch === '\\' && $pos + 1 < $length) {
                $nonSpace = true;
                $pos += 2;

                continue;
            }
            if ($ch === '[') {
                return null;
            }
            if ($ch === ']') {
                $closed = true;
                $pos++;

                break;
            }
            if ($ch !== ' ' && $ch !== "\t") {
                $nonSpace = true;
            }
            $pos++;
        }
        if (! $closed || ! $nonSpace || $pos >= $length || $line[$pos] !== ':') {
            return null;
        }

        return ltrim(substr($line, $pos + 1), " \t");
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     * @return array{hasTitle: bool, endLine: int}|null
     */
    private static function parseLinkDefDestinationAndOptionalTitle(string $text, array $lines, int $lineIdx, array $containers): ?array
    {
        $trimmed = ltrim($text, " \t");
        if ($trimmed === '') {
            return null;
        }
        $dest = self::parseLinkDestination($trimmed);
        if ($dest === null) {
            return null;
        }
        $tail = $dest['rest'];
        if (trim($tail) === '') {
            return ['hasTitle' => false, 'endLine' => $lineIdx];
        }
        if ($tail[0] !== ' ' && $tail[0] !== "\t") {
            return null;
        }
        $titleInput = ltrim($tail, " \t");
        $titleEnd = self::findMultilineLinkTitleEnd($titleInput, $lines, $lineIdx, $containers);
        if ($titleEnd === null) {
            return null;
        }

        return ['hasTitle' => true, 'endLine' => $titleEnd];
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     */
    private static function findMultilineLinkTitleEnd(string $firstText, array $lines, int $startIdx, array $containers): ?int
    {
        if ($firstText === '') {
            return null;
        }
        $open = $firstText[0];
        $close = match ($open) {
            '"' => '"',
            "'" => "'",
            '(' => ')',
            default => null,
        };
        if ($close === null) {
            return null;
        }
        $j = $startIdx;
        $text = $firstText;
        $pos = 1;
        while (true) {
            $length = strlen($text);
            while ($pos < $length) {
                $ch = $text[$pos];
                if ($ch === '\\' && $pos + 1 < $length) {
                    $pos += 2;

                    continue;
                }
                if ($open === '(' && $ch === '(') {
                    return null;
                }
                if ($ch === $close) {
                    return trim(substr($text, $pos + 1)) === '' ? $j : null;
                }
                $pos++;
            }
            $j++;
            $nextRest = self::containerLineRest($lines[$j] ?? null, $containers);
            if ($nextRest === null || trim($nextRest) === '') {
                return null;
            }
            $text = $nextRest;
            $pos = 0;
        }
    }

    /** @return array{rest: string}|null */
    private static function parseLinkDestination(string $text): ?array
    {
        $length = strlen($text);
        if ($length === 0) {
            return null;
        }
        if ($text[0] === '<') {
            $pos = 1;
            while ($pos < $length) {
                $ch = $text[$pos];
                if ($ch === '\\' && $pos + 1 < $length) {
                    $pos += 2;

                    continue;
                }
                if ($ch === '<' || $ch === "\r" || $ch === "\n") {
                    return null;
                }
                if ($ch === '>') {
                    return ['rest' => substr($text, $pos + 1)];
                }
                $pos++;
            }

            return null;
        }
        $pos = 0;
        $parens = 0;
        while ($pos < $length) {
            $ch = $text[$pos];
            $ord = ord($ch[0]);
            if ($ord <= 32 || $ord === 127) {
                break;
            }
            if ($ch === '\\' && $pos + 1 < $length) {
                $nextOrd = ord($text[$pos + 1]);
                if ($nextOrd <= 32 || $nextOrd === 127) {
                    break;
                }
                $pos += 2;

                continue;
            }
            if ($ch === '(') {
                $parens++;
            } elseif ($ch === ')') {
                if ($parens === 0) {
                    break;
                }
                $parens--;
            }
            $pos++;
        }
        if ($pos === 0 || $parens !== 0) {
            return null;
        }

        return ['rest' => substr($text, $pos)];
    }

    private static function parseLinkTitle(string $text): ?string
    {
        if ($text === '') {
            return null;
        }
        $open = $text[0];
        $close = match ($open) {
            '"' => '"',
            "'" => "'",
            '(' => ')',
            default => null,
        };
        if ($close === null) {
            return null;
        }
        $length = strlen($text);
        $pos = 1;
        while ($pos < $length) {
            $ch = $text[$pos];
            if ($ch === '\\' && $pos + 1 < $length) {
                $pos += 2;

                continue;
            }
            if ($open === '(' && $ch === '(') {
                return null;
            }
            if ($ch === $close) {
                return substr($text, $pos + 1);
            }
            $pos++;
        }

        return null;
    }

    /** @param list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}> $containers */
    private static function containerLineRest(?string $line, array $containers): ?string
    {
        if ($line === null) {
            return null;
        }
        $rest = $line;
        $col = 0;
        foreach ($containers as $container) {
            if ($container['kind'] === 'blockquote') {
                $bq = self::matchBlockquoteMarker($rest, $col);
                if ($bq === null) {
                    return null;
                }
                $rest = $bq['rest'];
                $col = $bq['col'];
            } else {
                if (trim($rest) === '') {
                    return null;
                }
                $indented = self::consumeLeadingIndent($rest, $col, $container['indent']);
                if ($indented === null) {
                    return null;
                }
                $rest = $indented['rest'];
                $col = $indented['col'];
            }
        }

        return $rest;
    }

    private static function hasVisibleInlineText(string $text): bool
    {
        $cursor = 0;
        $length = strlen($text);
        while ($cursor < $length) {
            $char = $text[$cursor];
            if ($char === ' ' || $char === "\t") {
                $cursor++;

                continue;
            }
            if ($char === '`') {
                $ticks = strspn($text, '`', $cursor);
                $close = self::findClosingBackticks($text, $cursor + $ticks, $ticks);
                if ($close === null) {
                    return true;
                }
                if (trim(substr($text, $cursor + $ticks, $close - ($cursor + $ticks))) !== '') {
                    return true;
                }
                $cursor = $close + $ticks;

                continue;
            }
            $slice = substr($text, $cursor);
            if ($char === '<' && (preg_match('/^<(?:[A-Za-z][A-Za-z0-9-]*(?:[ \t]+[^<>]*)?\/?|\/[A-Za-z][A-Za-z0-9-]*[ \t]*)>/', $slice, $match) === 1
                || preg_match('/^<\?.*?\?>/', $slice, $match) === 1
                || preg_match('/^<![A-Za-z][^>]*>/', $slice, $match) === 1)) {
                $cursor += strlen($match[0]);

                continue;
            }
            if ($char === '[') {
                $emptyLinkLen = self::matchEmptyLinkLength($slice);
                if ($emptyLinkLen !== null) {
                    $cursor += $emptyLinkLen;

                    continue;
                }
            }

            return true;
        }

        return false;
    }

    private static function matchEmptyLinkLength(string $slice): ?int
    {
        if (preg_match('/^\[[ \t]*\]\[[^\]\r\n]*\]/', $slice, $match) === 1) {
            return strlen($match[0]);
        }
        if (preg_match('/^\[[ \t]*\]\(/', $slice, $prefix) !== 1) {
            return null;
        }
        $afterPrefix = substr($slice, strlen($prefix[0]));
        $trimmed = ltrim($afterPrefix, " \t");
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed[0] === ')') {
            return strlen($slice) - strlen($trimmed) + 1;
        }
        $dest = self::parseLinkDestination($trimmed);
        if ($dest === null) {
            return null;
        }
        $afterDest = $dest['rest'];
        $afterDestTrimmed = ltrim($afterDest, " \t");
        if ($afterDestTrimmed === '') {
            return null;
        }
        if ($afterDestTrimmed[0] === ')') {
            return strlen($slice) - strlen($afterDestTrimmed) + 1;
        }
        if ($afterDest[0] !== ' ' && $afterDest[0] !== "\t") {
            return null;
        }
        $afterTitle = self::parseLinkTitle($afterDestTrimmed);
        if ($afterTitle === null) {
            return null;
        }
        $afterTitleTrimmed = ltrim($afterTitle, " \t");
        if ($afterTitleTrimmed === '' || $afterTitleTrimmed[0] !== ')') {
            return null;
        }

        return strlen($slice) - strlen($afterTitleTrimmed) + 1;
    }

    private static function isThematicBreak(string $line): bool
    {
        return preg_match('/^ {0,3}(?:(\*[ \t]*){3,}|(-[ \t]*){3,}|(_[ \t]*){3,})$/D', $line) === 1;
    }

    private static function leadingIndentWidth(string $text, int $startCol): int
    {
        $col = $startCol;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($ch === ' ') {
                $col++;
            } elseif ($ch === "\t") {
                $col += 4 - ($col % 4);
            } else {
                break;
            }
        }

        return $col - $startCol;
    }

    /** @return array{rest: string, col: int}|null */
    private static function consumeLeadingIndent(string $text, int $startCol, int $requiredSpaces): ?array
    {
        if ($requiredSpaces <= 0) {
            return ['rest' => $text, 'col' => $startCol];
        }
        $col = $startCol;
        $target = $startCol + $requiredSpaces;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($ch === ' ') {
                $col++;
                if ($col >= $target) {
                    return ['rest' => substr($text, $i + 1), 'col' => $col];
                }
            } elseif ($ch === "\t") {
                $tabWidth = 4 - ($col % 4);
                $col += $tabWidth;
                if ($col >= $target) {
                    $leftover = $col - $target;

                    return ['rest' => str_repeat(' ', $leftover).substr($text, $i + 1), 'col' => $target];
                }
            } else {
                return null;
            }
        }

        return null;
    }

    /** @return array{rest: string, col: int}|null */
    private static function matchBlockquoteMarker(string $text, int $startCol): ?array
    {
        $length = strlen($text);
        $col = $startCol;
        $i = 0;
        while ($i < $length && $text[$i] === ' ' && ($col - $startCol) < 3) {
            $col++;
            $i++;
        }
        if ($i >= $length || $text[$i] !== '>') {
            return null;
        }
        $gtCol = $col + 1;
        $after = substr($text, $i + 1);
        if (str_starts_with($after, ' ')) {
            return ['rest' => substr($after, 1), 'col' => $gtCol + 1];
        }
        if (str_starts_with($after, "\t")) {
            $spaces = 4 - ($gtCol % 4);

            return ['rest' => str_repeat(' ', $spaces - 1).substr($after, 1), 'col' => $gtCol + 1];
        }

        return ['rest' => $after, 'col' => $gtCol];
    }

    /** @return array{rest: string, col: int, indent: int}|null */
    private static function matchListMarker(string $text, int $startCol, bool $inParagraph): ?array
    {
        if (self::isThematicBreak($text)) {
            return null;
        }
        $length = strlen($text);
        $indentBefore = 0;
        $col = $startCol;
        $i = 0;
        while ($i < $length && $text[$i] === ' ' && $indentBefore < 3) {
            $indentBefore++;
            $col++;
            $i++;
        }
        $slice = substr($text, $i);
        if (preg_match('/^([-*+])(.*)$/D', $slice, $match) === 1) {
            $markerLen = 1;
            $orderedNumber = null;
            $afterMarker = $match[2];
        } elseif (preg_match('/^(\d{1,9})([.)])(.*)$/D', $slice, $match) === 1) {
            $markerLen = strlen($match[1]) + 1;
            $orderedNumber = $match[1];
            $afterMarker = $match[3];
        } else {
            return null;
        }

        $afterCol = $col + $markerLen;
        $wsWidth = self::leadingIndentWidth($afterMarker, $afterCol);
        if ($afterMarker !== '' && $wsWidth === 0) {
            return null;
        }
        $trimmedAfter = ltrim($afterMarker, " \t");
        if ($inParagraph && ($trimmedAfter === '' || ($orderedNumber !== null && $orderedNumber !== '1'))) {
            return null;
        }
        if ($trimmedAfter === '') {
            return [
                'rest' => '',
                'col' => $afterCol + 1,
                'indent' => $indentBefore + $markerLen + 1,
            ];
        }
        if ($wsWidth >= 5) {
            return [
                'rest' => str_repeat(' ', $wsWidth - 1).$trimmedAfter,
                'col' => $afterCol + 1,
                'indent' => $indentBefore + $markerLen + 1,
            ];
        }

        return [
            'rest' => $trimmedAfter,
            'col' => $afterCol + $wsWidth,
            'indent' => $indentBefore + $markerLen + $wsWidth,
        ];
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     */
    private static function stripInlineHtmlComments(string $line, bool &$inComment, array $lines, int $lineIdx, int &$codeSpanTicks, array $containers, bool &$codeSpanHasContent): string
    {
        $result = '';
        $cursor = 0;
        $length = strlen($line);
        while ($cursor < $length) {
            if ($inComment) {
                $end = strpos($line, '-->', $cursor);
                if ($end === false) {
                    return $result;
                }
                $cursor = $end + 3;
                $inComment = false;

                continue;
            }
            $start = strpos($line, '<!--', $cursor);
            $tick = strpos($line, '`', $cursor);
            if ($tick !== false && ($start === false || $tick < $start)) {
                $result .= substr($line, $cursor, $tick - $cursor);
                $tickCount = strspn($line, '`', $tick);
                $closePos = self::findClosingBackticks($line, $tick + $tickCount, $tickCount);
                if ($closePos !== null) {
                    $endSpan = $closePos + $tickCount;
                    $result .= substr($line, $tick, $endSpan - $tick);
                    $cursor = $endSpan;
                } elseif (self::hasClosingBackticksInParagraph($lines, $lineIdx + 1, $tickCount, $containers)) {
                    $codeSpanTicks = $tickCount;
                    $codeSpanHasContent = trim(substr($line, $tick + $tickCount)) !== '';

                    break;
                } else {
                    $result .= substr($line, $tick, $tickCount);
                    $cursor = $tick + $tickCount;
                }

                continue;
            }
            if ($start === false) {
                $result .= substr($line, $cursor);

                break;
            }
            $result .= substr($line, $cursor, $start - $cursor);
            $end = strpos($line, '-->', $start + 4);
            if ($end === false) {
                if (self::hasClosingInlineCommentInParagraph($lines, $lineIdx + 1, $containers)) {
                    $inComment = true;

                    break;
                }
                $result .= '<!--';
                $cursor = $start + 4;

                continue;
            }
            $cursor = $end + 3;
        }

        return $result;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     */
    private static function hasClosingInlineCommentInParagraph(array $lines, int $startLine, array $containers): bool
    {
        $total = count($lines);
        for ($i = $startLine; $i < $total; $i++) {
            $next = self::paragraphContinuationContent($lines[$i], $containers);
            if ($next === null) {
                return false;
            }
            if (str_contains($next, '-->')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}>  $containers
     */
    private static function hasClosingBackticksInParagraph(array $lines, int $startLine, int $count, array $containers): bool
    {
        $total = count($lines);
        for ($i = $startLine; $i < $total; $i++) {
            $next = self::paragraphContinuationContent($lines[$i], $containers);
            if ($next === null) {
                return false;
            }
            if (self::findClosingBackticks($next, 0, $count) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{kind: 'blockquote'}|array{kind: 'list', indent: int}> $containers */
    private static function paragraphContinuationContent(string $line, array $containers): ?string
    {
        $rest = $line;
        $col = 0;
        $lazy = false;
        foreach ($containers as $container) {
            if ($container['kind'] === 'blockquote') {
                $bq = self::matchBlockquoteMarker($rest, $col);
                if ($bq === null) {
                    $lazy = true;

                    break;
                }
                $rest = $bq['rest'];
                $col = $bq['col'];
            } else {
                if (trim($rest) === '') {
                    return null;
                }
                $indented = self::consumeLeadingIndent($rest, $col, $container['indent']);
                if ($indented === null) {
                    $lazy = true;

                    break;
                }
                $rest = $indented['rest'];
                $col = $indented['col'];
            }
        }
        if (trim($rest) === ''
            || preg_match('/^ {0,3}(?:#{1,6}(?:[ \t]|$)|\x60{3,}|~{3,}|<!--|>)/D', $rest) === 1
            || self::isThematicBreak($rest)
            || self::matchListMarker($rest, $col, true) !== null
            || self::htmlBlockEndMarker($rest, true) !== null
            || (! $lazy && preg_match('/^ {0,3}(?:=+|-+)[ \t]*$/D', $rest) === 1)) {
            return null;
        }

        return $rest;
    }

    private static function findClosingBackticks(string $line, int $offset, int $count): ?int
    {
        $needle = str_repeat('`', $count);
        $length = strlen($line);
        while ($offset < $length) {
            $pos = strpos($line, $needle, $offset);
            if ($pos === false) {
                return null;
            }
            $run = strspn($line, '`', $pos);
            if ($run === $count) {
                return $pos;
            }
            $offset = $pos + $run;
        }

        return null;
    }
}
