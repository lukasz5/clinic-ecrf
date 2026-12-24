<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CrfRuleExecution extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'study_id', 'crf_form_instance_id', 'study_build_release_id',
        'crf_form_id', 'instance_revision', 'trigger', 'scope', 'rule_id',
        'status', 'severity', 'engine_version', 'input_snapshot', 'output_snapshot',
        'input_sha256', 'schema_sha256', 'output_sha256', 'executed_by', 'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'instance_revision' => 'integer',
            'input_snapshot' => 'encrypted:array',
            'output_snapshot' => 'encrypted:array',
            'executed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $execution): void {
            $instance = CrfFormInstance::query()->find($execution->crf_form_instance_id);
            if (! $instance || $instance->study_id !== $execution->study_id
                || $instance->study_build_release_id !== $execution->study_build_release_id
                || $instance->crf_form_id !== $execution->crf_form_id) {
                throw new LogicException('CRF rule execution scope must match its form instance.');
            }
            $inputHash = hash('sha256', CanonicalJson::encode($execution->input_snapshot));
            $outputHash = hash('sha256', CanonicalJson::encode($execution->output_snapshot));
            if (! hash_equals((string) $execution->input_sha256, $inputHash)
                || ! hash_equals((string) $execution->output_sha256, $outputHash)) {
                throw new LogicException('CRF rule execution hashes must match their immutable snapshots.');
            }
        });
        static::updating(fn () => throw new LogicException('CRF rule execution evidence is append-only.'));
        static::deleting(fn () => throw new LogicException('CRF rule execution evidence is append-only.'));
    }

    public function formInstance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(CrfForm::class, 'crf_form_id');
    }

    public function studyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class);
    }
}
