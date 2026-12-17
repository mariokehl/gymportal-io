<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GymLegalUrl extends Model
{
    use HasFactory;

    const TYPE_TERMS_AND_CONDITIONS = 'terms_and_conditions';

    const TYPE_CANCELLATION_POLICY = 'cancellation_policy';

    const TYPE_PRIVACY_POLICY = 'privacy_policy';

    const TYPE_TERMS_OF_USE = 'terms_of_use';

    const TYPE_PRICING = 'pricing';

    const TYPE_CONTRACT_CONCLUSION = 'contract_conclusion';

    /**
     * Legal texts a member has to accept or acknowledge when concluding a
     * contract online. They are recorded in the consent log.
     */
    public const CONTRACT_CONSENT_TYPES = [
        self::TYPE_TERMS_AND_CONDITIONS,
        self::TYPE_CANCELLATION_POLICY,
        self::TYPE_PRIVACY_POLICY,
    ];

    protected $fillable = [
        'gym_id',
        'type',
        'url',
        'version',
        'valid_from',
    ];

    protected $casts = [
        'valid_from' => 'date',
    ];

    /**
     * All document types with their German labels.
     *
     * @return array<string, string> Label per type
     */
    public static function getTypes(): array
    {
        return [
            self::TYPE_TERMS_AND_CONDITIONS => 'Allgemeine Geschäftsbedingungen',
            self::TYPE_CANCELLATION_POLICY => 'Widerrufsbelehrung',
            self::TYPE_PRIVACY_POLICY => 'Datenschutzerklärung',
            self::TYPE_TERMS_OF_USE => 'Nutzungsbedingungen',
            self::TYPE_PRICING => 'Tarife',
            self::TYPE_CONTRACT_CONCLUSION => 'Vertragsabschluss',
        ];
    }

    /**
     * German label of a document type.
     *
     * @param  string  $type  Document type, one of the TYPE_* constants
     * @return string The label, or the type itself if it is unknown
     */
    public static function getTypeLabel(string $type): string
    {
        return self::getTypes()[$type] ?? $type;
    }

    /**
     * The gym the document belongs to.
     *
     * @return BelongsTo<Gym, $this>
     */
    public function gym()
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * German label of this document (label attribute).
     *
     * @return string The label of the document type
     */
    public function getLabelAttribute(): string
    {
        return self::getTypeLabel($this->type);
    }

    /**
     * Version label of the text as referenced in the consent log. Falls back
     * to the time of the last change when the operator set no label.
     *
     * @return string The version label, e.g. "2026-01" or "auto-2026-01-05T10:30"
     */
    public function versionLabel(): string
    {
        if (! empty($this->version)) {
            return $this->version;
        }

        return 'auto-'.($this->updated_at ?? $this->created_at ?? now())->copy()->utc()->format('Y-m-d\TH:i');
    }
}
