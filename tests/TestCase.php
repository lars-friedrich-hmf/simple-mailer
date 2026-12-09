<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer\Tests;

use HmForge\SimpleMailer\Config;
use HmForge\SimpleMailer\Handler;
use HmForge\SimpleMailer\Request;
use HmForge\SimpleMailer\Response;
use HmForge\SimpleMailer\Token;

/** Gemeinsame Hilfen: temporärer Projektordner, Beispielkonfiguration, Anfragen. */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const SECRET = 'tttttttttttttttttttttttttttttttttttttttt';
    protected const NOW = 1_800_000_000;

    protected const VALID = [
        'nachricht' => 'Testanfrage äöü ß',
        'email' => 'kunde@example.com',
        'telefon' => '+49 261 123',
        'name' => 'Test Person',
        'unternehmen' => 'Test GmbH',
        'datenschutz' => '1',
    ];

    protected string $dir;
    protected int $now = self::NOW;
    /** @var list<string> */
    protected array $log = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/simple-mailer-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->now = self::NOW;
        $this->log = [];
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    protected static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (is_link($path) || file_exists($path)) {
            unlink($path);
        }
    }

    /** Projektkonfiguration, die dem Formular von hmforge.de entspricht. */
    protected static function project(array $override = []): array
    {
        return $override + [
            'from' => 'fest@example.test',
            'from_name' => 'Test Website',
            'to' => 'ziel@example.test',
            'subject' => fn(array $f) => 'Projektanfrage' . ($f['unternehmen'] !== '' ? ': ' . $f['unternehmen'] : ''),
            'max_per_hour' => 20,
            'fields' => [
                'name' => ['label' => 'Name', 'max' => 120],
                'unternehmen' => ['label' => 'Unternehmen', 'max' => 160],
                'email' => ['type' => 'email', 'label' => 'E-Mail', 'required' => true],
                'telefon' => ['type' => 'phone', 'label' => 'Telefon'],
                'nachricht' => ['type' => 'text', 'label' => 'Nachricht', 'required' => true, 'max' => 5000],
                'datenschutz' => ['type' => 'checkbox', 'required' => true],
            ],
        ];
    }

    protected function handler(array $project = [], array $env = []): Handler
    {
        $env += ['MAILER_TRANSPORT' => 'file', 'MAILER_SECRET' => self::SECRET];
        $config = Config::load($this->dir, self::project($project), '', $env);
        return new Handler($config, fn() => $this->now, function (string $line): void {
            $this->log[] = $line;
        });
    }

    /** Token, das $age Sekunden vor der Testzeit ausgestellt wurde. */
    protected function token(int $age = 10): string
    {
        return (new Token(self::SECRET))->create($this->now - $age);
    }

    protected function post(Handler $handler, array $data, bool $json = true, string $origin = '', string $ip = '203.0.113.7'): Response
    {
        return $handler->handle(new Request(
            method: 'POST',
            post: $data,
            accept: $json ? 'application/json' : 'text/html',
            origin: $origin,
            host: 'www.example.test',
            remoteAddr: $ip,
            path: '/api/kontakt.php',
        ));
    }

    /** @return list<string> Inhalt der abgelegten .eml-Dateien */
    protected function mails(): array
    {
        return array_map('file_get_contents', glob($this->dir . '/var/*.eml') ?: []);
    }
}
