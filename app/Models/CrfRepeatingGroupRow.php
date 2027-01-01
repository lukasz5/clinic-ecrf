<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CrfRepeatingGroupRow extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'crf_form_instance_id', 'study_build_release_id',
        'group_path', 'position', 'revision', 'status', 'data', 'data_sha256',
        'created_by', 'last_changed_by', 'tombstoned_at', 'tombstoned_by',
        'tombstone_reason',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'revision' => 'integer',
            'data' => 'encrypted:array',
            'tombstoned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $row): void {
            if ($row->status !== 'active' || $row->revision !== 1 || $row->position < 1) {
                throw new LogicException('A repeating group row must start as active revision one with a stable position.');
            }
            $instance = CrfFormInstance::query()->find($row->crf_form_instance_id);
            if (! $instance || $instance->study_id !== $row->study_id
                || $instance->study_build_release_id !== $row->study_build_release_id) {
                throw new LogicException('Repeating group row scope must match its CRF instance.');
            }
            self::assertDataHash($row);
        });
        static::updating(function (self $row): void {
            if ($row->getOriginal('status') === 'tombstoned') {
                throw new LogicException('Tombstoned repeating group rows are immutable.');
            }
            if ($row->isDirty([
                'uuid', 'study_id', 'crf_form_instance_id', 'study_build_release_id',
                'group_path', 'created_by', 'created_at',
            ])) {
                throw new LogicException('Repeating group row identity is immutable.');
            }
            if ($row->revision !== ((int) $row->getOriginal('revision')) + 1) {
                throw new LogicException('Repeating group row revision must increase by one.');
            }
            if (! in_array($row->status, ['active', 'tombstoned'], true)
                || ($row->status === 'tombstoned'
                    && (! $row->tombstoned_at || ! $row->tombstoned_by || trim((string) $row->tombstone_reason) === ''))) {
                throw new LogicException('Invalid repeating group row lifecycle.');
            }
            self::assertDataHash($row);
        });
        static::deleting(fn () => throw new LogicException('Use a repeating group row tombstone instead of deletion.'));
    }

    public function formInstance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function studyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class);
    }

    public function tombstonedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tombstoned_by');
    }

    private static function assertDataHash(self $row): void
    {
        $actual = hash('sha256', CanonicalJson::encode($row->data));
        if (! hash_equals((string) $row->data_sha256, $actual)) {
            throw new LogicException('Repeating group row hash must match its immutable data snapshot.');
        }
    }
}
