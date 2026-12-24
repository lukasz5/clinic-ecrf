<?php

namespace App\Enums;

enum SubjectStatus: string
{
    case Screened = 'screened';
    case ScreenFailed = 'screen_failed';
    case Enrolled = 'enrolled';
    case Randomized = 'randomized';
    case Active = 'active';
    case Withdrawn = 'withdrawn';
    case Completed = 'completed';
}
