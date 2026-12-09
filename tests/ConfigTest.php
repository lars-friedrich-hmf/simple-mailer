<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer\Tests;

use HmForge\SimpleMailer\Config;
use HmForge\SimpleMailer\ConfigException;
use HmForge\SimpleMailer\Env;
use HmForge\SimpleMailer\Request;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigTest extends TestCase
{
    private const SMTP = ['MAILER_SECRET' => self::SECRET, 'MAILER_SMTP_HOST' => 'smtp.example.test'];

    protected function tearDown(): void
    {
        putenv('MAILER_SMTP_PORT');
        putenv('MAILER_SECRET');
        parent::tearDown();
    }

    public function testEnvParser(): void
    {
        $env = Env::parse(<<<'ENV'
            # Kommentar
            MAILER_TRANSPORT=smtp
            MAILER_SMTP_PORT = 587   # Kommentar am Zeilenende
            export MAILER_SMTP_HOST="smtp.example.test"
            MAILER_SMTP_USERNAME='user # kein Kommentar'
            MAILER_SMTP_PASSWORD=ab#c=d$e
            QUOTED="a \"b\" \\ c\nd"
            LEER=
            ungültige zeile
            ENV);

        self::assertSame([
            'MAILER_TRANSPORT' => 'smtp',
            'MAILER_SMTP_PORT' => '587',
            'MAILER_SMTP_HOST' => 'smtp.example.test',
            'MAILER_SMTP_USERNAME' => 'user # kein Kommentar',
            'MAILER_SMTP_PASSWORD' => 'ab#c=d$e',
            'QUOTED' => "a \"b\" \\ c\nd",
            'LEER' => '',
        ], $env);
    }

    public function testUmgebungsvariableHatVorrangVorDatei(): void
    {
        file_put_contents($this->dir . '/.env', "MAILER_SECRET=" . self::SECRET . "\nMAILER_SMTP_HOST=aus-datei\nMAILER_SMTP_PORT=25\n");
        putenv('MAILER_SMTP_PORT=2525');

        $config = Config::load($this->dir, self::project());

        self::assertNull($config->error);
        self::assertSame('aus-datei', $config->smtp['host']);
        self::assertSame(2525, $config->smtp['port']);
        self::assertSame('tls', $config->smtp['encryption']);
        self::assertSame($this->dir . '/var', $config->storage);
    }

    public function testEnvImDocumentRootWirdAbgelehnt(): void
    {
        mkdir($this->dir . '/public/api', 0700, true);
        file_put_contents($this->dir . '/public/api/.env', 'MAILER_SECRET=' . self::SECRET);

        $this->expectException(ConfigException::class);
        Env::load($this->dir . '/public/api/.env', $this->dir . '/public');
    }

    public function testEnvNebenDemDocumentRootIstErlaubt(): void
    {
        mkdir($this->dir . '/public');
        mkdir($this->dir . '/public-alt');
        file_put_contents($this->dir . '/public-alt/.env', 'MAILER_SECRET=' . self::SECRET);

        self::assertSame(self::SECRET, Env::load($this->dir . '/public-alt/.env', $this->dir . '/public')['MAILER_SECRET']);
    }

    public function testStartWirdVerweigertWennEnvImDocumentRootLiegt(): void
    {
        file_put_contents($this->dir . '/.env', "MAILER_TRANSPORT=file\nMAILER_SECRET=" . self::SECRET);
        $config = Config::load($this->dir, self::project(), $this->dir);
        $r = (new \HmForge\SimpleMailer\Handler($config, null, fn(string $l) => $this->log[] = $l))
            ->handle(new Request(method: 'GET', query: ['token' => '1']));

        self::assertSame(500, $r->status);
        self::assertFalse($r->json()['ok']);
        self::assertArrayNotHasKey('token', $r->json());
        self::assertStringContainsString('Document Root', $this->log[0]);
    }

    public static function unvollstaendig(): array
    {
        return [
            'Secret fehlt' => [[], ['MAILER_SECRET' => ''], 'MAILER_SECRET'],
            'Secret zu kurz' => [[], ['MAILER_SECRET' => 'kurz'], 'MAILER_SECRET'],
            'Transport unbekannt' => [[], ['MAILER_TRANSPORT' => 'sendmail'], 'MAILER_TRANSPORT'],
            'SMTP-Host fehlt' => [[], ['MAILER_SMTP_HOST' => ''], 'MAILER_SMTP_HOST'],
            'Verschlüsselung unbekannt' => [[], ['MAILER_SMTP_ENCRYPTION' => 'starttls'], 'MAILER_SMTP_ENCRYPTION'],
            'Absender fehlt' => [['from' => ''], [], 'from'],
            'Empfänger fehlt' => [['to' => []], [], 'to'],
            'Empfänger ungültig' => [['to' => ['a@example.test', 'kaputt']], [], 'to'],
            'Feldtyp unbekannt' => [['fields' => ['x' => ['type' => 'zahl']]], [], 'fields.x.type'],
            'Feld heißt token' => [['fields' => ['token' => []]], [], 'fields'],
            'Honeypot ist Feld' => [['honeypot' => 'name'], [], 'honeypot'],
            'Rolle unbekannt' => [['name_field' => 'vorname'], [], 'name_field'],
            'Anmeldung ohne Verschlüsselung' => [[], ['MAILER_SMTP_ENCRYPTION' => '', 'MAILER_SMTP_USERNAME' => 'user'], 'MAILER_SMTP_ENCRYPTION'],
        ];
    }

    #[DataProvider('unvollstaendig')]
    public function testUnvollstaendigeKonfigurationLiefert500(array $project, array $env, string $expected): void
    {
        $config = Config::load($this->dir, self::project($project), '', $env + self::SMTP);
        self::assertStringContainsString($expected, (string) $config->error);

        $r = (new \HmForge\SimpleMailer\Handler($config, null, fn(string $l) => $this->log[] = $l))
            ->handle(new Request(method: 'POST', post: self::VALID, accept: 'application/json'));
        self::assertSame(500, $r->status);
        self::assertStringNotContainsString($expected, $r->body, 'Grund steht nur im Log');
    }

    public function testFehlermeldungNenntKeineGeheimnisse(): void
    {
        $config = Config::load($this->dir, self::project(), '', ['MAILER_SECRET' => 'geheim-aber-kurz']);

        self::assertStringNotContainsString('geheim-aber-kurz', (string) $config->error);
    }

    public function testAnmeldungOhneVerschluesselungNurLokal(): void
    {
        $plain = ['MAILER_SMTP_ENCRYPTION' => '', 'MAILER_SMTP_USERNAME' => 'user', 'MAILER_SMTP_PASSWORD' => 'pw'];

        self::assertNull(Config::load($this->dir, self::project(), '', ['MAILER_SMTP_HOST' => 'localhost'] + $plain + self::SMTP)->error);
        self::assertNull(Config::load($this->dir, self::project(), '', ['MAILER_SMTP_HOST' => '127.0.0.1'] + $plain + self::SMTP)->error);
        self::assertNull(Config::load($this->dir, self::project(), '', ['MAILER_SMTP_ENCRYPTION' => ''] + self::SMTP)->error, 'ohne Anmeldung erlaubt');
        self::assertNull(Config::load($this->dir, self::project(), '', ['MAILER_SMTP_ENCRYPTION' => 'ssl'] + $plain + self::SMTP)->error);
    }

    public function testSpeicherordnerImDocumentRootWirdAbgelehnt(): void
    {
        mkdir($this->dir . '/public');
        $load = fn(array $project) => Config::load($this->dir, self::project($project), $this->dir . '/public', self::SMTP)->error;

        self::assertNull($load([]), 'var/ neben dem Webroot');
        self::assertStringContainsString('storage', (string) $load(['storage' => $this->dir . '/public/var']));
        self::assertStringContainsString('storage', (string) $load(['storage' => $this->dir . '/public/tief/noch/nicht/da']));
        self::assertStringContainsString('storage', (string) $load(['storage' => $this->dir . '/public']));
        self::assertNull($load(['storage' => $this->dir . '/public-daten']), 'gleicher Namensanfang, anderer Ordner');
    }

    public function testSpeicherordnerHinterSymlinkWirdErkannt(): void
    {
        mkdir($this->dir . '/public/daten', 0700, true);
        symlink($this->dir . '/public/daten', $this->dir . '/var');

        $config = Config::load($this->dir, self::project(), $this->dir . '/public', self::SMTP);
        self::assertStringContainsString('storage', (string) $config->error);
    }

    public function testKonfigurationIstUnveraenderlich(): void
    {
        $config = Config::load($this->dir, self::project(), '', self::SMTP);

        $this->expectException(\Error::class);
        $config->secret = 'x'; // @phpstan-ignore property.readOnlyAssignOutOfClass
    }
}
