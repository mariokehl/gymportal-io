<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Support\ServiceProvider;

/**
 * Configures Scramble, which generates the OpenAPI descriptions of the
 * internal APIs for docs.gymportal.io: one per client area (backend, member
 * PWA, guest frontend, QR scanner, embedded widget).
 *
 * Scramble is a dev dependency: the descriptions are exported to
 * docs/api/specs/<name>.json (`composer api-docs`, see ExportApiDescriptions)
 * and committed, so API changes show up in the diff; CI checks that the files
 * are current. The app never serves them. Without the package (production
 * installs use --no-dev) this provider does nothing.
 *
 * The public APIs (sign-up, agent) are described by hand (design first) in
 * docs/api/specs/signup.yaml and agent-api/openapi.yaml, so they are left out
 * here.
 */
class ApiDocsServiceProvider extends ServiceProvider
{
    /**
     * The generated descriptions: Scramble API name => route prefix, title and
     * clients. The name is also the file name in docs/api/specs.
     *
     * @var array<string, array{path: string|array{include: string, exclude: list<string>}, title: string, clients: string}>
     */
    public const APIS = [
        'internal' => [
            // The backend's own endpoints, without the hand-written public APIs.
            'path' => [
                'include' => 'api/v1',
                'exclude' => ['api/v1/signup', 'api/v1/agent'],
            ],
            'title' => 'gymportal.io Internal API',
            'clients' => 'the gymportal.io backend (notifications, Mollie setup) and the payment provider webhooks',
        ],
        'pwa' => [
            'path' => 'api/pwa',
            'title' => 'gymportal.io Member PWA API',
            'clients' => 'the member PWA and the branded app',
        ],
        'guests' => [
            'path' => 'api/guests',
            'title' => 'gymportal.io Guest Portal API',
            'clients' => 'the guest portal (day passes, shop, solarium)',
        ],
        'scanner' => [
            'path' => 'api/scanner',
            'title' => 'gymportal.io Scanner API',
            'clients' => 'the QR scanner and solarium terminals (Raspberry Pi)',
        ],
        'widget' => [
            'path' => 'api/widget',
            'title' => 'gymportal.io Widget API',
            'clients' => 'the embedded membership sign-up widget',
        ],
    ];

    /**
     * Bootstrap the internal API descriptions, if Scramble is installed.
     */
    public function boot(): void
    {
        if (! class_exists(Scramble::class)) {
            return;
        }

        // No /docs/api route in any environment: the descriptions are only exported.
        Scramble::configure()->expose(false);

        foreach (self::APIS as $name => $api) {
            $basePath = is_array($api['path']) ? $api['path']['include'] : $api['path'];

            Scramble::registerApi($name, [
                'api_path' => $api['path'],
                'info' => [
                    // Fixed: the app version would change the committed files on every release.
                    'version' => 'internal',
                    'description' => implode("\n\n", [
                        "Internal API of gymportal.io, used by {$api['clients']}.",
                        '**No stability guarantee:** these endpoints change together with their clients and without notice. For integrations, use the sign-up API or the agent API.',
                        'Generated from the code. Response schemas are incomplete where the code builds responses from untyped arrays.',
                    ]),
                ],
                'ui' => [
                    'title' => $api['title'],
                ],
                'servers' => [
                    'Production' => "https://my.gymportal.io/{$basePath}",
                ],
            ])->expose(false);
        }
    }
}
