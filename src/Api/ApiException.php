<?php

namespace Elcreator\aCloudflare\Api;

use RuntimeException;

/**
 * A Cloudflare API call that failed, with what Cloudflare said about it.
 *
 * `getCode()` is the first Cloudflare error code (`errors[].code`), 0 when there was none
 * (network failure, non-JSON answer). Limits are taken from the answer, never hardcoded: the
 * `Retry-After` header, and a number such as "a maximum of 30 files" in the error messages.
 * It carries no request object, so no header (and no token) travels with it.
 */
final class ApiException extends RuntimeException
{
    /** Codes Cloudflare answers when the token lacks the permission or is not valid. */
    public const AUTH_CODES = [1000, 6003, 6111, 9103, 9106, 9107, 9109, 10000];

    /** Codes Cloudflare answers when the caller is going too fast. */
    public const RATE_CODES = [971, 1015, 10429];

    /**
     * @param list<array{code: int, message: string}> $errors
     */
    public function __construct(
        string $message,
        int $code,
        public readonly int $httpStatus = 0,
        public readonly array $errors = [],
        public readonly string $method = '',
        public readonly string $path = '',
        public readonly ?int $retryAfter = null,
        private readonly ?bool $auth = null,
    ) {
        parent::__construct($message, $code);
    }

    /** The token is missing the permission, or is invalid, expired or IP-restricted. */
    public function isAuthError(): bool
    {
        if ($this->auth !== null) {
            return $this->auth;
        }

        if (in_array($this->httpStatus, [401, 403], true)) {
            return true;
        }

        foreach ($this->errors as $error) {
            if (in_array($error['code'], self::AUTH_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /** Codes of a token that is not valid at all (rather than one lacking a permission). */
    public const BAD_TOKEN_CODES = [1000, 6003, 6111];

    /** A valid token without the permission this call needs (not a bad token: 401, 1000, 6003, 6111). */
    public function isPermissionRefusal(): bool
    {
        return $this->isAuthError() && $this->httpStatus !== 401 && !in_array($this->getCode(), self::BAD_TOKEN_CODES, true);
    }

    public function isRateLimited(): bool
    {
        if ($this->httpStatus === 429) {
            return true;
        }

        foreach ($this->errors as $error) {
            if (in_array($error['code'], self::RATE_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /** Network failure, Cloudflare outage or rate limit: worth retrying later. */
    public function isTransient(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus >= 500 || $this->isRateLimited();
    }

    /**
     * A limit Cloudflare named in its error ("maximum of 30 files", "limit of 100 rules"),
     * or null when it named none.
     */
    public function limit(): ?int
    {
        foreach ($this->errors as $error) {
            if (preg_match('/\b(?:max(?:imum)?|limit|up to|at most)\b(?:\s+(?:of|is|allowed|number of))*\s+(\d+)/i', $error['message'], $match)) {
                return (int) $match[1];
            }
        }

        return null;
    }
}
