<?php

namespace App\Services\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Symfony\Component\Mime\HtmlToTextConverter\HtmlToTextConverterInterface;

/**
 * Turns the HTML body of an e-mail into a readable text/plain alternative.
 *
 * Mail filters rate HTML-only messages slightly worse, and some clients only
 * show the text part. The conversion keeps the structure that matters in a
 * plain text mail: paragraphs, line breaks, table rows, list items and link
 * targets. Images are dropped, except for the alt text of linked images.
 */
class HtmlToPlainTextConverter implements HtmlToTextConverterInterface
{
    /** Elements whose content is never shown to the reader. */
    private const IGNORED_ELEMENTS = ['head', 'style', 'script', 'title', 'meta', 'link', 'noscript', 'template'];

    /** Elements that start and end on their own line. */
    private const BLOCK_ELEMENTS = [
        'address', 'article', 'aside', 'blockquote', 'center', 'div', 'dl', 'dt', 'dd',
        'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li',
        'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'tbody', 'thead', 'tfoot', 'tr', 'ul',
    ];

    /** Elements that are separated from the surrounding text by a blank line. */
    private const PARAGRAPH_ELEMENTS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ul', 'ol', 'table', 'hr'];

    /** Marker for the boundary of a block element; adjacent ones form one line break. */
    private const BREAK = "\u{E000}";

    /** Marker for the boundary of a paragraph element; becomes a blank line. */
    private const PARAGRAPH = "\u{E001}";

    /** Marker for an explicit <br>; each one is kept as its own line break. */
    private const LINE_BREAK = "\u{E002}";

    public function convert(string $html, string $charset = 'utf-8'): string
    {
        if (trim($html) === '') {
            return '';
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        // The XML declaration tells libxml the charset; without it non-ASCII
        // characters would be read as ISO-8859-1.
        $document->loadHTML(
            '<?xml encoding="'.$charset.'">'.$html,
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $this->normalize($this->renderChildren($document));
    }

    private function renderChildren(DOMNode $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= $this->renderNode($child);
        }

        return $text;
    }

    private function renderNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->textContent;
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);

        if (in_array($tag, self::IGNORED_ELEMENTS, true) || $this->isHidden($node)) {
            return '';
        }

        $content = match ($tag) {
            'br' => self::LINE_BREAK,
            'img' => '',
            'a' => $this->renderLink($node),
            'li' => '- '.$this->renderChildren($node),
            'td', 'th' => $this->renderChildren($node).' ',
            'hr' => '---',
            default => $this->renderChildren($node),
        };

        if (in_array($tag, self::PARAGRAPH_ELEMENTS, true)) {
            return self::PARAGRAPH.$content.self::PARAGRAPH;
        }

        if (in_array($tag, self::BLOCK_ELEMENTS, true)) {
            return self::BREAK.$content.self::BREAK;
        }

        return $content;
    }

    /**
     * Renders a link as "text (url)" so the target stays visible.
     */
    private function renderLink(DOMElement $link): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $this->renderChildren($link)));
        $href = trim($link->getAttribute('href'));

        if ($text === '') {
            $text = $this->linkedImageAlt($link);
        }

        if (! $this->isVisibleTarget($href)) {
            return $text;
        }

        $target = str_starts_with(strtolower($href), 'mailto:') ? substr($href, 7) : $href;

        if ($text === '' || $text === $target || $text === $href) {
            return $target;
        }

        return $text.' ('.$target.')';
    }

    private function linkedImageAlt(DOMElement $link): string
    {
        foreach ($link->getElementsByTagName('img') as $image) {
            $alt = trim($image->getAttribute('alt'));

            if ($alt !== '') {
                return $alt;
            }
        }

        return '';
    }

    /**
     * Anchors, empty targets and script links carry no information for the reader.
     */
    private function isVisibleTarget(string $href): bool
    {
        if ($href === '' || str_starts_with($href, '#')) {
            return false;
        }

        return ! str_starts_with(strtolower($href), 'javascript:');
    }

    private function isHidden(DOMElement $element): bool
    {
        $style = strtolower(str_replace(' ', '', $element->getAttribute('style')));

        return str_contains($style, 'display:none') || $element->hasAttribute('hidden');
    }

    /**
     * Collapses the whitespace of the HTML source and turns the markers into
     * line breaks, with at most one blank line in a row.
     */
    private function normalize(string $text): string
    {
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);

        // Adjacent block boundaries form one break; a paragraph boundary among
        // them turns it into a blank line.
        $text = preg_replace_callback(
            '/ ?(?:['.self::BREAK.self::PARAGRAPH.'] ?)+/u',
            fn (array $match) => str_contains($match[0], self::PARAGRAPH) ? "\n\n" : "\n",
            $text
        );
        $text = str_replace(self::LINE_BREAK, "\n", $text);

        $lines = array_map('trim', explode("\n", $text));
        $text = implode("\n", $lines);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
