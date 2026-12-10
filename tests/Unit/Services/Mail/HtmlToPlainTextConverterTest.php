<?php

namespace Tests\Unit\Services\Mail;

use App\Services\Mail\HtmlToPlainTextConverter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class HtmlToPlainTextConverterTest extends TestCase
{
    private HtmlToPlainTextConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->converter = new HtmlToPlainTextConverter;
    }

    #[Test]
    public function it_returns_an_empty_string_for_empty_html(): void
    {
        $this->assertSame('', $this->converter->convert('   ', 'utf-8'));
    }

    #[Test]
    public function it_drops_head_styles_scripts_and_comments(): void
    {
        $html = '<!DOCTYPE html><html><head><title>Title</title><style>p { color: red; }</style></head>'
            .'<body><!--[if mso]><p>Outlook only</p><![endif]--><script>alert(1)</script><p>Body</p></body></html>';

        $this->assertSame('Body', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_separates_paragraphs_by_a_blank_line_and_keeps_line_breaks(): void
    {
        $html = "<p>Hallo Max,</p>\n   <p>erste Zeile<br>zweite   Zeile</p>";

        $this->assertSame("Hallo Max,\n\nerste Zeile\nzweite Zeile", $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_keeps_a_blank_line_made_of_two_line_breaks(): void
    {
        $html = 'Oben<br><br>Unten';

        $this->assertSame("Oben\n\nUnten", $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_keeps_umlauts_and_decodes_entities(): void
    {
        $html = '<p>Gr&uuml;&szlig;e aus Köln &amp; &quot;Umgebung&quot;</p>';

        $this->assertSame('Grüße aus Köln & "Umgebung"', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_renders_links_with_their_target(): void
    {
        $html = '<p><a href="https://example.com/login">Zum Mitgliederbereich</a></p>';

        $this->assertSame('Zum Mitgliederbereich (https://example.com/login)', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_does_not_repeat_a_link_whose_text_is_the_target(): void
    {
        $html = '<a href="https://example.com">https://example.com</a> und <a href="mailto:info@example.com">info@example.com</a>';

        $this->assertSame('https://example.com und info@example.com', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_omits_anchor_and_script_targets(): void
    {
        $html = '<a href="#">Studio</a> <a href="javascript:void(0)">Klick</a>';

        $this->assertSame('Studio Klick', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_uses_the_alt_text_of_linked_images_and_drops_other_images(): void
    {
        $html = '<a href="https://example.com"><img src="logo.png" alt="Mein Studio"></a><img src="pixel.gif" alt="">';

        $this->assertSame('Mein Studio (https://example.com)', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_renders_list_items_as_bullets(): void
    {
        $html = '<ul><li><strong>Betrag:</strong> 10 EUR</li><li>Frist: morgen</li></ul>';

        $this->assertSame("- Betrag: 10 EUR\n- Frist: morgen", $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_renders_each_table_row_on_its_own_line(): void
    {
        $html = '<table><tr><td>1.&nbsp;&nbsp;</td><td>Öffne die App</td></tr>'
            .'<tr><td>2.&nbsp;&nbsp;</td><td>Gib den Code ein</td></tr></table>';

        $this->assertSame("1. Öffne die App\n2. Gib den Code ein", $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_skips_hidden_elements(): void
    {
        $html = '<p>Sichtbar</p><div style="display: none">Preheader</div><p hidden>Versteckt</p>';

        $this->assertSame('Sichtbar', $this->converter->convert($html, 'utf-8'));
    }

    #[Test]
    public function it_collapses_more_than_one_blank_line(): void
    {
        $html = '<div><p>A</p></div><div></div><div><p>B</p></div>';

        $this->assertSame("A\n\nB", $this->converter->convert($html, 'utf-8'));
    }
}
