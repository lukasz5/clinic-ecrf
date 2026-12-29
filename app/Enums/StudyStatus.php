<?php

namespace App\Enums;

enum StudyStatus: string
{
    case Draft = 'draft';
    case Startup = 'startup';
    case Recruiting = 'recruiting';
    case Active = 'active';
    case Suspended = 'suspended';
    case DatabaseLocked = 'database_locked';
    case Closed = 'closed';
    case Archived = 'archived';

    public function locksConfiguration(): bool
    {
        return in_array($this, [self::DatabaseLocked, self::Closed, self::Archived], true);
    }
}
