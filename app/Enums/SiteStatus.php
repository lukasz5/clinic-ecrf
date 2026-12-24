<?php

namespace App\Enums;

enum SiteStatus: string
{
    case Startup = 'startup';
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';
}
