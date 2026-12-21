<?php

namespace App\Services\EInvoice;

/** The request may have reached TTN, but we do not know what became of it. */
class NoAnswer extends \RuntimeException
{
}
