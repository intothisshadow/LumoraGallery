<?php
declare(strict_types=1);
/**
 * Lumora Gallery — README Viewer Service
 *
 * Finds and renders the README of an installed theme or plugin. The file comes
 * from a third-party package and is untrusted: the Markdown renderer only ever
 * adds its own fixed set of tags around escaped text, so raw HTML in the file
 * is shown as text. Images are rendered as links, so opening a README makes no
 * request to another server.
 *
 * @package    LumoraGallery
 * @subpackage Admin
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.26.0
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class ReadmeService
{
    /** File names looked for, in order of preference (matched case-insensitively). */
    private const FILENAMES = ['readme.md', 'readme.txt', 'readme'];

    private const MAX_BYTES = 524_288;

    private const MAX_DEPTH = 6;

    private const LIST_ITEM = '/^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/';

    /**
     * Render the README found directly inside $dir, or null when there is none.
     */
    public static function renderForDirectory(string $dir): ?string
    {
        $path = self::find($dir);
        if ($path === null) {
            return null;
        }

        // find() only returns a README resolved to a direct child of $dir.
        /** @psalm-suppress TaintedInput */
        $text = file_get_contents($path, false, null, 0, self::MAX_BYTES);
        if ($text === false || trim($text) === '') {
            return null;
        }

        return str_ends_with(strtolower($path), '.md')
            ? self::renderMarkdown($text)
            : '<pre class="lum-readme__plain">' . self::esc($text) . '</pre>';
    }

    /**
     * Return the path of the README directly inside $dir. A symlink that leads
     * outside the folder is ignored.
     */
    public static function find(string $dir): ?string
    {
        $root = realpath($dir);
        if ($root === false || !is_dir($root)) {
            return null;
        }

        $found = [];
        // $dir is an installed theme's or plugin's folder.
        /** @psalm-suppress TaintedInput */
        $entries = scandir($root) ?: [];
        foreach ($entries as $entry) {
            $rank = array_search(strtolower($entry), self::FILENAMES, true);
            if ($rank === false) {
                continue;
            }
            $real = realpath($root . DIRECTORY_SEPARATOR . $entry);
            if ($real === false || !is_file($real) || !is_readable($real) || dirname($real) !== $root) {
                continue;
            }
            $found[$rank] = $real;
        }
        ksort($found);

        return $found === [] ? null : reset($found);
    }

    /**
     * Render a safe subset of Markdown. Headings start at h3 so they sit below
     * the h2 title of the panel that holds them.
     */
    public static function renderMarkdown(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r", "\0", "\t"], ["\n", "\n", '', '    '], $markdown);
        $markdown = (string) preg_replace('/^\xEF\xBB\xBF/', '', $markdown);
        // Replace invalid UTF-8 so the patterns below cannot fail on it.
        $markdown = htmlspecialchars_decode(htmlspecialchars($markdown, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);

        return self::blocks(explode("\n", $markdown), 0);
    }

    /** @param list<string> $lines */
    private static function blocks(array $lines, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '<p>' . self::esc(implode("\n", $lines)) . '</p>';
        }

        $html  = '';
        $count = count($lines);
        $i     = 0;

        while ($i < $count) {
            $line = $lines[$i];
            $trim = trim($line);

            if ($trim === '') {
                $i++;
                continue;
            }

            if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1];
                $code  = [];
                $indent = strlen($line) - strlen(ltrim($line));
                for ($i++; $i < $count && !str_starts_with(ltrim($lines[$i]), $fence); $i++) {
                    $code[] = (string) preg_replace('/^ {0,' . $indent . '}/', '', $lines[$i]);
                }
                $i++;
                $html .= '<pre><code>' . self::esc(implode("\n", $code)) . '</code></pre>';
                continue;
            }

            if (str_starts_with($trim, '<!--')) {
                while ($i < $count && !str_contains($lines[$i], '-->')) {
                    $i++;
                }
                $i++;
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.*?)(?:\s+#+)?$/', $trim, $m)) {
                $level = min(6, strlen($m[1]) + 2);
                $html .= "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                $i++;
                continue;
            }

            if (preg_match('/^([-*_])(\s*\1){2,}$/', $trim)) {
                $html .= '<hr>';
                $i++;
                continue;
            }

            if (str_starts_with($trim, '>')) {
                $quote = [];
                for (; $i < $count && str_starts_with(ltrim($lines[$i]), '>'); $i++) {
                    $quote[] = (string) preg_replace('/^\s*> ?/', '', $lines[$i]);
                }
                $html .= '<blockquote>' . self::blocks($quote, $depth + 1) . '</blockquote>';
                continue;
            }

            if (self::startsTable($lines, $i)) {
                $html .= self::table($lines, $i);
                continue;
            }

            if (preg_match(self::LIST_ITEM, $line)) {
                $html .= self::listBlock($lines, $i, $depth);
                continue;
            }

            $paragraph = [$trim];
            for ($i++; $i < $count && !self::startsBlock($lines, $i); $i++) {
                $paragraph[] = trim($lines[$i]);
            }
            $html .= '<p>' . self::inline(implode(' ', $paragraph)) . '</p>';
        }

        return $html;
    }

    /** @param list<string> $lines */
    private static function startsBlock(array $lines, int $i): bool
    {
        $trim = trim($lines[$i]);

        return $trim === ''
            || preg_match('/^(#{1,6}\s|>|`{3}|~{3}|<!--)/', $trim) === 1
            || preg_match(self::LIST_ITEM, $lines[$i]) === 1
            || self::startsTable($lines, $i);
    }

    /** @param list<string> $lines */
    private static function startsTable(array $lines, int $i): bool
    {
        $next = trim($lines[$i + 1] ?? '');

        return str_contains($lines[$i], '|')
            && str_contains($next, '-')
            && str_contains($next, '|')
            && preg_match('/^[|:\- ]+$/', $next) === 1;
    }

    /** @param list<string> $lines */
    private static function table(array $lines, int &$i): string
    {
        $cells = static function (string $row): array {
            $row = (string) preg_replace('/^\||(?<!\\\\)\|$/', '', trim($row));
            return array_map(
                static fn(string $c): string => trim(str_replace('\\|', '|', $c)),
                preg_split('/(?<!\\\\)\|/', $row) ?: []
            );
        };

        $head = $cells($lines[$i]);
        $html = '<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr>';
        foreach ($head as $cell) {
            $html .= '<th>' . self::inline($cell) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        for ($i += 2; $i < count($lines) && str_contains($lines[$i], '|'); $i++) {
            $row   = $cells($lines[$i]);
            $html .= '<tr>';
            for ($c = 0, $n = count($head); $c < $n; $c++) {
                $html .= '<td>' . self::inline($row[$c] ?? '') . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /**
     * One list, including the nested blocks indented under each item.
     *
     * @param list<string> $lines
     */
    private static function listBlock(array $lines, int &$i, int $depth): string
    {
        preg_match(self::LIST_ITEM, $lines[$i], $first);
        $indent = strlen($first[1]);
        $tag    = ctype_digit($first[2][0]) ? 'ol' : 'ul';
        $count  = count($lines);
        $html   = '';

        while ($i < $count
            && preg_match(self::LIST_ITEM, $lines[$i], $m)
            && strlen($m[1]) === $indent
            && (ctype_digit($m[2][0]) ? 'ol' : 'ul') === $tag
        ) {
            $text  = [trim($m[3])];
            $child = [];
            for ($i++; $i < $count; $i++) {
                $line = $lines[$i];
                if (trim($line) === '') {
                    // A blank line ends the item unless indented content follows.
                    $next = $lines[$i + 1] ?? '';
                    if (strlen($next) - strlen(ltrim($next)) <= $indent) {
                        break;
                    }
                    $child[] = '';
                    continue;
                }
                $lead = strlen($line) - strlen(ltrim($line));
                if ($lead <= $indent) {
                    if (self::startsBlock($lines, $i)) {
                        break;
                    }
                } elseif ($child !== [] || self::startsBlock($lines, $i)) {
                    $child[] = substr($line, min($lead, $indent + strlen($m[2]) + 1));
                    continue;
                }
                $text[] = trim($line);
            }

            $html .= '<li>' . self::inline(implode(' ', $text))
                . ($child !== [] ? self::blocks($child, $depth + 1) : '') . '</li>';

            // Blank lines between sibling items do not split the list.
            $j = $i;
            while ($j < $count && trim($lines[$j]) === '') {
                $j++;
            }
            if ($j < $count && preg_match(self::LIST_ITEM, $lines[$j], $n) && strlen($n[1]) === $indent) {
                $i = $j;
            }
        }

        return "<{$tag}>{$html}</{$tag}>";
    }

    private static function inline(string $text): string
    {
        $held = [];
        $hold = static function (string $html) use (&$held): string {
            $held[] = $html;
            return "\0" . (count($held) - 1) . "\0";
        };

        // Code spans and links are set aside so emphasis cannot alter them.
        $text = (string) preg_replace_callback(
            '/(`+)\s?(.+?)\s?\1/',
            static fn(array $m): string => $hold('<code>' . self::esc($m[2]) . '</code>'),
            $text
        );
        $text = (string) preg_replace_callback(
            '/!?\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(\s*<?([^()\s>]*(?:\([^()\s]*\)[^()\s>]*)*)>?(?:\s+"[^"]*")?\s*\)/',
            static function (array $m) use ($hold): string {
                // A linked image ("[![alt](img)](url)") is labelled with its alt text.
                $label = (string) preg_replace('/!\[([^\]]*)\]\([^)]*\)/', '$1', $m[1]);
                $label = self::emphasis(self::esc($label !== '' ? $label : $m[2]));
                return $hold(self::link($m[2], $label));
            },
            $text
        );
        $text = (string) preg_replace_callback(
            '~<(https?://[^\s<>]+)>|\bhttps?://[^\s<>\x00]+[^\s<>\x00.,;:!?)\]"\'*_]~',
            static fn(array $m): string => $hold(self::link($m[1] ?? $m[0], self::esc($m[1] ?? $m[0]))),
            $text
        );

        $html = self::emphasis(self::esc($text));

        // Restored repeatedly: a held link label may itself hold a code span.
        for ($pass = 0; $pass < 3 && str_contains($html, "\0"); $pass++) {
            $html = (string) preg_replace_callback(
                '/\x00(\d+)\x00/',
                static fn(array $m): string => $held[(int) $m[1]] ?? '',
                $html
            );
        }

        return $html;
    }

    private static function emphasis(string $escaped): string
    {
        return (string) preg_replace(
            [
                '/\*\*(?=\S)(.+?)(?<=\S)\*\*/',
                '/(?<![\w_])__(?=\S)(.+?)(?<=\S)__(?![\w_])/',
                '/(?<![\w*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\w*])/',
                '/(?<![\w_])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![\w_])/',
                '/~~(?=\S)(.+?)(?<=\S)~~/',
            ],
            ['<strong>$1</strong>', '<strong>$1</strong>', '<em>$1</em>', '<em>$1</em>', '<del>$1</del>'],
            $escaped
        );
    }

    /**
     * Only absolute http(s) and mailto addresses become links; anything else
     * (other schemes, relative paths, page anchors) is left as its label.
     */
    private static function link(string $url, string $labelHtml): string
    {
        if (preg_match('~^(https?://|mailto:)[^\x00-\x20]+$~i', $url) !== 1) {
            return $labelHtml;
        }

        return '<a href="' . self::esc($url) . '" target="_blank" rel="noopener noreferrer">' . $labelHtml . '</a>';
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
