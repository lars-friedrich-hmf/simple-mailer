<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

use Closure;

/**
 * Nimmt die Anfrage eines Kontaktformulars entgegen, prüft sie und verschickt die E-Mail.
 *
 * Einbindung im Projekt:
 *
 *     require dirname(__DIR__, 2) . '/vendor/autoload.php';
 *     HmForge\SimpleMailer\Handler::run(dirname(__DIR__, 2), require dirname(__DIR__, 2) . '/mailer.config.php');
 */
final class Handler
{
    private readonly Token $token;
    private readonly Page $page;
    private readonly Closure $clock;
    private readonly Closure $logger;
    private bool $wantsJson = false;

    /**
     * @param Closure(): int|null $clock aktuelle Zeit als Unix-Zeitstempel (für Tests)
     * @param Closure(string): void|null $logger Ziel für Logzeilen, Standard ist error_log
     */
    public function __construct(private readonly Config $config, ?Closure $clock = null, ?Closure $logger = null)
    {
        $this->token = new Token($config->secret);
        $this->page = new Page($config);
        $this->clock = $clock ?? time(...);
        $this->logger = $logger ?? static fn(string $line) => error_log($line);
    }

    /**
     * Bearbeitet die laufende HTTP-Anfrage und beendet das Skript.
     *
     * @param string $baseDir Projektordner außerhalb des Webroots; hier liegen .env und var/
     * @param array<string, mixed> $config Projektkonfiguration, siehe README
     */
    public static function run(string $baseDir, array $config = []): never
    {
        ini_set('display_errors', '0');
        $loaded = Config::load($baseDir, $config, (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        (new self($loaded))->handle(Request::fromGlobals())->send();
        exit;
    }

    public function handle(Request $request): Response
    {
        $c = $this->config;
        $t = $c->texts;
        $this->wantsJson = str_contains($request->accept, 'application/json') || array_key_exists('token', $request->query);

        if ($c->error !== null) {
            $this->log('Konfiguration fehlt oder ist unvollständig: ' . $c->error);
            return $this->finish(500, false, $t['failure']);
        }
        $now = ($this->clock)();

        if ($request->method === 'GET' && array_key_exists('token', $request->query)) {
            return $this->response(200, 'application/json', (string) json_encode(['token' => $this->token->create($now)]));
        }
        if ($request->method !== 'POST') {
            return $this->finish(405, false, $t['method'], [], ['Allow' => 'POST']);
        }

        // Nur Anfragen der eigenen Website
        if ($request->origin !== '') {
            $p = parse_url($request->origin) ?: [];
            $originHost = ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
            if ($originHost !== $request->host && !in_array($request->origin, $c->allowedOrigins, true)) {
                return $this->finish(403, false, $t['failure']);
            }
        }

        // Honeypot: unsichtbares Feld, das nur Bots ausfüllen
        if ($c->honeypot !== '' && $this->raw($request, $c->honeypot) !== '') {
            return $this->spam('Honeypot');
        }

        $values = [];
        $errors = [];
        foreach ($c->fields as $name => $field) {
            $values[$name] = $field->clean($request->post[$name] ?? '');
            $error = $field->validate($values[$name]);
            if ($error !== null) {
                $errors[$name] = $error;
            }
        }
        if ($errors) {
            return $this->finish(422, false, $t['invalid'], $errors);
        }

        // Signiertes Zeit-Token, höchstens 4 Stunden alt
        $token = $this->token->read($this->raw($request, 'token'), $now);
        if ($token === null || $token['age'] > Token::MAX_AGE) {
            if ($this->wantsJson) {
                return $this->finish(400, false, $t['expired']);
            }
            // Ohne JavaScript: Zwischenseite zur Bestätigung
            $action = $c->action ?? $request->path;
            return $this->html(200, $this->page->confirm($values, $this->token->create($now), $action));
        }

        $message = implode("\n", array_intersect_key($values, array_filter($c->fields, fn(Field $f) => $f->isMultiline())));
        $name = $c->nameField !== null ? $values[$c->nameField] : '';
        $check = new SpamCheck($c->spamTerms, $c->spamMinSeconds);
        if ($check->hasLinkMarkup($message)) {
            return $this->spam('Link-Markup');
        }
        // Ein oder zwei weiche Signale: zustellen und markieren. Ab drei: still verwerfen.
        $signals = $check->signals($message, $name, $token['age']);
        if (count($signals) >= 3) {
            return $this->spam(implode(', ', $signals));
        }
        if ($signals) {
            $this->log('Spamverdacht, zugestellt (' . implode(', ', $signals) . ')');
        }

        // Limit je IP (nur als Hash gespeichert) und Einmal-Token
        $limiter = new RateLimiter($c->storage);
        try {
            $client = RateLimiter::clientKey($request->remoteAddr, $c->secret);
            $state = $limiter->register($client, $token['id'], $now, $c->maxPerHour, $c->maxTotalPerHour);
        } catch (\RuntimeException $ex) {
            $this->log($ex->getMessage());
            return $this->finish(500, false, $t['failure']);
        }
        if ($limiter->wasCorrupt) {
            $this->log('limit.json war unlesbar, Limits und verbrauchte Token wurden zurückgesetzt');
        }
        if ($state === RateLimiter::TOTAL) {
            $this->log('Obergrenze je Stunde erreicht, Anfrage abgelehnt');
        }
        if ($state !== RateLimiter::OK) {
            return $this->finish(429, false, $state === RateLimiter::USED ? $t['duplicate'] : $t['rate_limit']);
        }

        try {
            (new Mailer($c))->send($values, $signals, $token['id'], $now);
        } catch (MailException $ex) {
            $this->log('Versand fehlgeschlagen: ' . $ex->getMessage());
            // Eintrag zurücknehmen: Der Besucher kann dieselbe Anfrage noch einmal senden
            try {
                $limiter->release($token['id']);
            } catch (\RuntimeException) {
            }
            return $this->finish(502, false, $t['failure']);
        }
        return $this->finish(200, true, $t['success']);
    }

    private function raw(Request $request, string $key): string
    {
        $v = $request->post[$key] ?? '';
        return is_string($v) && mb_check_encoding($v, 'UTF-8') ? trim($v) : '';
    }

    /** Eindeutiger Spam: Erfolgsmeldung anzeigen, nichts senden. Im Log steht nur der Grund, keine Inhalte. */
    private function spam(string $reason): Response
    {
        $this->log('Spam verworfen (' . $reason . ')');
        return $this->finish(200, true, $this->config->texts['success']);
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $headers
     */
    private function finish(int $status, bool $ok, string $message, array $errors = [], array $headers = []): Response
    {
        if ($this->wantsJson) {
            $body = json_encode(['ok' => $ok, 'message' => $message, 'errors' => (object) $errors], JSON_UNESCAPED_UNICODE);
            return $this->response($status, 'application/json; charset=utf-8', (string) $body, $headers);
        }
        return $this->html($status, $this->page->result($status, $ok, $message, $errors), $headers);
    }

    /** @param array<string, string> $headers */
    private function html(int $status, string $body, array $headers = []): Response
    {
        $csp = $this->config->page['csp'] ?? null;
        if (is_string($csp) && $csp !== '') {
            $headers += ['Content-Security-Policy' => $csp];
        }
        return $this->response($status, 'text/html; charset=utf-8', $body, $headers + ['Referrer-Policy' => 'no-referrer']);
    }

    /** @param array<string, string> $headers */
    private function response(int $status, string $contentType, string $body, array $headers = []): Response
    {
        return new Response($status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Content-Type' => $contentType,
        ] + $headers, $body);
    }

    private function log(string $line): void
    {
        ($this->logger)($this->config->logPrefix . ': ' . $line);
    }
}
