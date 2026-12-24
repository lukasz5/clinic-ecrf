<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class BlindBreakRequest extends Model
{
    protected $table = 'regulated_blind_break_requests';

    protected $fillable = ['uuid', 'randomization_id', 'reason', 'status', 'requested_by', 'approved_by', 'approved_at', 'unblinded_at'];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'approved_at' => 'datetime', 'unblinded_at' => 'datetime'];
    }

    public function randomization(): BelongsTo
    {
        return $this->belongsTo(RtmsRandomization::class, 'randomization_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            if ($request->isDirty(['randomization_id', 'reason', 'requested_by'])
                || $request->getOriginal('status') !== 'pending'
                || $request->status !== 'approved'
                || $request->approved_by === null
                || $request->approved_at === null
                || $request->unblinded_at === null
                || $request->approved_by === $request->requested_by) {
                throw new LogicException('Invalid planned blind break transition.');
            }
        });
        static::deleting(fn () => throw new LogicException('Blind break evidence is append-only.'));
    }
}
