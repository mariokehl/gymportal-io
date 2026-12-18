<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Guests Portal URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the separate guests portal application. This is an
    | independent frontend with its own URL, used for guest purchases and
    | payment redirects. Set GUESTS_URL in your .env to override.
    |
    */

    'guests_url' => env('GUESTS_URL', 'https://guests.gymportal.io'),

    /*
    |--------------------------------------------------------------------------
    | Agent API
    |--------------------------------------------------------------------------
    |
    | Limits for writes by AI agents and other automations. They are stricter
    | than the portal on purpose: an agent can retry, loop or be talked into
    | something, a member of staff clicking in the portal cannot.
    |
    */

    'agent' => [
        // Longest pause an agent may set, in months. Longer ones go through the portal.
        'pause_max_months' => (int) env('AGENT_API_PAUSE_MAX_MONTHS', 3),

        // Executed writes per client and minute, and contract changes
        // (cancellations and pauses) per client and day. Hitting a limit
        // answers 429 and notifies the staff of the gym once per window.
        'writes_per_minute' => (int) env('AGENT_API_WRITES_PER_MINUTE', 30),
        'contract_changes_per_day' => (int) env('AGENT_API_CONTRACT_CHANGES_PER_DAY', 10),

        // Days the audit log (agent_api_logs) is kept before model:prune deletes it.
        'log_retention_days' => (int) env('AGENT_API_LOG_RETENTION_DAYS', 180),
    ],

];
