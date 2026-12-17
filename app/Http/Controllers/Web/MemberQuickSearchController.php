<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Members\MemberQuickSearchRequest;
use App\Services\MemberQuickSearchService;
use Illuminate\Http\JsonResponse;

class MemberQuickSearchController extends Controller
{
    /**
     * Global member search in the sidebar, covering every gym the user can
     * switch into. Without a query it resolves the recently viewed members of
     * the current gym whose IDs the browser keeps locally.
     */
    public function __invoke(MemberQuickSearchRequest $request, MemberQuickSearchService $service): JsonResponse
    {
        $user = $request->user();
        $query = (string) $request->validated('q', '');

        if (trim($query) !== '') {
            return response()->json($service->searchForUser($user, $query));
        }

        return response()->json([
            'members' => $service->findByIds($user->current_gym_id, $request->validated('ids') ?? []),
        ]);
    }
}
