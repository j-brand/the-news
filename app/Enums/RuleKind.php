<?php

namespace App\Enums;

/**
 * Filters run before rules and may only hide or mark entries as read.
 */
enum RuleKind: string
{
    case Filter = 'filter';
    case Rule = 'rule';
}
