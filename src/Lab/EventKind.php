<?php

declare(strict_types=1);

namespace App\Lab;

enum EventKind: string
{
    case Published = 'published';
    case Delivered = 'delivered';
    case Handled = 'handled';
    case DuplicateIgnored = 'duplicate_ignored';
    case DuplicateApplied = 'duplicate_applied';
    case Failed = 'failed';
    case RetryScheduled = 'retry_scheduled';
    case GaveUp = 'gave_up';
    case Parked = 'parked';
    case WorkerDied = 'worker_died';
    case OrderStatus = 'order_status';
}
