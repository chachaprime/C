<?php

namespace App\Data\Payments;

enum WebhookProcessingState: string
{
    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';
    case Conflict = 'conflict';
    case NeedsReview = 'needs_review';
}
