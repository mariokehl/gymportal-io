<?php

namespace App\Providers;

use App\Models\Addon;
use App\Models\CollectionCase;
use App\Models\CollectionRun;
use App\Models\Gym;
use App\Models\GymUser;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\SavedFilter;
use App\Policies\AddonPolicy;
use App\Policies\CollectionCasePolicy;
use App\Policies\CollectionRunPolicy;
use App\Policies\GymPolicy;
use App\Policies\GymUserPolicy;
use App\Policies\MemberPolicy;
use App\Policies\MembershipPlanPolicy;
use App\Policies\MembershipPolicy;
use App\Policies\PaymentMethodPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\SavedFilterPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

/**
 * @deprecated Not used since v0.0.1; never referenced since it was introduced.
 */
class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Addon::class => AddonPolicy::class,
        CollectionCase::class => CollectionCasePolicy::class,
        CollectionRun::class => CollectionRunPolicy::class,
        Gym::class => GymPolicy::class,
        GymUser::class => GymUserPolicy::class,
        Member::class => MemberPolicy::class,
        MembershipPlan::class => MembershipPlanPolicy::class,
        Membership::class => MembershipPolicy::class,
        PaymentMethod::class => PaymentMethodPolicy::class,
        Payment::class => PaymentPolicy::class,
        SavedFilter::class => SavedFilterPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        //
    }
}
