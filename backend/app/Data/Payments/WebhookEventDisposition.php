<?php

namespace App\Data\Payments;

enum WebhookEventDisposition: string
{
    case New = 'new';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
}
