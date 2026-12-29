<?php

namespace App\Services\Clinical;

use App\Models\Study;
use Illuminate\Validation\ValidationException;

/**
 * Sites, form versions, consent documents and protocol changes belong to what the closeout
 * summary describes, so they stop changing once the database is locked.
 */
class StudyConfigurationGate
{
    /** Call inside a transaction: the study row stays locked until it ends. */
    public function assertOpen(Study $study): void
    {
        $current = Study::query()->whereKey($study->getKey())->lockForUpdate()->firstOrFail();

        if ($current->status->locksConfiguration()) {
            throw ValidationException::withMessages([
                'operational_state' => 'Baza badania jest zablokowana albo badanie zakończono. Nie można już zmieniać ośrodków, formularzy, zgód ani protokołu.',
            ]);
        }
    }
}
