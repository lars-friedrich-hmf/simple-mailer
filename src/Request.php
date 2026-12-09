<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Die Teile einer HTTP-Anfrage, die der Handler auswertet. */
final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     */
    public function __construct(
        public readonly string $method = 'GET',
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly string $accept = '',
        public readonly string $origin = '',
        public readonly string $host = '',
        public readonly string $remoteAddr = '',
        public readonly string $path = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $_GET,
            $_POST,
            (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
            (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
            (string) ($_SERVER['HTTP_HOST'] ?? ''),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''),
        );
    }
}
