<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use Illuminate\Http\JsonResponse;

/**
 * Public gym data for the member PWA and the branded app.
 *
 * All endpoints are unauthenticated and only return gyms with the PWA enabled.
 * A gym is addressed by its slug.
 */
class GymController extends Controller
{
    /**
     * Get a gym with its theme and app data.
     *
     * Returns the data the member app needs to render the gym: name, contact
     * details, opening hours, theme, check-in settings, legal URLs and app
     * store links. Responds with 404 (`GYM_NOT_FOUND`) if no gym has this
     * slug or its PWA is disabled.
     */
    public function show(string $slug): JsonResponse
    {
        $gym = Gym::where('slug', $slug)
            ->pwaEnabled()
            ->with('legalUrls')
            ->first();

        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym nicht gefunden oder PWA nicht aktiviert',
                'error_code' => 'GYM_NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $gym->getMemberAppData(),
        ]);
    }

    /**
     * Get the theme of a gym.
     *
     * Returns only the theme (colors, logo, favicon, custom CSS), so the app
     * can style itself before it loads anything else. Responds with 404 if
     * no gym has this slug or its PWA is disabled.
     */
    public function theme(string $slug): JsonResponse
    {
        $gym = Gym::where('slug', $slug)
            ->pwaEnabled()
            ->first();

        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym nicht gefunden',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $gym->theme,
        ]);
    }

    /**
     * Get the web app manifest of a gym.
     *
     * Returns the gym-specific web app manifest (name, icons, colors) with the
     * content type `application/manifest+json`. Responds with 404 if no gym
     * has this slug or its PWA is disabled.
     */
    public function manifest(string $slug): JsonResponse
    {
        $gym = Gym::where('slug', $slug)
            ->pwaEnabled()
            ->first();

        if (! $gym) {
            return response()->json(['error' => 'Gym nicht gefunden'], 404);
        }

        return response()->json($gym->pwa_manifest)
            ->header('Content-Type', 'application/manifest+json');
    }

    /**
     * List all gyms with the PWA enabled and active access.
     *
     * Returns id, name, slug, logo and primary color of each gym, sorted by
     * name, for a gym picker. Gyms whose trial has expired without an active
     * subscription are left out, but stay reachable by their slug.
     */
    public function index(): JsonResponse
    {
        $gyms = Gym::pwaEnabled()
            ->withActiveAccess()
            ->select('id', 'name', 'slug', 'pwa_logo_url', 'logo_path', 'primary_color')
            ->orderBy('name')
            ->get()
            ->map(function ($gym) {
                return [
                    'id' => $gym->id,
                    'name' => $gym->name,
                    'slug' => $gym->slug,
                    'logo_url' => $gym->getPwaLogoUrl(),
                    'primary_color' => $gym->primary_color,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $gyms,
        ]);
    }

    /**
     * List the related gyms of a gym.
     *
     * Returns all gyms with the PWA enabled that belong to the same owner,
     * the requested gym included, sorted by name, so members can switch
     * between the locations of a chain. The owner itself is not exposed.
     * Responds with 404 if no gym has this slug or its PWA is disabled.
     */
    public function related(string $slug): JsonResponse
    {
        $gym = Gym::where('slug', $slug)->pwaEnabled()->first();

        if (! $gym) {
            return response()->json(['error' => 'Gym nicht gefunden'], 404);
        }

        // Return sibling gyms without exposing owner_id in the API
        $relatedGyms = Gym::where('owner_id', $gym->owner_id)
            ->pwaEnabled()
            ->select('id', 'name', 'slug', 'address', 'postal_code', 'city', 'website', 'pwa_logo_url', 'logo_path', 'primary_color')
            ->orderBy('name')
            ->get()
            ->map(function ($gym) {
                return [
                    'id' => $gym->id,
                    'name' => $gym->name,
                    'slug' => $gym->slug,
                    'address' => $gym->address,
                    'postal_code' => $gym->postal_code,
                    'city' => $gym->city,
                    'logo_url' => $gym->getPwaLogoUrl(),
                    'primary_color' => $gym->primary_color,
                    'website' => $gym->website,
                ];
            });

        return response()->json(['success' => true, 'data' => $relatedGyms]);
    }
}
