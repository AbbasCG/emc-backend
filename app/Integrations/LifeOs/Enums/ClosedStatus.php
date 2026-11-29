<?php

namespace App\Integrations\LifeOs\Enums;

enum ClosedStatus: string
{
    case Resolved = 'resolved';
    case Unresolved = 'unresolved';
    case Rejected = 'rejected';
}
