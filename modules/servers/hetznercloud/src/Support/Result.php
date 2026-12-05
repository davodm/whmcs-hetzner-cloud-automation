<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Support;

/**
 * Outcome of a feature call. toArray() is the shape every hetznercloud_*
 * wrapper has always returned.
 */
final class Result
{
    private function __construct(
        public readonly bool $success,
        public readonly string $message,
        public readonly mixed $data,
    ) {
    }

    public static function ok(string $message = '', mixed $data = null): self
    {
        return new self(true, $message, $data);
    }

    public static function fail(string $message, mixed $data = null): self
    {
        return new self(false, $message, $data);
    }

    /** @return array{success:bool,message:string,data:mixed} */
    public function toArray(): array
    {
        return ['success' => $this->success, 'message' => $this->message, 'data' => $this->data];
    }
}
