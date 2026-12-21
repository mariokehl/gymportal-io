<?php

namespace App\Services;

use App\Http\Requests\Widget\StoreWidgetContractRequest;
use App\Models\ContractConsent;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;

/**
 * Records which legal texts (terms, withdrawal policy, privacy policy) were
 * accepted or shown when a contract was concluded online.
 */
class ContractConsentService
{
    public const CONFIRMATION_SHOWN = 'shown';

    public function __construct(
        private readonly WidgetCatalogService $catalog,
    ) {}

    /**
     * Stores the consent record of a new contract.
     *
     * @param  Gym  $gym  The gym the contract was concluded with
     * @param  Member  $member  The new member
     * @param  Membership  $membership  The new membership
     * @param  array<string, array{confirmed: bool, version: ?string}>|null  $consents  Explicit confirmations (REST API), or null when the texts were only shown in the widget checkout
     * @param  array{channel: string, ip_address: ?string, user_agent: ?string, plan_id: int, widget_registration_id?: ?int}  $context  Channel and request context
     * @return ContractConsent The stored record
     */
    public function record(Gym $gym, Member $member, Membership $membership, ?array $consents, array $context): ContractConsent
    {
        $explicit = $consents !== null;
        $acceptedAt = now();

        $documents = array_map(function (array $document) use ($consents) {
            $type = $document['type'];

            $document['confirmation'] = $consents !== null && ($consents[$type]['confirmed'] ?? false)
                ? StoreWidgetContractRequest::CONSENT_FLAGS[$type]
                : self::CONFIRMATION_SHOWN;

            return $document;
        }, $this->catalog->legalDocuments($gym));

        return ContractConsent::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'membership_id' => $membership->id,
            'widget_registration_id' => $context['widget_registration_id'] ?? null,
            'channel' => $context['channel'],
            'explicit' => $explicit,
            'documents' => $documents,
            'accepted_at' => $acceptedAt,
            'ip_address' => $context['ip_address'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
        ]);
    }
}
