<?php

namespace App\Services\Pos;

/**
 * Connection point for the ministry's "module de données fiscales" (S-MDF or E-MDF).
 *
 * The module signs a ticket before it is recorded and printed, and returns the
 * QR code content. Its API is only given to registered software publishers on
 * homologation.nacef.tn, so the ERP ships without an implementation: see
 * docs/CAISSE-NACEF.md. Bind the real client in AppServiceProvider.
 */
interface FiscalDataModule
{
    /**
     * Sign a ticket. Returns null when no module is connected; an implementation
     * must throw InvalidTransition when a connected module refuses to sign.
     *
     * @param  array<string,mixed>  $ticket
     * @return array{imdf: string, reference: string, mode: string, qr: string}|null
     */
    public function sign(array $ticket): ?array;

    public function connected(): bool;
}
