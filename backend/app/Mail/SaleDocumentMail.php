<?php

namespace App\Mail;

use App\Models\CompanyProfile;
use App\Models\Sale;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Emails a quote, an invoice or a signed quote to the customer, in the
 * company's language, with the PDF attached and the link to their portal page.
 */
class SaleDocumentMail extends Mailable
{
    /** Per language and kind: subject, sentence, button. */
    private const TEXT = [
        'fr' => [
            'hello' => 'Bonjour', 'link' => 'Ou copiez ce lien dans votre navigateur :', 'until' => 'Offre valable jusqu\'au',
            'quote' => ['Devis', 'Veuillez trouver ci-joint votre devis. Vous pouvez l\'accepter et le signer en ligne.', 'Voir et signer le devis'],
            'invoice' => ['Facture', 'Veuillez trouver ci-joint votre facture.', 'Voir la facture'],
            'signed' => ['Devis signé', 'Merci, vous avez accepté ce devis. Votre copie signée est jointe.', 'Voir le devis'],
        ],
        'en' => [
            'hello' => 'Hello', 'link' => 'Or paste this link into your browser:', 'until' => 'Offer valid until',
            'quote' => ['Quote', 'Please find your quote attached. You can accept and sign it online.', 'View and sign the quote'],
            'invoice' => ['Invoice', 'Please find your invoice attached.', 'View the invoice'],
            'signed' => ['Signed quote', 'Thank you, you have accepted this quote. Your signed copy is attached.', 'View the quote'],
        ],
        'ar' => [
            'hello' => 'مرحبا', 'link' => 'أو انسخ هذا الرابط في متصفحك:', 'until' => 'العرض صالح إلى غاية',
            'quote' => ['عرض أسعار', 'تجدون عرض الأسعار مرفقا. يمكنكم قبوله وإمضاؤه عبر الإنترنت.', 'عرض وإمضاء'],
            'invoice' => ['فاتورة', 'تجدون فاتورتكم مرفقة.', 'عرض الفاتورة'],
            'signed' => ['عرض أسعار ممضى', 'شكرا، لقد قبلتم عرض الأسعار. نسختكم الممضاة مرفقة.', 'عرض الوثيقة'],
        ],
    ];

    public string $lang;

    public array $text;

    public function __construct(
        public Sale $sale,
        public string $portalUrl,
        public string $pdf,          // raw PDF bytes
        public string $kind,         // quote | invoice | signed
    ) {
        $locale = CompanyProfile::current()->locale;
        $this->lang = isset(self::TEXT[$locale]) ? $locale : 'fr';
        $all = self::TEXT[$this->lang];
        [$label, $body, $button] = $all[$kind];
        $this->text = ['label' => $label, 'body' => $body, 'button' => $button, 'hello' => $all['hello'], 'link' => $all['link'], 'until' => $all['until']];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->text['label']} {$this->sale->number}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.sale-document');
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->pdf, "{$this->sale->number}.pdf")
                ->withMime('application/pdf'),
        ];
    }
}
