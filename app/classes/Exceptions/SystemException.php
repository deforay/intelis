<?php

namespace App\Exceptions;

use Override;
use Exception;
use Throwable;

class SystemException extends Exception
{
    /** @var array<string, mixed> */
    private array $logContext = [];

    private ?string $publicMessage = null;

    public function __construct($message = "", $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Details for the error handler's log entry, such as the lab a request came
     * from. A page passes them here instead of logging the failure itself, so the
     * failure is logged once, with the error ID the caller sees.
     *
     * @param array<string, mixed> $context
     */
    public function withLogContext(array $context): static
    {
        $this->logContext = $context + $this->logContext;
        return $this;
    }

    /** @return array<string, mixed> */
    public function logContext(): array
    {
        return $this->logContext;
    }

    /**
     * A refusal whose message the caller may see, in production too: what to fix
     * in the request. Pass it translated. It must name nothing the caller did not
     * send: no lab name, no token state.
     */
    public static function refusal(string $message, int $code = 400): static
    {
        $refusal = new static($message, $code);
        $refusal->publicMessage = $message;
        // Where the endpoint refused, not this line: the log names that place.
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
        if (isset($caller['file'], $caller['line'])) {
            $refusal->file = $caller['file'];
            $refusal->line = $caller['line'];
        }
        return $refusal;
    }

    /** The message the caller may see, or null when only the log may have it. */
    public function publicMessage(): ?string
    {
        return $this->publicMessage;
    }

    // custom string representation of object
    #[Override]
    public function __toString(): string
    {
        return self::class ?? __FILE__ . ": [$this->code]: $this->message" . PHP_EOL;
    }
}
