<?php

namespace App\Enums;

enum FormStatus: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Signed = 'signed';
    case Locked = 'locked';
}
