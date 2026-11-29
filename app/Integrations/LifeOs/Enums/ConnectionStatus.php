<?php

namespace App\Integrations\LifeOs\Enums;

enum ConnectionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Paused = 'paused';
    case NeedsAttention = 'needs_attention';
    case Disconnected = 'disconnected';
}
