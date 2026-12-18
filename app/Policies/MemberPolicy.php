<?php

namespace App\Policies;

use App\Models\Member;
use App\Models\User;

class MemberPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can see aggregate gym statistics
     * (member counts, revenue). Staff only sees individual records.
     */
    public function viewStatistics(User $user): bool
    {
        return $this->managesCurrentGym($user);
    }

    /**
     * Determine whether the user can export member lists (personal data in
     * bulk), which is limited like the data export to owners and admins.
     */
    public function export(User $user): bool
    {
        return $this->managesCurrentGym($user);
    }

    /**
     * Owner or admin of the active gym. The global role_id is not used: invited
     * admins carry the "member" role, and owning another gym grants nothing here.
     */
    private function managesCurrentGym(User $user): bool
    {
        return $user->currentGym !== null && $user->canManageGym($user->currentGym);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Member $member): bool
    {
        return $user->current_gym_id === $member->gym_id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->current_gym_id > 0;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Member $member): bool
    {
        return $user->current_gym_id === $member->gym_id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Member $member): bool
    {
        return $user->current_gym_id === $member->gym_id;
    }

    /**
     * Determine whether the user can view the member's credit balance.
     */
    public function viewCredit(User $user, Member $member): bool
    {
        return $user->current_gym_id === $member->gym_id;
    }

    /**
     * Determine whether the user can manage the member's credit
     * (top-ups and redemptions).
     */
    public function manageCredit(User $user, Member $member): bool
    {
        return $user->current_gym_id === $member->gym_id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Member $member): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Member $member): bool
    {
        return false;
    }
}
