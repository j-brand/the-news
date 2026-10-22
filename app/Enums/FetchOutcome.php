<?php

namespace App\Enums;

enum FetchOutcome: string
{
    case Ok = 'ok';
    case NotModified = 'not_modified';
    case Error = 'error';
}
