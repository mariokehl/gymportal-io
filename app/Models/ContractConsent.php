<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log entry of the legal texts accepted or shown when a contract was
 * concluded online. `explicit` tells whether the customer confirmed the
 * texts (REST API) or whether they were only shown (embedded widget).
 *
 * Records are written once and never changed afterwards.
 */
class ContractConsent extends Model
{
    public const CHANNEL_WIDGET = 'widget';

    public const CHANNEL_API = 'api';

    protected $fillable = [
        'gym_id',
        'member_id',
        'membership_id',
        'widget_registration_id',
        'channel',
        'explicit',
        'documents',
        'accepted_at',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'explicit' => 'boolean',
        'documents' => 'array',
        'accepted_at' => 'datetime',
    ];

    /**
     * The gym the contract was concluded with.
     *
     * @return BelongsTo<Gym, $this>
     */
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * The member who concluded the contract.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * The membership the consent belongs to.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
