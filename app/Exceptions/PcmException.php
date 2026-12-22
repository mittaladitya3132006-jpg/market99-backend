<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class PcmException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        string $message,
        public int $status = 422,
        public array $details = []
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code'    => $this->errorCode,
                'message' => $this->getMessage(),
                'details' => $this->details,
            ],
        ], $this->status);
    }

    public static function forbidden(string $msg = 'Not allowed'): self
    {
        return new self('FORBIDDEN', $msg, 403);
    }

    public static function notFound(string $msg = 'Not found'): self
    {
        return new self('NOT_FOUND', $msg, 404);
    }
}
