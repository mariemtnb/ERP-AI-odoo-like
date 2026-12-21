<?php

namespace App\Mail;

use App\Models\CustomerReminder;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A relance by email, with the letter attached as PDF. */
class ReminderMail extends Mailable
{
    public function __construct(public CustomerReminder $reminder, public string $body, public string $pdf, public string $company)
    {
    }

    public function envelope(): Envelope
    {
        $subject = match ((int) $this->reminder->level) {
            1 => 'Rappel de paiement',
            2 => 'Deuxième rappel de paiement',
            default => 'Mise en demeure de payer',
        };

        return new Envelope(subject: "{$subject} — {$this->company}");
    }

    public function content(): Content
    {
        return new Content(htmlString: nl2br(e($this->body)));
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, "relance-{$this->reminder->id}.pdf")->withMime('application/pdf')];
    }
}
