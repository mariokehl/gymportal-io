<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GymBeInIntegration extends Model
{
    /**
     * Code lifetime in minutes as be-in accepts it (0.5 = 30 seconds).
     */
    public const MIN_VALIDITY_MINUTES = 0.01;

    public const MAX_VALIDITY_MINUTES = 60;

    /**
     * What be-in applies when no validity is sent.
     */
    public const BE_IN_DEFAULT_VALIDITY_MINUTES = 5;

    protected $table = 'gym_bein_integrations';

    protected $fillable = [
        'gym_id',
        'enabled',
        'api_key',
        'location_id',
        'pod_id',
        'validity_minutes',
        'webhook_endpoint_id',
        'webhook_secret',
        'webhook_token',
        'last_entry_at',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'api_key' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'validity_minutes' => 'float',
        'last_entry_at' => 'datetime',
    ];

    /**
     * Never expose secrets when serialising the model.
     */
    protected $hidden = [
        'api_key',
        'webhook_secret',
        'webhook_token',
    ];

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * Whether members of this gym should get be-in codes instead of our own.
     */
    public function isConfigured(): bool
    {
        return $this->enabled
            && ! empty($this->api_key)
            && (! empty($this->location_id) || ! empty($this->pod_id));
    }

    /**
     * Code lifetime in effect, including be-in's own default.
     */
    public function effectiveValidityMinutes(): float
    {
        return $this->validity_minutes ?? self::BE_IN_DEFAULT_VALIDITY_MINUTES;
    }

    public function hasWebhook(): bool
    {
        return ! empty($this->webhook_secret) && ! empty($this->webhook_token);
    }
}
