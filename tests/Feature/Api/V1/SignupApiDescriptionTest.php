<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Keeps the hand-written OpenAPI description of the sign-up API
 * (docs/api/specs/signup.yaml, published on docs.gymportal.io) in step with
 * the routes: a new, renamed or removed endpoint fails here until the
 * description follows.
 */
class SignupApiDescriptionTest extends TestCase
{
    private const PREFIX = '/api/v1/signup';

    #[Test]
    public function the_openapi_description_follows_the_routes(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'v1.signup.'))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => $method === 'HEAD')
                ->map(fn (string $method) => strtolower($method).' /'.Str::after('/'.$route->uri(), self::PREFIX.'/')))
            ->sort()->values()->all();

        $spec = Yaml::parseFile(base_path('docs/api/specs/signup.yaml'));

        $documented = collect($spec['paths'])
            ->flatMap(fn (array $operations, string $path) => collect(array_keys($operations))
                ->intersect(['get', 'post', 'put', 'patch', 'delete'])
                ->map(fn (string $method) => $method.' '.$path))
            ->sort()->values()->all();

        $this->assertNotEmpty($routes);
        $this->assertSame(self::PREFIX, parse_url($spec['servers'][0]['url'], PHP_URL_PATH));
        $this->assertSame($routes, $documented);
    }

    #[Test]
    public function only_the_contract_endpoint_demands_the_secret_key(): void
    {
        $spec = Yaml::parseFile(base_path('docs/api/specs/signup.yaml'));

        $secretOnly = collect($spec['paths'])
            ->flatMap(fn (array $operations, string $path) => collect($operations)
                ->filter(fn ($operation) => is_array($operation) && ($operation['security'] ?? null) === [['secretKey' => []]])
                ->keys()
                ->map(fn (string $method) => $method.' '.$path))
            ->values()->all();

        $writeRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'v1.signup.')
                && in_array('widget.write', $route->gatherMiddleware(), true))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => $method === 'HEAD')
                ->map(fn (string $method) => strtolower($method).' /'.Str::after('/'.$route->uri(), self::PREFIX.'/')))
            ->values()->all();

        $this->assertSame($writeRoutes, $secretOnly);
    }
}
