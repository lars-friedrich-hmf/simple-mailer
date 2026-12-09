<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer\Tests;

/**
 * Durchstich über HTTP: eingebauter PHP-Server, .env-Datei, SMTP-Auffangserver auf 127.0.0.1.
 * Es wird keine echte Mail verschickt.
 */
final class EndToEndTest extends TestCase
{
    /** @var list<resource> */
    private array $procs = [];

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            proc_terminate($proc);
            proc_close($proc);
        }
        $this->procs = [];
        parent::tearDown();
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    /** @param list<string> $args */
    private function start(array $args, int $port, array $env = []): void
    {
        $this->procs[] = proc_open(
            array_merge([PHP_BINARY], $args),
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + ['PATH' => (string) getenv('PATH')],
        );
        for ($i = 0; $i < 100; $i++) {
            if ($conn = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1)) {
                fclose($conn);
                return;
            }
            usleep(50_000);
        }
        self::fail('Prozess auf Port ' . $port . ' nicht gestartet');
    }

    private function sink(bool $reject = false): int
    {
        $port = self::freePort();
        mkdir($this->dir . '/mails-' . $port);
        $this->start([__DIR__ . '/fixtures/smtp-sink.php', (string) $port, $this->dir . '/mails-' . $port, $reject ? 'reject' : ''], $port);
        return $port;
    }

    /** Startet die Website mit der gegebenen .env und liefert die Adresse des Formularziels. */
    private function site(string $env, string $envDir = ''): string
    {
        $port = self::freePort();
        file_put_contents(($envDir ?: $this->dir) . '/.env', $env);
        file_put_contents($this->dir . '/mailer.config.php', <<<'PHP'
            <?php return [
                'from' => 'fest@example.test',
                'to' => 'ziel@example.test',
                'subject' => 'Anfrage',
                'spam' => ['min_seconds' => 0],
                'texts' => ['failure' => 'Nicht gesendet. Bitte schreiben Sie an hallo@example.test.'],
            ];
            PHP);
        $this->start(
            ['-d', 'error_log=' . $this->dir . '/php.log', '-S', '127.0.0.1:' . $port, '-t', __DIR__ . '/fixtures/public'],
            $port,
            ['TEST_BASE_DIR' => $this->dir],
        );
        return 'http://127.0.0.1:' . $port . '/api/kontakt.php';
    }

    /** @return array{status: int, headers: string, body: string, json: array<string, mixed>} */
    private function http(string $url, ?array $post = null, string $accept = 'application/json'): array
    {
        $context = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST',
            'header' => "Accept: {$accept}\r\nContent-Type: application/x-www-form-urlencoded\r\n",
            'content' => $post === null ? '' : http_build_query($post),
            'ignore_errors' => true,
            'timeout' => 30,
        ]]);
        $body = (string) file_get_contents($url, false, $context);
        $headers = implode("\n", $http_response_header);
        preg_match('~^HTTP/\S+ (\d+)~', $headers, $m);
        return ['status' => (int) $m[1], 'headers' => $headers, 'body' => $body, 'json' => json_decode($body, true) ?: []];
    }

    private static function smtpEnv(int $port): string
    {
        return "MAILER_TRANSPORT=smtp\nMAILER_SECRET=" . self::SECRET . "\nMAILER_SMTP_HOST=127.0.0.1\nMAILER_SMTP_PORT={$port}\nMAILER_SMTP_ENCRYPTION=\n";
    }

    private const FORM = ['name' => 'Test Person', 'email' => 'kunde@example.com', 'nachricht' => 'Testanfrage äöü ß'];

    public function testVersandUeberSmtp(): void
    {
        $sink = $this->sink();
        $url = $this->site(self::smtpEnv($sink));

        $token = $this->http($url . '?token=1');
        self::assertSame(200, $token['status']);
        self::assertStringContainsString('Cache-Control: no-store', $token['headers']);
        self::assertStringNotContainsStringIgnoringCase('Set-Cookie', $token['headers']);

        $r = $this->http($url, self::FORM + ['token' => $token['json']['token']]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertTrue($r['json']['ok']);
        self::assertStringNotContainsStringIgnoringCase('Set-Cookie', $r['headers']);

        $mail = (string) file_get_contents($this->dir . '/mails-' . $sink . '/001.eml');
        self::assertStringContainsString('ENVELOPE MAIL FROM:<fest@example.test>', $mail);
        self::assertMatchesRegularExpression('/^To: ziel@example\.test$/m', $mail);
        self::assertMatchesRegularExpression('/^Reply-To: Test Person <kunde@example\.com>$/m', $mail);
        self::assertFileExists($this->dir . '/var/limit.json');

        self::assertSame(429, $this->http($url, self::FORM + ['token' => $token['json']['token']])['status']);
        self::assertSame(405, $this->http($url, null, 'text/html')['status']);
    }

    public function testOhneJavaScriptUeberHttp(): void
    {
        $sink = $this->sink();
        $url = $this->site(self::smtpEnv($sink));

        $r = $this->http($url, self::FORM, 'text/html');
        self::assertSame(200, $r['status']);
        self::assertStringContainsString('action="/api/kontakt.php"', $r['body']);
        preg_match('/name="token" value="([^"]+)"/', $r['body'], $m);

        $r = $this->http($url, self::FORM + ['token' => $m[1]], 'text/html');
        self::assertSame(200, $r['status']);
        self::assertStringContainsString('Anfrage gesendet', $r['body']);
        self::assertFileExists($this->dir . '/mails-' . $sink . '/001.eml');
    }

    public function testSmtpNichtErreichbarLiefert502MitProjekttext(): void
    {
        $url = $this->site(self::smtpEnv(self::freePort()));

        $r = $this->http($url, self::FORM + ['token' => $this->http($url . '?token=1')['json']['token']]);
        self::assertSame(502, $r['status']);
        self::assertStringContainsString('hallo@example.test', $r['json']['message']);
    }

    public function testSmtpLehntAbLiefert502OhneDetails(): void
    {
        $url = $this->site(self::smtpEnv($this->sink(reject: true)));

        $r = $this->http($url, self::FORM + ['token' => $this->http($url . '?token=1')['json']['token']]);
        self::assertSame(502, $r['status']);
        self::assertDoesNotMatchRegularExpression('/550|smtp/i', $r['body']);
        $log = (string) file_get_contents($this->dir . '/php.log');
        self::assertStringContainsString('simple-mailer: Versand fehlgeschlagen', $log);
        self::assertStringContainsString('(SMTP 550)', $log);
        self::assertStringNotContainsString('nein', $log, 'Antworttext des Servers gehört nicht ins Log');
        self::assertStringNotContainsString('kunde@example.com', $log);
        self::assertStringNotContainsString('Testanfrage', $log);
    }

    public function testEnvImWebrootVerweigertDenStart(): void
    {
        // Projektordner ist hier der Webroot selbst: die .env wäre abrufbar
        $webroot = $this->dir . '/webroot';
        mkdir($webroot . '/api', 0700, true);
        file_put_contents($webroot . '/api/kontakt.php', '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true)
            . '; HmForge\SimpleMailer\Handler::run(dirname(__DIR__), ["from" => "a@example.test", "to" => "b@example.test"]);');
        file_put_contents($webroot . '/.env', "MAILER_TRANSPORT=file\nMAILER_SECRET=" . self::SECRET);
        $port = self::freePort();
        $this->start(['-d', 'error_log=' . $this->dir . '/php.log', '-S', '127.0.0.1:' . $port, '-t', $webroot], $port);

        $r = $this->http("http://127.0.0.1:{$port}/api/kontakt.php?token=1");
        self::assertSame(500, $r['status']);
        self::assertArrayNotHasKey('token', $r['json']);
        self::assertStringContainsString('Document Root', (string) file_get_contents($this->dir . '/php.log'));
    }

    public function testFehlendeEnvLiefert500(): void
    {
        $url = $this->site('');

        self::assertSame(500, $this->http($url, self::FORM)['status']);
        self::assertSame(500, $this->http($url, self::FORM, 'text/html')['status']);
    }
}
