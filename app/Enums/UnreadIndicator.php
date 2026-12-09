<?php

namespace App\Enums;

/**
 * How the reader's drawer shows unread articles of a folder: as a number or
 * just a dot. Folders with a dot do not count towards the overall total.
 */
enum UnreadIndicator: string
{
    case Count = 'count';
    case Dot = 'dot';
}
