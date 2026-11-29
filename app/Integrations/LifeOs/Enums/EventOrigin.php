<?php

namespace App\Integrations\LifeOs\Enums;

enum EventOrigin: string
{
    case Live = 'live';
    case InitialSync = 'initial_sync';
    case Reconnect = 'reconnect';
    case Resync = 'resync';
}
