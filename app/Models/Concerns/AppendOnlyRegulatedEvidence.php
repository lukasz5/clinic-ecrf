<?php

namespace App\Models\Concerns;

use LogicException;

trait AppendOnlyRegulatedEvidence
{
    protected static function bootAppendOnlyRegulatedEvidence(): void
    {
        static::updating(fn () => throw new LogicException('Regulated evidence is append-only.'));
        static::deleting(fn () => throw new LogicException('Regulated evidence is append-only.'));
    }
}
