<?php

namespace Tests\Feature\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WidgetPoweredByTest extends TestCase
{
    public function test_partial_links_logo_to_the_website(): void
    {
        $html = view('widget.partials.powered-by')->render();

        $this->assertStringContainsString('href="https://gymportal.io"', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener"', $html);
        $this->assertStringContainsString('powered by', $html);
        $this->assertStringContainsString('<svg class="powered-by-logo"', $html);
    }

    public function test_form_step_shows_attribution_below_the_next_button(): void
    {
        $html = view('widget.form', [
            'plan' => null,
            'savedFormData' => null,
            'gymData' => [
                'id' => 1,
                'name' => 'Test Gym',
                'widget_settings' => ['features' => []],
                'payment_methods' => [],
            ],
        ])->render();

        $buttonPosition = strpos($html, 'id="next-button"');
        $attributionPosition = strpos($html, 'class="powered-by"');

        $this->assertNotFalse($buttonPosition);
        $this->assertNotFalse($attributionPosition);
        $this->assertGreaterThan($buttonPosition, $attributionPosition);
    }

    #[DataProvider('stepViewProvider')]
    public function test_every_step_includes_the_attribution(string $view): void
    {
        $source = file_get_contents(resource_path("views/widget/{$view}.blade.php"));

        $this->assertStringContainsString("@include('widget.partials.powered-by')", $source);
    }

    public static function stepViewProvider(): array
    {
        return [
            'plans' => ['plans'],
            'form' => ['form'],
            'checkout' => ['checkout'],
        ];
    }
}
