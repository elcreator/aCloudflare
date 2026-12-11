<?php

namespace Elcreator\aCloudflare\Api;

/**
 * A successful Cloudflare v4 answer: `result`, `result_info` and `messages` of the envelope.
 */
final class Response
{
    /**
     * @param mixed $result
     * @param array<string, mixed> $resultInfo
     * @param list<mixed> $messages
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly mixed $result,
        public readonly array $resultInfo = [],
        public readonly array $messages = [],
        public readonly array $headers = [],
    ) {
    }

    public function totalPages(): int
    {
        return max(1, (int) ($this->resultInfo['total_pages'] ?? 1));
    }
}
