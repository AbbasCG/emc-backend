<?php

namespace App\Integrations\LifeOs\Enums;

enum EventReason: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Assigned = 'assigned';
    case Unassigned = 'unassigned';
    case Closed = 'closed';
    case Reopened = 'reopened';
    case Resync = 'resync';
}
