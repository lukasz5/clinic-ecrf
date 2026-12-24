<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;

class PrivacyAdapterNonce extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'adapter_identifier', 'nonce', 'request_method', 'request_path',
        'request_body_sha256', 'signed_at', 'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'signed_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
        ];
    }
}
