<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Configures Scramble, which generates the OpenAPI description of the
 * internal API (member PWA, guests, scanner, embedded widget) for
 * docs.gymportal.io.
 *
 * Scramble is a dev dependency: the description is exported to
 * docs/api/specs/internal.json (`composer api-docs`, see
 * ExportInternalApiDescription) and committed, so API
 * changes show up in the diff; CI checks that the file is current. The app
 * never serves it. Without the package (production installs use --no-dev)
 * this provider does nothing.
 *
 * The public APIs (sign-up, agent) are described by hand (design first) in
 * docs/api/specs/signup.yaml and agent-api/openapi.yaml, so they are left out
 * here.
 */
class ApiDocsServiceProvider extends ServiceProvider
{
    /**
     * Route URIs that belong to the hand-written public descriptions.
     */
    private const PUBLIC_API_PREFIXES = [
        'api/v1/signup',
        'api/v1/agent',
    ];

    /**
     * Bootstrap the internal API description, if Scramble is installed.
     */
    public function boot(): void
    {
        if (! class_exists(Scramble::class)) {
            return;
        }

        // No /docs/api route in any environment: the description is only exported.
        Scramble::configure()->expose(false);

        Scramble::registerApi('internal', [
            'api_path' => 'api',
            'info' => [
                // Fixed: the app version would change the committed file on every release.
                'version' => 'internal',
                'description' => implode("\n\n", [
                    'Internal API of gymportal.io, used by its own clients: the member PWA, the branded app, the guest frontend, the QR scanner and the embedded widget.',
                    '**No stability guarantee:** these endpoints change together with their clients and without notice. For integrations, use the sign-up API or the agent API.',
                    'Generated from the code. Response schemas are incomplete where the code builds responses from untyped arrays.',
                ]),
            ],
            'ui' => [
                'title' => 'gymportal.io Internal API',
            ],
            'servers' => [
                'Production' => 'https://my.gymportal.io/api',
            ],
        ])
            ->routes(fn (Route $route): bool => Str::startsWith($route->uri(), 'api/')
                && ! Str::startsWith($route->uri(), self::PUBLIC_API_PREFIXES))
            ->expose(false);
    }
}
