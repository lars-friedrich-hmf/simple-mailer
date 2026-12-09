<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/**
 * Limit je IP, Limit insgesamt und Einmal-Token in einer gemeinsamen Datei (limit.json).
 * Gespeichert werden nur IP-Hash, Zeitpunkt und Token-Kennung.
 */
final class RateLimiter
{
    public const OK = 'ok';
    public const USED = 'used';
    public const LIMIT = 'limit';
    public const TOTAL = 'total';

    /** Wahr, wenn limit.json beim letzten Zugriff unlesbar war und neu begonnen wurde. */
    public bool $wasCorrupt = false;

    public function __construct(private readonly string $storage)
    {
    }

    /**
     * Kennung des Absenders: HMAC der IP. Bei IPv6 zählt nur das /64-Netz, weil ein
     * einzelner Anschluss dort beliebig viele Adressen hat.
     */
    public static function clientKey(string $ip, string $secret): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && !str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF")) {
            $ip = bin2hex(substr($packed, 0, 8)) . '/64';
        }
        return substr(hash_hmac('sha256', 'ip:' . $ip, $secret), 0, 24);
    }

    /**
     * Prüft Einmal-Token und Limits und trägt die Anfrage ein, wenn alles passt.
     *
     * @param int $maxTotalPerHour Obergrenze über alle Absender, 0 schaltet sie ab
     * @throws \RuntimeException wenn der Speicherordner nicht beschreibbar ist
     */
    public function register(string $clientKey, string $tokenId, int $now, int $maxPerHour, int $maxTotalPerHour = 0): string
    {
        return $this->locked(function (array $log) use ($clientKey, $tokenId, $now, $maxPerHour, $maxTotalPerHour): array {
            $log = array_values(array_filter($log, fn(array $x) => $x[1] > $now - Token::MAX_AGE));
            $recent = array_filter($log, fn(array $x) => $x[1] > $now - 3600);
            $hits = count(array_filter($recent, fn(array $x) => $x[0] === $clientKey));
            $used = (bool) array_filter($log, fn(array $x) => $x[2] === $tokenId);

            $result = match (true) {
                $used => self::USED,
                $hits >= $maxPerHour => self::LIMIT,
                $maxTotalPerHour > 0 && count($recent) >= $maxTotalPerHour => self::TOTAL,
                default => self::OK,
            };
            if ($result === self::OK) {
                $log[] = [$clientKey, $now, $tokenId];
            }
            return [$log, $result];
        });
    }

    /**
     * Nimmt einen Eintrag zurück, wenn der Versand gescheitert ist. Das Token bleibt
     * damit verwendbar und der Versuch zählt nicht gegen das Limit.
     */
    public function release(string $tokenId): void
    {
        $this->locked(fn(array $log): array => [array_values(array_filter($log, fn(array $x) => $x[2] !== $tokenId)), self::OK]);
    }

    /**
     * Liest limit.json unter einer Sperre, übergibt die Einträge an $change und schreibt das
     * Ergebnis atomar zurück (temporäre Datei, dann umbenennen).
     *
     * @param \Closure(list<array{string, int, string}>): array{list<array{string, int, string}>, string} $change
     */
    private function locked(\Closure $change): string
    {
        $dir = $this->storage;
        if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0700, true)) || !($lock = @fopen($dir . '/limit.lock', 'c'))) {
            throw new \RuntimeException('Speicherordner nicht beschreibbar');
        }
        try {
            flock($lock, LOCK_EX);
            $file = $dir . '/limit.json';
            [$log, $result] = $change($this->read($file));
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, (string) json_encode($log)) === false || !@rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException('Speicherordner nicht beschreibbar');
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    /** @return list<array{string, int, string}> */
    private function read(string $file): array
    {
        $this->wasCorrupt = false;
        $content = is_file($file) ? (string) @file_get_contents($file) : '';
        if ($content === '') {
            return [];
        }
        $log = json_decode($content, true);
        if (!is_array($log)) {
            $this->wasCorrupt = true;
            return [];
        }
        $valid = array_values(array_filter($log, fn($x) => is_array($x) && count($x) === 3
            && is_string($x[0] ?? null) && is_int($x[1] ?? null) && is_string($x[2] ?? null)));
        $this->wasCorrupt = count($valid) !== count($log);
        return $valid;
    }
}
