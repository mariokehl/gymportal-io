<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;

/**
 * One line per Agent API request: who asked what about which member, the
 * status and whether data changed. Never request or response bodies.
 *
 * For an executed write `changes` holds what is needed to trace and undo it:
 * old and new value of changed contact fields and contract dates, and for a
 * note only the line that was appended. Lines are pruned after
 * gymportal.agent.log_retention_days, and the values in `changes` are removed
 * when the member is deleted.
 */
class AgentApiLog extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    protected $fillable = [
        'gym_id',
        'gym_api_client_id',
        'method',
        'path',
        'ability',
        'member_id',
        'status',
        'changed_data',
        'summary',
        'changes',
        'ip',
    ];

    protected function casts(): array
    {
        return [
            'changed_data' => 'boolean',
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Stores one line for a request of the given client. Gym, ability and
     * member come from what AuthenticateAgent and the controller attached to
     * the request.
     */
    public static function record(
        Request $request,
        GymApiClient $client,
        int $status,
        bool $changedData = false,
        ?string $summary = null,
        ?array $changes = null,
    ): self {
        return self::create([
            'gym_id' => $client->gym_id,
            'gym_api_client_id' => $client->id,
            'method' => $request->method(),
            'path' => substr($request->path(), 0, 255),
            'ability' => $request->attributes->get('agent_ability'),
            'member_id' => $request->attributes->get('agent_member_id'),
            'status' => $status,
            'changed_data' => $changedData,
            'summary' => $summary === null ? null : substr($summary, 0, 255),
            'changes' => $changes,
            'ip' => $request->ip(),
        ]);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays((int) config('gymportal.agent.log_retention_days')));
    }

    /**
     * Removes the personal values a deleted member left in the log. The lines
     * stay, so it remains visible which client changed what and when.
     */
    public static function forgetMember(Member $member): void
    {
        static::where('member_id', $member->id)
            ->whereNotNull('changes')
            ->update(['changes' => null]);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(GymApiClient::class, 'gym_api_client_id');
    }
}
