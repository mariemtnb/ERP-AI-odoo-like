<?php

namespace App\Services\Pos;

/** Default: no module connected. Tickets carry no fiscal QR code and say so. */
class NoFiscalDataModule implements FiscalDataModule
{
    public function sign(array $ticket): ?array
    {
        return null;
    }

    public function connected(): bool
    {
        return false;
    }
}
