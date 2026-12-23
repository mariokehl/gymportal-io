<?php

namespace Tests\Feature\Api;

use App\Providers\ApiDocsServiceProvider;
use Dedoc\Scramble\Configuration\ApiPath;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every API route is documented on docs.gymportal.io: either in a hand-written
 * public description (sign-up, agent) or in exactly one generated description
 * of ApiDocsServiceProvider::APIS. A route under a new prefix fails here until
 * it is assigned to an area.
 */
class ApiDescriptionCoverageTest extends TestCase
{
    /**
     * Described by hand, see SignupApiDescriptionTest and AgentApiTest.
     */
    private const HAND_WRITTEN_PREFIXES = ['api/v1/signup/', 'api/v1/agent/'];

    /**
     * The catch-all 404 routes at the end of routes/api.php.
     */
    private const IGNORED_URIS = ['api', 'api/{fallbackPlaceholder}'];

    #[Test]
    public function every_api_route_belongs_to_exactly_one_description(): void
    {
        $areas = collect(ApiDocsServiceProvider::APIS)
            ->map(fn (array $api) => ApiPath::from($api['path']));

        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => $uri === 'api' || Str::startsWith($uri, 'api/'))
            ->reject(fn (string $uri) => in_array($uri, self::IGNORED_URIS, true)
                || Str::startsWith($uri, self::HAND_WRITTEN_PREFIXES))
            ->unique();

        $this->assertNotEmpty($uris);

        foreach ($uris as $uri) {
            $matches = $areas->filter(fn (ApiPath $path) => $path->matches($uri))->keys()->all();

            $this->assertCount(1, $matches, "Route {$uri} must belong to exactly one API description, found: ".implode(', ', $matches ?: ['none']));
        }

    }

    #[Test]
    public function the_public_apis_are_left_out_of_the_generated_descriptions(): void
    {
        $publicUris = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => Str::startsWith($uri, self::HAND_WRITTEN_PREFIXES));

        $this->assertNotEmpty($publicUris);

        foreach (ApiDocsServiceProvider::APIS as $name => $api) {
            $path = ApiPath::from($api['path']);

            foreach ($publicUris as $uri) {
                $this->assertFalse($path->matches($uri), "Public route {$uri} must not be in the generated description {$name}.");
            }
        }
    }
}
