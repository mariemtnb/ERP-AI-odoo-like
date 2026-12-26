<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Mail\SaleDocumentMail;
use App\Models\CompanyProfile;
use App\Models\Notification;
use App\Models\QuoteResponse;
use App\Models\Sale;
use App\Models\User;
use App\Support\PrintPdf as Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Quotes answered online: a draft sale is shared by its secret link, and the
 * customer accepts and signs it, or refuses it, without an account.
 *
 * What is signed is frozen: the signed PDF is stored with its fingerprint, the
 * name, the time and the address it came from. This is a simple electronic
 * signature, not one backed by a certificate.
 */
class QuoteService
{
    /** sent | accepted | refused | expired, or null when this is no shared quote. */
    public static function state(Sale $sale): ?string
    {
        if ($r = $sale->quoteResponse) {
            return $r->decision;
        }
        if ($sale->status !== Sale::STATUS_DRAFT || ! $sale->portal_token) {
            return null;
        }

        return self::expired($sale) ? 'expired' : 'sent';
    }

    public static function expired(Sale $sale): bool
    {
        return $sale->quote_valid_until !== null && $sale->quote_valid_until->toDateString() < self::today();
    }

    public static function url(Sale $sale): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/portal/sales/'.$sale->ensureToken();
    }

    /**
     * Get a sale ready to be shared. A quote gets a validity date (renewed when
     * it is over); `reopen` lets the customer answer again after a refusal.
     */
    public static function share(Sale $sale, ?string $validUntil = null, bool $reopen = false): string
    {
        if ($sale->status === Sale::STATUS_CANCELLED) {
            throw new InvalidTransition('This sale is cancelled: it can no longer be shared.');
        }
        if ($sale->status === Sale::STATUS_DRAFT) {
            DB::transaction(function () use ($sale, $validUntil, $reopen) {
                Sale::lockForUpdate()->find($sale->id);
                $answer = $sale->quoteResponse()->first();
                if ($reopen && $answer?->decision === QuoteResponse::REFUSED) {
                    $answer->update(['superseded_at' => now()]);
                    $answer = null;
                }
                if (! $answer && ($validUntil || ! $sale->quote_valid_until || self::expired($sale))) {
                    $days = (int) CompanyProfile::current()->quote_validity_days;
                    $sale->update(['quote_valid_until' => $validUntil ?? now('Africa/Tunis')->addDays($days)->toDateString()]);
                }
            });
            $sale->unsetRelation('quoteResponse');
        }

        return self::url($sale);
    }

    /** Fingerprint of what the customer reads; an answer to anything else is refused. */
    public static function contentHash(Sale $sale): string
    {
        return hash('sha256', json_encode([
            $sale->number, $sale->customer_id, (string) $sale->total_amount, $sale->quote_valid_until?->toDateString(),
            $sale->lines->sortBy('id')->map(fn ($l) => [$l->product_id, (string) $l->quantity, (string) $l->unit_price,
                (string) $l->discount_pct, (string) $l->tax_rate])->values()->all(),
        ]));
    }

    /** @param array{name:string, role?:?string, signature?:?string, hash:string, ip?:?string, agent?:?string} $in */
    public static function accept(Sale $sale, array $in): QuoteResponse
    {
        $image = self::cleanSignature($in['signature'] ?? null);
        $path = null;
        try {
            $response = DB::transaction(function () use ($sale, $in, $image, &$path) {
                $locked = self::lockAnswerable($sale, $in['hash']);
                $response = self::record($locked, QuoteResponse::ACCEPTED, $in);
                $pdf = self::render($locked, $response, $image);
                $path = "quotes/{$locked->id}/".bin2hex(random_bytes(8)).'.pdf';
                if (! Storage::disk('local')->put($path, $pdf)) {
                    throw new \RuntimeException('The signed quote could not be stored.');
                }
                $response->update(['pdf_path' => $path, 'pdf_sha256' => hash('sha256', $pdf)]);

                return $response;
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $sale->refresh();
        $problem = CompanyProfile::current()->quote_auto_confirm ? self::confirm($sale) : null;
        $confirmed = $sale->status === Sale::STATUS_CONFIRMED;
        self::alert($sale, [
            'type' => 'quote.accepted', 'severity' => $problem ? Notification::WARNING : Notification::INFO,
            'title' => "Devis {$sale->number} accepté par {$response->signer_name}",
            'body' => "{$response->total_amount} TND. ".($confirmed ? 'La vente est confirmée.'
                : ($problem ? "La vente n'a pas pu être confirmée : {$problem}" : 'Il reste à confirmer la vente.')),
        ], $response);
        self::mailSignedCopy($sale, $response);

        return $response;
    }

    /** @param array{name?:?string, reason?:?string, hash:string, ip?:?string, agent?:?string} $in */
    public static function refuse(Sale $sale, array $in): QuoteResponse
    {
        $response = DB::transaction(fn () => self::record(self::lockAnswerable($sale, $in['hash']), QuoteResponse::REFUSED, $in));
        $sale->refresh();
        self::alert($sale, [
            'type' => 'quote.refused', 'severity' => Notification::WARNING,
            'title' => "Devis {$sale->number} refusé par ".($sale->customer?->name ?? 'le client'),
            'body' => $response->reason !== '' ? "Motif : {$response->reason}" : 'Aucun motif indiqué.',
        ], $response);

        return $response;
    }

    /** The signed copy when there is one, else the quote (or order) as it stands. */
    public static function pdf(Sale $sale): string
    {
        $r = $sale->quoteResponse;
        if ($r?->pdf_path) {
            $pdf = Storage::disk('local')->get($r->pdf_path);
            if ($pdf === null || ! hash_equals((string) $r->pdf_sha256, hash('sha256', $pdf))) {
                throw new InvalidTransition('The signed copy is missing or was altered: restore it from a backup.');
            }

            return $pdf;
        }

        return self::render($sale, null, null);
    }

    // ---------------- internals ----------------

    private static function today(): string
    {
        return now('Africa/Tunis')->toDateString();
    }

    /** Lock the sale and check it can still be answered, as it was shown. */
    private static function lockAnswerable(Sale $sale, string $hash): Sale
    {
        $sale = Sale::lockForUpdate()->findOrFail($sale->id)->load('lines.product', 'customer', 'quoteResponse');
        if ($sale->quoteResponse) {
            throw new InvalidTransition('This quote has already been answered.');
        }
        if ($sale->status !== Sale::STATUS_DRAFT || $sale->lines->isEmpty()) {
            throw new InvalidTransition('This quote can no longer be answered.');
        }
        if (self::expired($sale)) {
            throw new InvalidTransition('This quote has expired. Please ask for a new one.');
        }
        if (! hash_equals(self::contentHash($sale), $hash)) {
            throw new InvalidTransition('This quote has changed since you opened it. Reload the page and read it again.');
        }

        return $sale;
    }

    private static function record(Sale $sale, string $decision, array $in): QuoteResponse
    {
        return QuoteResponse::create([
            'sale_id' => $sale->id, 'decision' => $decision,
            'signer_name' => trim((string) ($in['name'] ?? '')), 'signer_role' => trim((string) ($in['role'] ?? '')),
            'reason' => trim((string) ($in['reason'] ?? '')), 'total_amount' => $sale->total_amount,
            'content_hash' => $in['hash'], 'ip' => (string) ($in['ip'] ?? ''),
            'user_agent' => mb_substr(mb_scrub((string) ($in['agent'] ?? '')), 0, 300),
        ]);
    }

    private static function render(Sale $sale, ?QuoteResponse $response, ?string $signature): string
    {
        $sale->loadMissing('lines.product', 'customer', 'invoice');

        return Pdf::loadView('reports.invoice', [
            'invoice' => $sale->invoice ?: (object) ['number' => $sale->number, 'issued_at' => $sale->created_at],
            'sale' => $sale, 'response' => $response, 'signature' => $signature,
        ])->output();
    }

    /** Redraw the drawn signature as our own small PNG, so nothing foreign reaches the PDF. */
    private static function cleanSignature(?string $dataUrl): ?string
    {
        if (! $dataUrl) {
            return null;
        }
        $raw = str_starts_with($dataUrl, 'data:image/png;base64,') ? base64_decode(substr($dataUrl, 22), true) : false;
        $size = $raw ? @getimagesizefromstring($raw) : false;
        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] > 2000 || $size[1] > 1000 || ! ($src = @imagecreatefromstring($raw))) {
            throw new InvalidTransition('The signature could not be read. Please draw it again.');
        }
        $w = min(600, $size[0]);
        $h = max(1, (int) round($size[1] * $w / $size[0]));
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        imagepng($out);

        return base64_encode((string) ob_get_clean());
    }

    /** Confirm the accepted sale; returns why not, when it cannot be. */
    private static function confirm(Sale $sale): ?string
    {
        $actor = $sale->creator?->is_active ? $sale->creator
            : User::where('role', 'admin')->where('is_active', true)->orderBy('id')->first();
        if (! $actor) {
            return 'aucun utilisateur actif.';
        }
        try {
            DocumentService::confirmSale(Sale::findOrFail($sale->id), $actor);
        } catch (\App\Exceptions\CreditBlocked|InvalidTransition|\App\Exceptions\InsufficientStock $e) {
            return $e->getMessage();
        } catch (\Throwable $e) {
            report($e); // the customer's signature stands whatever happens here

            return 'erreur inattendue, à confirmer à la main.';
        } finally {
            $sale->refresh();
        }

        return null;
    }

    /** Tell the managers, and the seller who made the quote. */
    private static function alert(Sale $sale, array $attrs, QuoteResponse $response): void
    {
        $attrs += ['category' => 'sales', 'link' => '/sales', 'subject_type' => 'sale', 'subject_id' => $sale->id,
            'dedupe_key' => "quote_response:{$response->id}"];
        NotificationService::notifyRoles(['admin', 'manager'], $attrs);
        if ($sale->creator?->is_active && ! in_array($sale->creator->role, ['admin', 'manager'], true)) {
            NotificationService::notify($sale->creator, $attrs);
        }
    }

    private static function mailSignedCopy(Sale $sale, QuoteResponse $response): void
    {
        if (! $sale->customer?->email) {
            return;
        }
        try {
            Mail::to($sale->customer->email)->send(new SaleDocumentMail(
                $sale, self::url($sale), (string) Storage::disk('local')->get($response->pdf_path), 'signed'));
        } catch (\Throwable $e) {
            report($e); // best effort: the copy stays on the portal
        }
    }
}
