<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\MembershipPlan;
use App\Rules\MaxAge;
use App\Util\MembershipPriceCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Catalog data of the online widget: sellable plans with their add-ons,
 * payment methods and legal documents. Shared by the HTML markup endpoints
 * and the JSON endpoints of the widget REST API.
 */
class WidgetCatalogService
{
    public function __construct(
        private readonly MembershipPlanDiscountService $discountService,
        private readonly MembershipPriceCalculator $priceCalculator,
        private readonly MemberService $memberService,
    ) {}

    /**
     * Plans offered in the widget, in the order configured in the widget
     * settings. Active add-ons and discount phases are eager loaded.
     *
     * @param  Gym  $gym  The gym
     * @return Collection<int, MembershipPlan>
     */
    public function sellablePlans(Gym $gym): Collection
    {
        $selectedContractIds = $gym->widget_settings['contracts']['selected_ids'] ?? [];
        $autoSort = $gym->widget_settings['contracts']['auto_sort'] ?? false;

        $plansQuery = MembershipPlan::where('gym_id', $gym->id)
            ->where('is_active', true)
            ->sellable()
            ->with([
                'addons' => fn ($query) => $query->where('is_active', true),
                'discountPhases',
            ]);

        if (empty($selectedContractIds)) {
            // No plans configured: offer every active plan.
            return $plansQuery
                ->orderBy('sort_order')
                ->orderBy('price', 'asc')
                ->get();
        }

        $plansQuery->whereIn('id', $selectedContractIds);

        if ($autoSort) {
            return $plansQuery->orderBy('price', 'asc')->get();
        }

        // Manual order: keep the order of selected_ids.
        return $plansQuery->get()
            ->sortBy(fn ($plan) => array_search($plan->id, $selectedContractIds))
            ->values();
    }

