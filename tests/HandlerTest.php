<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer\Tests;

use HmForge\SimpleMailer\Request;
use PHPUnit\Framework\Attributes\DataProvider;

final class HandlerTest extends TestCase
{
    public function testGueltigeAnfrageWirdZugestellt(): void
    {
        $r = $this->post($this->handler(), self::VALID + ['token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertTrue($r->json()['ok']);
        self::assertSame('no-store', $r->headers['Cache-Control']);
        self::assertSame('nosniff', $r->headers['X-Content-Type-Options']);
        self::assertCount(1, $mails = $this->mails());
        $mail = $mails[0];
        self::assertMatchesRegularExpression('/^From: Test Website <fest@example\.test>/m', $mail);
        self::assertMatchesRegularExpression('/^To: ziel@example\.test/m', $mail);
        self::assertMatchesRegularExpression('/^Reply-To: Test Person <kunde@example\.com>/m', $mail);
        self::assertMatchesRegularExpression('/^Subject: Projektanfrage: Test GmbH/m', $mail);
        self::assertStringNotContainsString('Spamverdacht', $mail);
        $body = quoted_printable_decode(substr($mail, (int) strpos($mail, "\r\n\r\n")));
        self::assertStringContainsString("Name: Test Person\nUnternehmen: Test GmbH\nE-Mail: kunde@example.com\nTelefon: +49 261 123\n\nTestanfrage äöü ß\n", str_replace("\r\n", "\n", $body));
        self::assertSame([], $this->log);
    }

    public function testTokenAbruf(): void
    {
        $r = $this->handler()->handle(new Request(method: 'GET', query: ['token' => '1']));

        self::assertSame(200, $r->status);
        self::assertSame('application/json', $r->headers['Content-Type']);
        self::assertMatchesRegularExpression('/^' . self::NOW . '\.[0-9a-f]{16}\.[0-9a-f]{64}$/', $r->json()['token']);
    }

    public function testAbgerufenesTokenIstGueltig(): void
    {
        $handler = $this->handler();
        $token = $handler->handle(new Request(method: 'GET', query: ['token' => '1']))->json()['token'];
        $this->now += 10;

        self::assertSame(200, $this->post($handler, self::VALID + ['token' => $token])->status);
        self::assertCount(1, $this->mails());
    }

    public static function ungueltigeEingaben(): array
    {
        return [
            'Nachricht leer' => [['nachricht' => ' '], 'nachricht'],
            'Nachricht zu lang' => [['nachricht' => str_repeat('x', 5001)], 'nachricht'],
            'E-Mail fehlt' => [['email' => ''], 'email'],
            'E-Mail ungültig' => [['email' => 'foo@'], 'email'],
            'E-Mail zu lang' => [['email' => str_repeat('a', 250) . '@example.com'], 'email'],
            'Header-Injection E-Mail' => [['email' => "a@b.de\r\nBcc: x@y.de"], 'email'],
            'Telefon ungültig' => [['telefon' => 'abc'], 'telefon'],
            'Telefon zu kurz' => [['telefon' => '123'], 'telefon'],
            'Name zu lang' => [['name' => str_repeat('n', 121)], 'name'],
            'Unternehmen zu lang' => [['unternehmen' => str_repeat('u', 161)], 'unternehmen'],
            'ohne Datenschutz' => [['datenschutz' => ''], 'datenschutz'],
            'Datenschutz falscher Wert' => [['datenschutz' => 'ja'], 'datenschutz'],
            'kein gültiges UTF-8' => [['nachricht' => "\xC3\x28"], 'nachricht'],
            'Feld als Array' => [['nachricht' => ['x']], 'nachricht'],
        ];
    }

    #[DataProvider('ungueltigeEingaben')]
    public function testValidierungsregel(array $change, string $field): void
    {
        $r = $this->post($this->handler(), $change + self::VALID + ['token' => $this->token()]);

        self::assertSame(422, $r->status);
        self::assertFalse($r->json()['ok']);
        self::assertSame([$field], array_keys($r->json()['errors']));
        self::assertSame([], $this->mails());
    }

    public function testGrenzwerteSindGueltig(): void
    {
        $data = ['nachricht' => str_repeat("x\r\n", 2500), 'name' => str_repeat('n', 120), 'unternehmen' => str_repeat('ü', 160), 'telefon' => ''];

        self::assertSame(200, $this->post($this->handler(), $data + self::VALID + ['token' => $this->token()])->status);
    }

    public function testEigeneFehlermeldungen(): void
    {
        $project = self::project();
        $project['fields']['nachricht']['messages'] = ['required' => 'Bitte beschreiben Sie kurz Ihr Anliegen.'];
        $r = $this->post($this->handler($project + ['texts' => ['invalid' => 'Bitte prüfen.']]), ['nachricht' => ''] + self::VALID);

        self::assertSame('Bitte prüfen.', $r->json()['message']);
        self::assertSame(['nachricht' => 'Bitte beschreiben Sie kurz Ihr Anliegen.'], $r->json()['errors']);
    }

    public function testHeaderInjectionImNamenBleibtWirkungslos(): void
    {
        $r = $this->post($this->handler(), ['name' => "A\r\nBcc: opfer@example.com"] + self::VALID + ['token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/m', $this->mails()[0]);
    }

    public function testHoneypotWirdStillVerworfen(): void
    {
        $r = $this->post($this->handler(), self::VALID + ['website' => 'spam', 'token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertTrue($r->json()['ok']);
        self::assertSame([], $this->mails());
        self::assertSame(['simple-mailer: Spam verworfen (Honeypot)'], $this->log);
    }

    public function testLinkMarkupWirdStillVerworfen(): void
    {
        $data = ['nachricht' => 'Gute Seite [url=https://spam.example]klick[/url]'] + self::VALID;
        $r = $this->post($this->handler(), $data + ['token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertTrue($r->json()['ok']);
        self::assertSame([], $this->mails());
    }

    public static function einzelneSignale(): array
    {
        return [
            'schnell abgeschickt' => [[], 1, 'schnell abgeschickt'],
            'viele Links' => [['nachricht' => 'Hallo https://a.example https://b.example www.c.example'], 10, 'viele Links'],
            'Link im Namen' => [['name' => 'Max https://spam.example'], 10, 'Link im Namen'],
            'Spam-Begriff' => [['nachricht' => 'Best casino bonus for you'], 10, 'Spam-Begriff'],
            'fremde Schrift' => [['name' => 'Иван Петров', 'nachricht' => 'Здравствуйте, нам нужен портал для клиентов нашей фирмы'], 10, 'fremde Schrift'],
        ];
    }

    #[DataProvider('einzelneSignale')]
    public function testEinWeichesSignalWirdMarkiertZugestellt(array $change, int $age, string $signal): void
    {
        $r = $this->post($this->handler(), $change + self::VALID + ['token' => $this->token($age)]);

        self::assertSame(200, $r->status);
        self::assertCount(1, $mails = $this->mails());
        self::assertMatchesRegularExpression('/^Subject: .*Spamverdacht/m', $mails[0]);
        self::assertMatchesRegularExpression('/^X-Spamverdacht: ' . $signal . '\r?$/m', $mails[0]);
        self::assertSame(["simple-mailer: Spamverdacht, zugestellt ({$signal})"], $this->log);
    }

    public function testZweiWeicheSignaleWerdenMarkiertZugestellt(): void
    {
        $r = $this->post($this->handler(), ['nachricht' => 'Best casino bonus'] + self::VALID + ['token' => $this->token(1)]);

        self::assertSame(200, $r->status);
        self::assertMatchesRegularExpression('/^X-Spamverdacht: schnell abgeschickt, Spam-Begriff\r?$/m', $this->mails()[0]);
    }

    public function testDreiWeicheSignaleWerdenStillVerworfen(): void
    {
        $data = [
            'name' => 'Max https://spam.example',
            'nachricht' => 'Здравствуйте, предлагаем продвижение вашего сайта недорого https://a.example https://b.example www.c.example',
        ];
        $r = $this->post($this->handler(), $data + self::VALID + ['token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertTrue($r->json()['ok']);
        self::assertSame([], $this->mails());
        self::assertSame(['simple-mailer: Spam verworfen (viele Links, Link im Namen, fremde Schrift)'], $this->log);
    }

    public function testEchteAnfrageMitZweiLinksBleibtOhneMarkierung(): void
    {
        $data = ['unternehmen' => 'www.firma.de', 'nachricht' => 'Unsere Website www.firma.de braucht ein Kundenportal, Details unter https://firma.de/info'];
        $r = $this->post($this->handler(), $data + self::VALID + ['token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertStringNotContainsString('Spamverdacht', $this->mails()[0]);
    }

    public function testSpamHeaderIstEinstellbar(): void
    {
        $this->post($this->handler(['spam' => ['header' => 'X-HMF-Spamverdacht']]), self::VALID + ['token' => $this->token(1)]);

        self::assertMatchesRegularExpression('/^X-HMF-Spamverdacht: schnell abgeschickt/m', $this->mails()[0]);
    }

    public function testAbgelaufenesTokenLiefert400(): void
    {
        $r = $this->post($this->handler(), self::VALID + ['token' => $this->token(14401)]);

        self::assertSame(400, $r->status);
        self::assertSame([], $this->mails());
    }

    public function testTokenIstVierStundenGueltig(): void
    {
        self::assertSame(200, $this->post($this->handler(), self::VALID + ['token' => $this->token(14400)])->status);
    }

    public function testGefaelschtesTokenLiefert400(): void
    {
        $forged = preg_replace('/^\d+/', (string) ($this->now - 5), $this->token(14401));

        self::assertSame(400, $this->post($this->handler(), self::VALID + ['token' => '1.a.b'])->status);
        self::assertSame(400, $this->post($this->handler(), self::VALID + ['token' => $forged])->status);
        self::assertSame(400, $this->post($this->handler(), self::VALID)->status);
    }

    public function testTokenIstNurEinmalVerwendbar(): void
    {
        $handler = $this->handler();
        $data = self::VALID + ['token' => $this->token()];

        self::assertSame(200, $this->post($handler, $data)->status);
        $r = $this->post($handler, $data);
        self::assertSame(429, $r->status);
        self::assertSame('Diese Anfrage wurde bereits übermittelt.', $r->json()['message']);
        self::assertCount(1, $this->mails());
    }

    public function testLimitJeIp(): void
    {
        $handler = $this->handler(['max_per_hour' => 2]);
        $send = fn(string $ip) => $this->post($handler, self::VALID + ['token' => $this->token()], ip: $ip)->status;

        self::assertSame(200, $send('203.0.113.7'));
        self::assertSame(200, $send('203.0.113.7'));
        self::assertSame(429, $send('203.0.113.7'));
        self::assertSame(200, $send('203.0.113.8'), 'andere IP ist nicht betroffen');
        $this->now += 3601;
        self::assertSame(200, $send('203.0.113.7'), 'nach einer Stunde wieder frei');
    }

    public function testIpWirdNurAlsHashGespeichertUndEintraegeVerfallen(): void
    {
        $handler = $this->handler();
        $this->post($handler, self::VALID + ['token' => $this->token()]);
        $file = $this->dir . '/var/limit.json';

        self::assertStringNotContainsString('203.0.113.7', (string) file_get_contents($file));
        self::assertCount(1, json_decode((string) file_get_contents($file), true));

        $this->now += 14401;
        $this->post($handler, self::VALID + ['token' => $this->token()]);
        self::assertCount(1, json_decode((string) file_get_contents($file), true), 'alter Eintrag ist verfallen');
    }

    public function testOhneJavaScriptZwischenseiteUndVersand(): void
    {
        $handler = $this->handler();
        $r = $this->post($handler, self::VALID, json: false);

        self::assertSame(200, $r->status);
        self::assertStringContainsString('text/html', $r->headers['Content-Type']);
        self::assertStringContainsString('<h1>Anfrage bestätigen</h1>', $r->body);
        self::assertStringContainsString('<form method="post" action="/api/kontakt.php">', $r->body);
        self::assertSame([], $this->mails());

        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $r->body, $m);
        $hidden = array_map('html_entity_decode', array_combine($m[1], $m[2]));
        self::assertEquals(self::VALID, array_intersect_key($hidden, self::VALID));

        $this->now += 5;
        $r = $this->post($handler, $hidden, json: false);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<h1>Anfrage gesendet</h1>', $r->body);
        self::assertStringNotContainsString('Spamverdacht', $this->mails()[0]);
    }

    public function testZwischenseiteMaskiertEingaben(): void
    {
        $r = $this->post($this->handler(), ['nachricht' => '<script>alert(1)</script> "x"'] + self::VALID, json: false);

        self::assertStringNotContainsString('<script>', $r->body);
        self::assertStringContainsString('&lt;script&gt;', $r->body);
    }

    public function testOhneJavaScriptFehlerseiteMitListe(): void
    {
        $r = $this->post($this->handler(), ['email' => 'foo@'] + self::VALID, json: false);

        self::assertSame(422, $r->status);
        self::assertStringContainsString('<h1>Anfrage nicht gesendet</h1>', $r->body);
        self::assertStringContainsString('<li>Bitte geben Sie eine gültige E-Mail-Adresse an.</li>', $r->body);
    }

    public function testFremdeHerkunftLiefert403(): void
    {
        $r = $this->post($this->handler(), self::VALID + ['token' => $this->token()], origin: 'https://evil.example');

        self::assertSame(403, $r->status);
        self::assertSame([], $this->mails());
    }

    public function testEigeneUndErlaubteHerkunft(): void
    {
        $handler = $this->handler(['allowed_origins' => ['http://localhost:4321']]);

        self::assertSame(200, $this->post($handler, self::VALID + ['token' => $this->token()], origin: 'https://www.example.test')->status);
        self::assertSame(200, $this->post($handler, self::VALID + ['token' => $this->token()], origin: 'http://localhost:4321')->status);
        self::assertSame(403, $this->post($handler, self::VALID + ['token' => $this->token()], origin: 'https://www.example.test:8443')->status);
    }

    public function testAndereMethodeLiefert405(): void
    {
        $r = $this->handler()->handle(new Request(method: 'GET'));

        self::assertSame(405, $r->status);
        self::assertSame('POST', $r->headers['Allow']);
        self::assertStringContainsString('text/html', $r->headers['Content-Type']);
    }

    public function testSpeicherordnerNichtBeschreibbarLiefert500(): void
    {
        file_put_contents($this->dir . '/datei', '');
        $r = $this->post($this->handler(['storage' => $this->dir . '/datei/var']), self::VALID + ['token' => $this->token()]);

        self::assertSame(500, $r->status);
        self::assertSame(['simple-mailer: Speicherordner nicht beschreibbar'], $this->log);
    }

    public function testLogEnthaeltKeineFormularinhalte(): void
    {
        $handler = $this->handler([], ['MAILER_TRANSPORT' => 'smtp', 'MAILER_SMTP_HOST' => '127.0.0.1', 'MAILER_SMTP_PORT' => '1', 'MAILER_SMTP_ENCRYPTION' => '']);
        $r = $this->post($handler, ['nachricht' => 'Geheimer Inhalt casino'] + self::VALID + ['token' => $this->token()]);

        self::assertSame(502, $r->status);
        self::assertStringNotContainsStringIgnoringCase('smtp', $r->body);
        self::assertCount(2, $this->log);
        foreach (['Geheimer Inhalt', 'kunde@example.com', 'Test Person', 'Test GmbH', '+49 261 123'] as $content) {
            self::assertStringNotContainsString($content, implode("\n", $this->log));
        }
    }

    public function testStandardfelderOhneProjektangaben(): void
    {
        $project = ['from' => 'a@example.test', 'to' => ['b@example.test', 'c@example.test'], 'fields' => null, 'subject' => null];
        $r = $this->post($this->handler($project), ['name' => 'Ada', 'email' => 'ada@example.com', 'nachricht' => 'Hallo', 'token' => $this->token()]);

        self::assertSame(200, $r->status);
        self::assertMatchesRegularExpression('/^To: b@example\.test, c@example\.test/m', $this->mails()[0]);
        self::assertStringContainsString("Name: Ada\nE-Mail: ada@example.com\n\nHallo\n", str_replace("\r\n", "\n", $this->mails()[0]));
    }

    public function testEigenesSeitenlayout(): void
    {
        $project = ['page' => ['render' => fn(string $content, int $status) => "<main data-status=\"{$status}\">{$content}</main>"]];
        $r = $this->post($this->handler($project), ['email' => ''] + self::VALID, json: false);

        self::assertStringStartsWith('<main data-status="422"><h1>', $r->body);
    }

    public function testStandardseiteEnthaeltKeineProjektangaben(): void
    {
        $r = $this->post($this->handler(['page' => ['back_url' => '/kontakt/']]), self::VALID, json: false);

        self::assertStringContainsString('<a href="/kontakt/">Zurück zum Formular</a>', $r->body);
        self::assertDoesNotMatchRegularExpression('/hm ?forge|#[0-9a-f]{3,6}\b/i', $r->body);
    }

    public function testIpv6ZaehltJeNetz(): void
    {
        $handler = $this->handler(['max_per_hour' => 1]);
        $send = fn(string $ip) => $this->post($handler, self::VALID + ['token' => $this->token()], ip: $ip)->status;

        self::assertSame(200, $send('2001:db8:1:2::1'));
        self::assertSame(429, $send('2001:db8:1:2:ffff:ffff:ffff:ffff'), 'gleiches /64-Netz');
        self::assertSame(200, $send('2001:db8:1:3::1'), 'anderes /64-Netz');
        self::assertSame(200, $send('::ffff:203.0.113.7'), 'IPv4 in IPv6-Schreibweise zählt je Adresse');
        self::assertSame(200, $send('::ffff:203.0.113.8'));
    }

    public function testObergrenzeUeberAlleAbsender(): void
    {
        $handler = $this->handler(['max_total_per_hour' => 2]);
        $send = fn(string $ip) => $this->post($handler, self::VALID + ['token' => $this->token()], ip: $ip);

        self::assertSame(200, $send('203.0.113.1')->status);
        self::assertSame(200, $send('203.0.113.2')->status);
        $r = $send('203.0.113.3');
        self::assertSame(429, $r->status);
        self::assertSame(['simple-mailer: Obergrenze je Stunde erreicht, Anfrage abgelehnt'], $this->log);
        $this->now += 3601;
        self::assertSame(200, $send('203.0.113.3')->status);
    }

    public function testGescheiterterVersandVerbrauchtDasTokenNicht(): void
    {
        $env = ['MAILER_TRANSPORT' => 'smtp', 'MAILER_SMTP_HOST' => '127.0.0.1', 'MAILER_SMTP_PORT' => '1', 'MAILER_SMTP_ENCRYPTION' => ''];
        $data = self::VALID + ['token' => $this->token()];

        self::assertSame(502, $this->post($this->handler(['max_per_hour' => 1], $env), $data)->status);
        self::assertSame('[]', file_get_contents($this->dir . '/var/limit.json'));
        self::assertSame(200, $this->post($this->handler(['max_per_hour' => 1]), $data)->status, 'gleiches Token, Limit nicht belastet');
        self::assertCount(1, $this->mails());
    }

    public function testLogBeimVersandfehlerNenntNurKlasseUndKurztext(): void
    {
        $env = ['MAILER_TRANSPORT' => 'smtp', 'MAILER_SMTP_HOST' => '127.0.0.1', 'MAILER_SMTP_PORT' => '1', 'MAILER_SMTP_ENCRYPTION' => ''];
        $this->post($this->handler([], $env), self::VALID + ['token' => $this->token()]);

        self::assertMatchesRegularExpression('/^simple-mailer: Versand fehlgeschlagen: PHPMailer\\\\PHPMailer\\\\Exception[ -~]*$/', $this->log[0]);
        self::assertStringNotContainsString('127.0.0.1', $this->log[0]);
    }

    public function testBeschaedigteLimitDateiWirdGemeldetUndErsetzt(): void
    {
        mkdir($this->dir . '/var');
        file_put_contents($this->dir . '/var/limit.json', '[["abc", 17');

        self::assertSame(200, $this->post($this->handler(), self::VALID + ['token' => $this->token()])->status);
        self::assertSame(['simple-mailer: limit.json war unlesbar, Limits und verbrauchte Token wurden zurückgesetzt'], $this->log);
        self::assertCount(1, json_decode((string) file_get_contents($this->dir . '/var/limit.json'), true));
    }

    public function testFremdeEintraegeInDerLimitDateiWerdenVerworfen(): void
    {
        mkdir($this->dir . '/var');
        file_put_contents($this->dir . '/var/limit.json', '[5, {"a": 1}, ["x", "kein-zeitpunkt", "y"]]');

        self::assertSame(200, $this->post($this->handler(), self::VALID + ['token' => $this->token()])->status);
        self::assertCount(1, $this->log);
    }

    public function testLimitDateiWirdOhneResteGeschrieben(): void
    {
        $handler = $this->handler();
        $this->post($handler, self::VALID + ['token' => $this->token()]);
        $this->post($handler, self::VALID + ['token' => $this->token()]);

        self::assertSame(['limit.json', 'limit.lock'], array_values(array_filter(scandir($this->dir . '/var') ?: [], fn($f) => str_starts_with($f, 'limit'))));
        self::assertCount(2, json_decode((string) file_get_contents($this->dir . '/var/limit.json'), true));
    }

    public function testSicherheitsHeaderDerHtmlSeiten(): void
    {
        $html = $this->post($this->handler(), self::VALID, json: false);
        $json = $this->post($this->handler(), self::VALID);

        self::assertStringContainsString("default-src 'none'", $html->headers['Content-Security-Policy']);
        self::assertStringContainsString("form-action 'self'", $html->headers['Content-Security-Policy']);
        self::assertSame('no-referrer', $html->headers['Referrer-Policy']);
        self::assertSame('noindex', $html->headers['X-Robots-Tag']);
        self::assertSame('noindex', $json->headers['X-Robots-Tag']);
        self::assertArrayNotHasKey('Content-Security-Policy', $json->headers);
    }

    public function testCspIstAbschaltbar(): void
    {
        $r = $this->post($this->handler(['page' => ['csp' => null]]), self::VALID, json: false);

        self::assertArrayNotHasKey('Content-Security-Policy', $r->headers);
    }

    public function testTokenSignaturIstVomIpHashGetrennt(): void
    {
        // Ein mit dem bloßen Secret signierter Wert darf nicht als Token gelten
        $data = ($this->now - 10) . '.' . bin2hex(random_bytes(8));
        $plain = $data . '.' . hash_hmac('sha256', $data, self::SECRET);

        self::assertSame(400, $this->post($this->handler(), self::VALID + ['token' => $plain])->status);
    }
}
