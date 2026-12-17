<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\MembershipPlan;
use App\Util\MembershipPriceCalculator;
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
