<?php

namespace App\Listeners;

use App\Mail\InvoiceMail;
use App\Models\DocumentDelivery;
use Illuminate\Mail\Events\MessageSent;

/**
 * G0-05: marks a delivery as sent once the mail transport accepted the message. Registered by
 * Laravel's listener discovery (app/Listeners).
 */
class MarkDocumentDeliverySent
{
    public function handle(MessageSent $event): void
    {
        $id = $event->message->getHeaders()->get(InvoiceMail::DELIVERY_HEADER)?->getBodyAsString();

        if ($id && ctype_digit($id)) {
            DocumentDelivery::mark((int) $id, DocumentDelivery::STATUS_SENT);
        }
    }
}