    /**
     * Price and contract data of a plan, as shown in the checkout.
     *
     * @param  MembershipPlan  $plan  Plan with its discount phases loaded
     * @return array<string, mixed>
     */
    public function planData(MembershipPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => $plan->price,
            'original_price' => $plan->original_price,
            'billing_cycle' => $plan->billing_cycle,
            'setup_fee' => $plan->setup_fee,
            'membership_price' => $this->priceCalculator->calculateTotalPrice(
                $plan->price,
                $plan->billing_cycle,
                $plan->commitment_months,
                $plan->setup_fee
            ),
            'currency' => 'EUR',
            'discount_segments' => $this->discountService->segmentsFor($plan),
            'entry_price' => $this->discountService->entryPriceFor($plan),
            'discounted_contract_total' => $this->discountService->contractTotalFor($plan),
            'commitment_months' => $plan->commitment_months,
            'auto_renew_type' => $plan->auto_renew_type,
            'cancellation_period' => $plan->cancellation_period,
            'cancellation_period_unit' => $plan->cancellation_period_unit,
            'start_date_mode' => $plan->start_date_mode,
            'fixed_start_date' => $plan->fixed_start_date?->format('Y-m-d'),
            'gym_id' => $plan->gym_id,
        ];
    }

    /**
     * All active add-ons of a plan with their mode (included | optional).
     * Expects the add-ons to be loaded with their pivot.
     *
     * @param  MembershipPlan  $plan  Plan with its active add-ons loaded
     * @return array<int, array<string, mixed>>
     */
    public function planAddons(MembershipPlan $plan): array
    {
        return $plan->addons
            ->map(fn ($addon) => [
                'id' => $addon->id,
                'name' => $addon->name,
                'description' => $addon->description,
                'price' => (float) $addon->price,
                'mode' => $addon->pivot->mode,
                'billing_type' => $addon->billing_type,
                'is_recurring' => $addon->isRecurring(),
                'price_display' => $addon->price_display,
                'shows_weekly_price' => $addon->showsWeeklyPrice(),
                'weekly_price' => $addon->weekly_price,
            ])
            ->values()
            ->all();
    }

    /**
     * Resolves the add-ons to display in the checkout summary for the chosen
     * plan. Included add-ons are always shown (free); optional add-ons only when
     * they were selected and are actually assigned to the plan as optional
     * (server-side whitelist).
     *
     * @param  MembershipPlan  $plan  Plan with its active add-ons loaded
     * @param  array<int, int|string>  $selectedAddonIds  IDs of the optional add-ons the customer selected
     * @return array<int, array{name: string, price: float, mode: string}>
     */
    public function checkoutAddons(MembershipPlan $plan, array $selectedAddonIds): array
    {
        $selectedAddonIds = array_map('intval', $selectedAddonIds);
        $addons = [];

        foreach ($plan->addons as $addon) {
            $mode = $addon->pivot->mode;

            if ($mode === 'optional' && ! in_array($addon->id, $selectedAddonIds, true)) {
                continue;
            }

            $addons[] = [
                'name' => $addon->name,
                'price' => (float) $addon->price,
                'mode' => $mode,
                'billing_type' => $addon->billing_type,
                'is_recurring' => $addon->isRecurring(),
                'description' => $addon->description,
                'shows_weekly_price' => $addon->showsWeeklyPrice(),
                'weekly_price' => $addon->weekly_price,
            ];
        }

        return $addons;
    }

    /**
     * Payment methods offered in the widget (only those that create a
     * mandate, i.e. are suitable for recurring membership fees).
     *
     * @param  Gym  $gym  The gym
     * @return array<int, array<string, mixed>>
     */
    public function paymentMethods(Gym $gym): array
    {
        $methods = [];

        foreach ($gym->getEnabledStandardPaymentMethods() as $method) {
            if (empty($method['requires_mandate'])) {
                continue;
            }
            $methods[] = [
                'key' => $method['key'],
                'name' => $method['name'],
                'description' => $method['description'],
                'type' => 'standard',
                'icon' => $method['icon'],
                'requires_mandate' => true,
            ];
        }

        if ($gym->hasMollieConfigured()) {
            foreach ($gym->getMolliePaymentMethods() as $method) {
                if (empty($method['requires_mandate'])) {
                    continue;
                }
                $methods[] = [
                    'key' => $method['key'],
                    'name' => $method['name'],
                    'description' => $method['description'],
                    'type' => 'mollie',
                    'mollie_method_id' => $method['mollie_method_id'],
                ];
            }
        }

        return $methods;
    }

    /**
     * Whether a payment method key needs IBAN and account holder.
     *
     * @param  string  $paymentMethodKey  Payment method key, e.g. sepa_direct_debit
     * @return bool True for SEPA direct debit (own or via Mollie)
     */
    public function requiresIban(string $paymentMethodKey): bool
    {
        return in_array($paymentMethodKey, ['sepa_direct_debit', 'mollie_directdebit'], true);
    }

    /**
     * Creditor name for the SEPA mandate text; "via Mollie" is appended when
     * the Mollie direct debit method is offered.
     *
     * @param  Gym  $gym  The gym
     * @param  array<int, array<string, mixed>>  $paymentMethods  Methods as returned by paymentMethods()
     * @return string The creditor name
     */
    public function mandateName(Gym $gym, array $paymentMethods): string
    {
        $usesMollieDirectDebit = in_array('mollie_directdebit', array_column($paymentMethods, 'key'), true);

        return $usesMollieDirectDebit ? $gym->name.' via Mollie' : $gym->name;
    }

    /**
     * Start of the paid contract for a sign-up on the given day, computed the
     * way the membership is created: a fixed start date still in the future
     * wins, a gym whose contracts start on the first of a month puts a free
     * period up to the end of the month before it, otherwise the contract
     * starts the same day.
     *
     * @param  MembershipPlan|null  $plan  The chosen plan, null before a plan is chosen
     * @param  Gym  $gym  The gym
     * @param  Carbon|null  $today  Day of the sign-up, now by default
     * @return array{contract_start: Carbon, free_period: array{name: string, start_date: Carbon, end_date: Carbon}|null}
     */
    public function contractStart(?MembershipPlan $plan, Gym $gym, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now())->copy();

        $forcedStart = $plan?->resolveForcedStartDate($today);
        if ($forcedStart) {
            return ['contract_start' => $forcedStart, 'free_period' => null];
        }

        if ($this->memberService->shouldStartFirstOfMonth($gym, $today)) {
            return [
                'contract_start' => $this->memberService->calculatePaidMembershipStartDate($today),
                'free_period' => [
                    'name' => $gym->free_trial_membership_name ?? 'Gratis-Testzeitraum',
                    'start_date' => $today->copy()->startOfDay(),
                    'end_date' => $this->memberService->calculateFreePeriodEndDate($today)->startOfDay(),
                ],
            ];
        }

        return ['contract_start' => $today->startOfDay(), 'free_period' => null];
    }

    /**
     * contractStart() for the checkout view, which has plan and gym as arrays.
     *
     * @param  array<string, mixed>  $planData  Plan data as returned by planData(), empty without a plan
     * @param  array<string, mixed>  $gymData  Gym data of the checkout (contracts_start_first_of_month, free_trial_membership_name)
     * @return array{contract_start: Carbon, free_period: array{name: string, start_date: Carbon, end_date: Carbon}|null}
     */
    public function contractStartFromData(array $planData, array $gymData): array
    {
        $plan = $planData === [] ? null : new MembershipPlan([
            'start_date_mode' => $planData['start_date_mode'] ?? null,
            'fixed_start_date' => $planData['fixed_start_date'] ?? null,
        ]);
        $gym = new Gym([
            'contracts_start_first_of_month' => (bool) ($gymData['contracts_start_first_of_month'] ?? false),
            'free_trial_membership_name' => $gymData['free_trial_membership_name'] ?? null,
        ]);

        return $this->contractStart($plan, $gym);
    }

    /**
     * Total cost over the initial contract term, as the checkout states it:
     * the plan total (contributions and activation fee; for a discounted plan
     * its own contribution sum plus the fee) plus every paid add-on, recurring
     * ones once per month of the initial term, one-time ones once. Included
     * add-ons are free and not counted.
     *
     * @param  array<string, mixed>  $planData  Plan data as returned by planData()
     * @param  array<int, array<string, mixed>>  $addons  Add-ons as returned by checkoutAddons()
     * @return array{contract_total: float, addons_total: float, total_over_term: float}
     */
    public function contractTotals(array $planData, array $addons): array
    {
        $commitmentMonths = $planData['commitment_months'] ?? 12;
        $discountSegments = $planData['discount_segments'] ?? [];

        $contractTotal = isset($planData['discounted_contract_total']) && count($discountSegments) > 1
            ? $planData['discounted_contract_total'] + ($planData['setup_fee'] ?? 0)
            : ($planData['membership_price']['total_price'] ?? 0);

        $addonsTotal = 0;
        foreach ($addons as $addon) {
            if (($addon['mode'] ?? null) === 'included') {
                continue;
            }
            $addonsTotal += ($addon['is_recurring'] ?? false)
                ? $addon['price'] * $commitmentMonths
                : $addon['price'];
        }

        return [
            'contract_total' => round((float) $contractTotal, 2),
            'addons_total' => round((float) $addonsTotal, 2),
            'total_over_term' => round((float) $contractTotal + $addonsTotal, 2),
        ];
    }

    /**
     * The SEPA mandate wording the sign-up form shows above the confirmation.
     *
     * @param  string  $creditorName  Creditor name as returned by mandateName()
     * @param  string|null  $creditorIdentifier  The gym's creditor identifier
     * @return array{text: string, refund_notice: string, acknowledgment: string}
     */
    public function mandateText(string $creditorName, ?string $creditorIdentifier): array
    {
        $creditor = $creditorName.(! empty($creditorIdentifier) ? ', Gläubiger-ID '.$creditorIdentifier.',' : '');

        return [
            'text' => "Mit der Erteilung des SEPA-Lastschriftmandats ermächtigen Sie {$creditor} fällige Beiträge von Ihrem angegebenen Konto mittels Lastschrift einzuziehen. Gleichzeitig weisen Sie Ihr Kreditinstitut an, die von {$creditorName} auf Ihr Konto gezogenen Lastschriften einzulösen.",
            'refund_notice' => 'Sie haben das Recht, innerhalb von acht Wochen, beginnend mit dem Belastungsdatum, die Erstattung des belasteten Betrages zu verlangen.',
            'acknowledgment' => 'Ich erteile hiermit das SEPA-Lastschriftmandat und stimme dem Einzug der Mitgliedschaftsbeiträge per Lastschrift zu.',
        ];
    }

    /**
     * Rules of the sign-up form that depend on the gym: whether the birth date
     * is required and the range the form and the validation accept.
     *
     * @param  Gym  $gym  The gym
     * @return array{birth_date: array{required: bool, min_age: int, earliest: string, latest: string}}
     */
    public function formSettings(Gym $gym): array
    {
        $features = $gym->widget_settings['features'] ?? [];
        $minAge = (int) ($features['min_age'] ?? 18);

        return [
            'birth_date' => [
                'required' => (bool) ($features['require_birth_date'] ?? false),
                'min_age' => $minAge,
                'earliest' => MaxAge::earliestBirthDate(),
                'latest' => Carbon::now()->subYears($minAge)->format('Y-m-d'),
            ],
        ];
    }

    /**
     * The legal documents relevant for an online contract, with their current
     * version. A type without a stored URL is returned with url/version null.
     *
     * @param  Gym  $gym  The gym
     * @return array<int, array{type: string, label: string, url: ?string, version: ?string, valid_from: ?string}>
     */
    public function legalDocuments(Gym $gym): array
    {
        $stored = GymLegalUrl::where('gym_id', $gym->id)
            ->whereIn('type', GymLegalUrl::CONTRACT_CONSENT_TYPES)
            ->get()
            ->keyBy('type');

        return collect(GymLegalUrl::CONTRACT_CONSENT_TYPES)
            ->map(function (string $type) use ($stored) {
                /** @var GymLegalUrl|null $legalUrl */
                $legalUrl = $stored->get($type);

                return [
                    'type' => $type,
                    'label' => GymLegalUrl::getTypeLabel($type),
                    'url' => $legalUrl?->url,
                    'version' => $legalUrl?->versionLabel(),
                    'valid_from' => $legalUrl?->valid_from?->format('Y-m-d'),
                ];
            })
            ->all();
    }
}
