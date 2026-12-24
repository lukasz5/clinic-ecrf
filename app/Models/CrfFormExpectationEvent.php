<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

class CrfFormExpectationEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'study_id', 'crf_form_expectation_id', 'from_status', 'to_status',
        'reason_code', 'reason_text', 'actor_id', 'occurred_at', 'evidence_sha256', 'created_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            $expectation = CrfFormExpectation::query()->find($event->crf_form_expectation_id);
            if (! $expectation || $expectation->study_id !== $event->study_id
                || ! hash_equals($event->evidence_sha256, self::evidenceHash($event))) {
                throw new LogicException('CRF expectation event scope or evidence hash is invalid.');
            }
        });
        static::updating(fn () => throw new LogicException('CRF expectation events are append-only.'));
        static::deleting(fn () => throw new LogicException('CRF expectation events are append-only.'));
    }

    public static function evidenceHash(self|array $event): string
    {
        $value = $event instanceof self ? $event->getAttributes() : $event;

        return hash('sha256', CanonicalJson::encode([
            'uuid' => $value['uuid'],
            'study_id' => (int) $value['study_id'],
            'crf_form_expectation_id' => (int) $value['crf_form_expectation_id'],
            'from_status' => $value['from_status'] ?? null,
            'to_status' => $value['to_status'],
            'reason_code' => $value['reason_code'],
            'reason_text' => $value['reason_text'] ?? null,
            'actor_id' => isset($value['actor_id']) ? (int) $value['actor_id'] : null,
            'occurred_at' => Carbon::parse($value['occurred_at'])->utc()->toIso8601String(),
        ]));
    }

    public function expectation(): BelongsTo
    {
        return $this->belongsTo(CrfFormExpectation::class, 'crf_form_expectation_id');
    }
}
