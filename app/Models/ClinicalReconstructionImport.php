<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ClinicalReconstructionImport extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'source_contract', 'status', 'package',
        'package_sha256', 'manifest_sha256', 'verification_result', 'imported_by',
        'verified_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'package' => 'encrypted:array',
            'verification_result' => 'array',
            'verified_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $import): void {
            if (! in_array($import->status, ['verified', 'rejected'], true)) {
                throw new LogicException('Invalid reconstruction import status.');
            }
            if (! is_array($import->package)
                || ! hash_equals($import->package_sha256, hash('sha256', CanonicalJson::encode($import->package)))) {
                throw new LogicException('Reconstruction package hash mismatch.');
            }
        });
        static::updating(fn () => throw new LogicException('Reconstruction imports are immutable staging evidence.'));
        static::deleting(fn () => throw new LogicException('Reconstruction imports are immutable staging evidence.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
