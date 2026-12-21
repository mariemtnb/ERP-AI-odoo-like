<?php

namespace App\Exceptions;

/** A sale refused by credit control; carries the reasons for the UI. */
class CreditBlocked extends InvalidTransition
{
    /** @param array<int,array{code: string, message: string}> $issues */
    public function __construct(public array $issues)
    {
        parent::__construct('Credit control: '.implode(' ', array_column($issues, 'message')));
    }
}
