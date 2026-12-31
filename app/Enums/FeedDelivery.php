<?php

namespace App\Enums;

/**
 * Whether a feed still brings articles, as the reader shows it. Unlike
 * FeedHealth (technical, per fetch) it ignores short outages and also covers
 * feeds that answer fine but have run dry.
 */
enum FeedDelivery: string
{
    case Ok = 'ok';
    /** Cannot be fetched for days, or given up on. */
    case Failing = 'failing';
    /** Can be fetched, but nothing new for a long time. */
    case Silent = 'silent';
}
