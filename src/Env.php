<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Liest die Zugangsdaten aus einer .env-Datei. Gesetzte Umgebungsvariablen haben Vorrang. */
final class Env
{
    public const KEYS = [
        'MAILER_TRANSPORT',
        'MAILER_SECRET',
        'MAILER_SMTP_HOST',
        'MAILER_SMTP_PORT',
        'MAILER_SMTP_ENCRYPTION',
        'MAILER_SMTP_USERNAME',
        'MAILER_SMTP_PASSWORD',
    ];

    /**
     * @return array<string, string>
     * @throws ConfigException wenn die Datei im Document Root liegt oder nicht lesbar ist
     */
    public static function load(string $file, string $documentRoot): array
    {
        $values = [];
        if (is_file($file)) {
            if (Path::isInside($file, $documentRoot)) {
                throw new ConfigException('.env liegt im Document Root und wäre öffentlich abrufbar');
            }
            $content = @file_get_contents($file);
            if ($content === false) {
                throw new ConfigException('.env ist nicht lesbar');
            }
            $values = self::parse($content);
        }
        foreach (self::KEYS as $key) {
            $fromProcess = getenv($key);
            if ($fromProcess !== false) {
                $values[$key] = $fromProcess;
            }
        }
        return $values;
    }

    /**
     * Format: KEY=Wert je Zeile, # leitet Kommentare ein. Werte dürfen in einfachen oder
     * doppelten Anführungszeichen stehen; in doppelten gelten \n, \" und \\.
     *
     * @return array<string, string>
     */
    public static function parse(string $content): array
    {
        $values = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $row) {
            $row = trim($row);
            if ($row === '' || $row[0] === '#') {
                continue;
            }
            if (!preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $row, $m)) {
                continue;
            }
            $values[$m[1]] = self::value($m[2]);
        }
        return $values;
    }

    private static function value(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        if ($raw[0] === '"' && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $m)) {
            return strtr($m[1], ['\\n' => "\n", '\\"' => '"', '\\\\' => '\\']);
        }
        if ($raw[0] === "'" && preg_match("/^'([^']*)'/", $raw, $m)) {
            return $m[1];
        }
        // Ohne Anführungszeichen: Kommentar erst nach Leerraum, damit ein # im Passwort erhalten bleibt
        return trim((string) preg_replace('/\s+#.*$/', '', $raw));
    }
}
