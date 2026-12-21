<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts writing endpoints of the widget REST API (/api/v1/signup) to the
 * secret key. Runs after WidgetAuthMiddleware.
 *
 * The embedded widget writes through its own routes (/api/widget) with the
 * public key and is not affected.
 */
class EnsureWidgetWriteAccess
{
    /**
     * Lets the request through when it was authenticated with the secret key,
     * otherwise answers with 403 secret_key_required.
     *
     * @param  Request  $request  Request that passed WidgetAuthMiddleware
     * @param  Closure  $next  The next middleware
     * @return Response The response of the next middleware, or the 403 error
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('widget_key_type') === WidgetAuthMiddleware::KEY_TYPE_SECRET) {
            return $next($request);
        }

        return response()->json([
            'error' => 'secret_key_required',
            'message' => 'Schreibende Aktionen sind nur mit dem Secret Key (Authorization: Bearer sk_live_…) erlaubt.',
        ], 403);
    }
}
