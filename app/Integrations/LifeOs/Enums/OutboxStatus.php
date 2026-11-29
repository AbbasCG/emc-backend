<?php

namespace App\Integrations\LifeOs\Enums;

enum OutboxStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case RetryWait = 'retry_wait';
    case Accepted = 'accepted';
    case Confirmed = 'confirmed';
    case Dead = 'dead';
    case Superseded = 'superseded';
    case Abandoned = 'abandoned';
}
