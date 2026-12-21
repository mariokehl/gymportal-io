<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Key management of the widget API in the widget settings: the public key
 * for the embedded widget and the secret key for REST integrations.
 */
class WidgetApiKeyController extends Controller
{
    use AuthorizesRequests;

    /**
     * Returns the public key and the metadata of the secret key (never the
     * secret key itself).
     *
     * @return JsonResponse public_key, has_secret_key, secret_key_last4 and secret_key_generated_at
     */
    public function show(): JsonResponse
    {
        $gym = $this->currentGym();
        $this->authorize('update', $gym);

        return response()->json([
            'success' => true,
            'public_key' => $gym->api_key,
            ...$this->secretKeyInfo($gym),
        ]);
    }

    /**
     * Replaces the public key; the embed snippet has to be updated afterwards.
     *
     * @return JsonResponse The new public key as api_key
     */
    public function regeneratePublicKey(): JsonResponse
    {
        $gym = $this->currentGym();
        $this->authorize('update', $gym);

        return response()->json([
            'success' => true,
            'api_key' => $gym->regenerateApiKey(),
        ]);
    }

    /**
     * Creates a new secret key. The plain key is part of this response only;
     * afterwards just its last four characters are known.
     *
     * @return JsonResponse The new secret_key and its metadata
     */
    public function regenerateSecretKey(): JsonResponse
    {
        $gym = $this->currentGym();
        $this->authorize('update', $gym);

        $secretKey = $gym->generateWidgetSecretKey();

        return response()->json([
            'success' => true,
            'secret_key' => $secretKey,
            ...$this->secretKeyInfo($gym->fresh()),
        ]);
    }

    /**
     * Metadata of the gym's secret key for the settings page.
     *
     * @param  Gym  $gym  The gym
     * @return array{has_secret_key: bool, secret_key_last4: ?string, secret_key_generated_at: ?string}
     */
    private function secretKeyInfo(Gym $gym): array
    {
        return [
            'has_secret_key' => $gym->hasWidgetSecretKey(),
            'secret_key_last4' => $gym->widget_secret_key_last4,
            'secret_key_generated_at' => $gym->widget_secret_key_generated_at?->toIso8601String(),
        ];
    }

    /**
     * The gym currently selected by the logged-in user.
     *
     * @return Gym The current gym; aborts with 400 if none is selected
     */
    private function currentGym(): Gym
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($user->currentGym, 400, 'Kein Fitnessstudio ausgewählt.');

        return $user->currentGym;
    }
}
