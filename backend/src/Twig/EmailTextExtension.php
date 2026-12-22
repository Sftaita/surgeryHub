<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `email_text_to_html` — renders a plain-text message typed by a manager (an editable email
 * body) as HTML for an email: blank lines separate paragraphs (<p>), single line breaks become
 * <br>, and every http(s) URL becomes a clickable link. Everything else is HTML-escaped.
 *
 * Why not `white-space: pre-line` on one escaped block: the text/plain part of the email is
 * derived from the HTML (HtmlToTextRenderer), which collapses whitespace inside text nodes —
 * the line breaks of a pre-line block were lost there (a numbered tutorial ended up on one
 * line). Real <p>/<br> elements survive in both parts (D-051, 4th amendment).
 */
final class EmailTextExtension extends AbstractExtension
{
    private const URL_PATTERN = '~(https?://[^\s<>"\']+)~u';
    private const TRAILING_PUNCTUATION = '~[.,;:!?)\]»]+$~u';

    public function getFilters(): array
    {
        return [
            new TwigFilter('email_text_to_html', [$this, 'textToHtml'], ['is_safe' => ['html']]),
        ];
    }

    public function textToHtml(?string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
        if ($text === '') {
            return '';
        }

        $paragraphs = preg_split("/\n[ \t]*\n+/", $text) ?: [$text];
        $html = [];
        foreach ($paragraphs as $paragraph) {
            $lines = array_map(fn (string $line) => $this->linkify(rtrim($line)), explode("\n", trim($paragraph, "\n")));
            $html[] = '<p>' . implode("<br>\n", $lines) . '</p>';
        }

        return implode("\n", $html);
    }

    private function linkify(string $line): string
    {
        $parts = preg_split(self::URL_PATTERN, $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= self::escape($part);
                continue;
            }

            // A sentence's final punctuation is not part of the URL ("… sur https://x.be.").
            $trailing = preg_match(self::TRAILING_PUNCTUATION, $part, $m) === 1 ? $m[0] : '';
            $url = $trailing === '' ? $part : substr($part, 0, -strlen($trailing));
            if (preg_match('~^https?://.+~u', $url) !== 1) {
                $out .= self::escape($part);
                continue;
            }

            $out .= sprintf('<a href="%1$s" style="color:#1B5FD0;">%1$s</a>', self::escape($url)) . self::escape($trailing);
        }

        return $out;
    }

    private static function escape(string $value): string
    {
        // Same flags as Twig's own escaper (&#039;, never &apos; — unknown to older mail clients).
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
