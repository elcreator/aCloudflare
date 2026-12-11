<?php

namespace Elcreator\aCloudflare\Manager;

use RuntimeException;

/**
 * A refusal of a manager or agent action, with the HTTP status the page gets and, for invalid
 * input, field => message. The message is already translated and never holds the token.
 */
final class ActionException extends RuntimeException
{
    /**
     * @param array<string, string> $errors field => message
     */
    public function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(): self
    {
        return new self('forbidden', \Elcreator\aCloudflare\Support\Lang::get('denied'), 403);
    }

    /** @param array<string, string> $errors */
    public static function invalid(array $errors): self
    {
        return new self('invalid', (string) reset($errors), 422, $errors);
    }
}
