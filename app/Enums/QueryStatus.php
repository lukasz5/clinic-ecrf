<?php

namespace App\Enums;

enum QueryStatus: string
{
    case Open = 'open';
    case Answered = 'answered';
    case Resolved = 'resolved';
    case Closed = 'closed';
}
