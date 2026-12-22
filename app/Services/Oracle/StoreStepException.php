<?php

namespace App\Services\Oracle;

/** Inspection / Deliver step error — controller ise JSON response me badalta hai */
class StoreStepException extends \RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 422, public array $errors = [])
    {
        parent::__construct($message);
    }
}