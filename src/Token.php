<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Signiertes Zeit-Token der Form „Zeitstempel.Kennung.Signatur“. */
final class Token
{
    /** Höchstalter in Sekunden. So lange merkt sich auch das Limit verbrauchte Token. */
    public const MAX_AGE = 14400;

    public function __construct(private readonly string $secret)
    {
    }

    /** Das Präfix trennt die Signatur von anderen Verwendungen desselben Secrets (IP-Hash). */
    private function sign(string $data): string
    {
        return hash_hmac('sha256', 'token:' . $data, $this->secret);
    }

    public function create(int $now): string
    {
        $data = $now . '.' . bin2hex(random_bytes(8));
        return $data . '.' . $this->sign($data);
    }

    /**
     * @return array{age: int, id: string}|null null bei fehlender oder falscher Signatur
     */
    public function read(string $token, int $now): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || !hash_equals($this->sign($parts[0] . '.' . $parts[1]), $parts[2])) {
            return null;
        }
        return ['age' => $now - (int) $parts[0], 'id' => $parts[1]];
    }
}
