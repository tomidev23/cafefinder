<?php

namespace App\Enums;

enum SubscriptionWebhookProcessingStatus: string
{
    case RECEIVED = 'received';
    case PROCESSING = 'processing';
    case PROCESSED = 'processed';
    case FAILED = 'failed';
}
