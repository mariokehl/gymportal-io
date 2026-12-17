<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MemberQuickSearchService
{
    public const MAX_RESULTS = 8;

    public const MAX_RESULTS_PER_OTHER_GYM = 5;

    public const MAX_RECENT = 10;

    private const COLUMNS = ['id', 'gym_id', 'first_name', 'last_name', 'email', 'member_number', 'status'];

    /**
     * Search the current gym and every other gym the user can switch into.
     * The searched gyms are derived from the user only, never from the request.
     * Other gyms without a match are left out.
     *
     * @return array{
     *     members: Collection<int, array<string, mixed>>,
     *     gym: array{id: int, name: string}|null,
     *     other_gyms: Collection<int, array{gym: array{id: int, name: string}, members: Collection<int, array<string, mixed>>}>
     * }
     */
    public function searchForUser(User $user, string $term): array
    {
        return [
            'members' => $this->searchQuery([$user->current_gym_id], $term)
                ->limit(self::MAX_RESULTS)
                ->get()
                ->map(fn (Member $member) => $this->present($member)),
            'gym' => $user->currentGym ? $this->presentGym($user->currentGym) : null,
            'other_gyms' => $this->searchOtherGyms($user, $term),
        ];
    }

    /**
     * @return Collection<int, array{gym: array{id: int, name: string}, members: Collection<int, array<string, mixed>>}>
     */
    private function searchOtherGyms(User $user, string $term): Collection
    {
        // Gyms without active access are skipped: their members cannot be
        // opened (see CheckSubscription), so they must not leak in here either.
        $gyms = $user->accessibleGyms()
            ->reject(fn (Gym $gym) => $gym->id === $user->current_gym_id)
            ->filter(fn (Gym $gym) => $gym->canAccessPremiumFeatures())
            ->sortBy(fn (Gym $gym) => $gym->getDisplayName(), SORT_NATURAL | SORT_FLAG_CASE);

        if ($gyms->isEmpty()) {
            return collect();
        }

        $membersByGym = $this->searchQuery($gyms->pluck('id')->all(), $term)
            ->groupLimit(self::MAX_RESULTS_PER_OTHER_GYM, 'gym_id')
            ->get()
            ->groupBy('gym_id');

        return $gyms
            ->filter(fn (Gym $gym) => $membersByGym->has($gym->id))
            ->map(fn (Gym $gym) => [
                'gym' => $this->presentGym($gym),
                'members' => $membersByGym->get($gym->id)
                    ->map(fn (Member $member) => $this->present($member))
                    ->values(),
            ])
            ->values();
    }

    /**
     * Full-text search over name, email and member number. Every whitespace
     * separated term has to match at least one of the columns.
     *
     * @param  array<int>  $gymIds
     */
    private function searchQuery(array $gymIds, string $term): Builder
    {
        $terms = preg_split('/\s+/', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY);

        $query = $this->baseQuery($gymIds);

        foreach ($terms as $value) {
            $like = '%'.addcslashes($value, '\\%_').'%';

            $query->where(function (Builder $q) use ($like) {
                $q->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(member_number) LIKE ?', [$like]);
            });
        }

        return $query->orderBy('last_name')->orderBy('first_name');
    }

    /**
     * Resolve recently viewed members of the gym, keeping the given order.
     * IDs of other gyms or deleted members are silently dropped.
     *
     * @param  array<int>  $ids
     */
    public function findByIds(int $gymId, array $ids): Collection
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, self::MAX_RECENT);

        if (empty($ids)) {
            return collect();
        }

        $members = $this->baseQuery([$gymId])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        return collect($ids)
            ->filter(fn (int $id) => $members->has($id))
            ->map(fn (int $id) => $this->present($members->get($id)))
            ->values();
    }

    /**
     * @param  array<int>  $gymIds
     */
    private function baseQuery(array $gymIds): Builder
    {
        return Member::query()
            ->whereIn('gym_id', $gymIds)
            ->select(self::COLUMNS);
    }

    /**
     * @return array{id: int, name: string}
     */
    private function presentGym(Gym $gym): array
    {
        return ['id' => $gym->id, 'name' => $gym->getDisplayName()];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Member $member): array
    {
        return [
            'id' => $member->id,
            'name' => trim($member->first_name.' '.$member->last_name),
            'email' => $member->email,
            'member_number' => $member->member_number,
            'status' => $member->status,
        ];
    }
}
