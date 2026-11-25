<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class ServiceReadError extends RuntimeException
{
    public function __construct(int $status, private readonly string $retryAfter = '')
    {
        parent::__construct("Posting-service returned HTTP $status.",$status);
    }

    public function retryAt(int $now): int
    {
        if (!in_array($this->getCode(),[429,503],true) || $this->retryAfter === '') { return $now; }
        if (!ctype_digit($this->retryAfter)) { return strtotime($this->retryAfter,$now) ?: $now; }
        $seconds = ltrim($this->retryAfter,'0');
        $limit = (string)(PHP_INT_MAX - $now);
        if (strlen($seconds) > strlen($limit) || (strlen($seconds) === strlen($limit) && strcmp($seconds,$limit) > 0)) {
            return PHP_INT_MAX;
        }
        return $now + (int)$seconds;
    }
}
