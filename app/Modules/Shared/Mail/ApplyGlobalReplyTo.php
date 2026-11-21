<?php

namespace App\Modules\Shared\Mail;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Laravel applies the global "from" address itself but has no global
 * reply-to, so the value saved in the Mail settings group is attached to
 * every outgoing message here, unless the mailable already set one.
 */
class ApplyGlobalReplyTo
{
    public function handle(MessageSending $event): void
    {
        $address = trim((string) config('mail.reply_to.address', ''));

        if ($address === '' || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        if ($event->message->getReplyTo() !== []) {
            return;
        }

        $event->message->addReplyTo(new Address($address, trim((string) config('mail.reply_to.name', ''))));
    }
}
