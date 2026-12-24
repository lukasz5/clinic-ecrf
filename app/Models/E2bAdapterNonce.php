<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;

class E2bAdapterNonce extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_e2b_adapter_nonces';

    protected $fillable = [
        'uuid', 'adapter_identifier', 'nonce', 'request_method', 'request_path',
        'request_body_sha256', 'signed_at', 'consumed_at',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'consumed_at' => 'datetime'];
    }
}
