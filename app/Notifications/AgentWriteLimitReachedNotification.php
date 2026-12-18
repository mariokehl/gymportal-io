<?php

namespace App\Notifications;

use App\Models\Gym;
use App\Models\GymApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells gym staff that an Agent API client hit its write limit, e.g. because
 * an agent runs in a loop. Further writes of that client are refused until
 * the limit window has passed; reads keep working.
 */
class AgentWriteLimitReachedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $limit  per_minute or contract_changes_per_day
     */
    public function __construct(
        public Gym $gym,
        public GymApiClient $client,
        public string $limit,
        public int $max,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'agent_write_limit_reached',
            'title' => 'Agent-API: Schreiblimit erreicht',
            'message' => $this->buildMessage(),
            'client' => [
                'id' => $this->client->id,
                'name' => $this->client->name,
                'token_prefix' => $this->client->token_prefix,
            ],
            'limit' => $this->limit,
            'max' => $this->max,
            'gym_id' => $this->gym->id,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toBroadcast(object $notifiable): array
    {
        return [
            'type' => 'agent_write_limit_reached',
            'title' => 'Agent-API: Schreiblimit erreicht',
            'message' => $this->buildMessage(),
            'gym_id' => $this->gym->id,
        ];
    }

    private function buildMessage(): string
    {
        $window = $this->limit === 'contract_changes_per_day'
            ? "{$this->max} Vertragsänderungen (Kündigungen und Pausen) an einem Tag"
            : "{$this->max} Änderungen in einer Minute";

        return "Der Zugang \"{$this->client->name}\" hat das Limit von {$window} erreicht. "
            .'Weitere Änderungen werden bis zum Ende des Zeitraums abgelehnt. '
            .'Prüfe das Protokoll und sperre den Zugang, falls der Agent fehlerhaft arbeitet.';
    }
}
