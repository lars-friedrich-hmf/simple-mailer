<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

use Closure;

/**
 * Führt die Projektkonfiguration (PHP-Array) und die Zugangsdaten (.env) zusammen.
 * Ist etwas unvollständig, steht der Grund in $error; Texte und Seitenlayout sind
 * dann trotzdem gesetzt, damit die Fehlerseite im Stil des Projekts erscheint.
 * Nach dem Laden ist die Konfiguration unveränderlich.
 */
final class Config
{
    public const DEFAULT_TEXTS = [
        'success' => 'Vielen Dank. Ihre Anfrage ist angekommen, wir melden uns bei Ihnen.',
        'failure' => 'Ihre Anfrage konnte nicht gesendet werden. Bitte versuchen Sie es später erneut.',
        'invalid' => 'Bitte prüfen Sie die markierten Felder.',
        'expired' => 'Das Formular war zu lange geöffnet. Bitte senden Sie Ihre Anfrage noch einmal ab.',
        'duplicate' => 'Diese Anfrage wurde bereits übermittelt.',
        'rate_limit' => 'Sie haben mehrere Anfragen in kurzer Zeit gesendet. Bitte versuchen Sie es später erneut.',
        'method' => 'Bitte verwenden Sie das Kontaktformular.',
        'title_success' => 'Anfrage gesendet',
        'title_failure' => 'Anfrage nicht gesendet',
        'title_confirm' => 'Anfrage bestätigen',
        'confirm_button' => 'Verbindlich absenden',
        'spam_subject' => '[Spamverdacht] ',
        'spam_notice' => 'Automatisch als Spamverdacht markiert ({signals}). Bitte prüfen, ob die Anfrage echt ist.',
    ];

    public const DEFAULT_PAGE = [
        'lang' => 'de',
        'title' => 'Kontakt',
        'css' => 'body{font:18px/1.6 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1.25rem}.sm-multiline{white-space:pre-wrap}.sm-button{font:inherit;padding:.8rem 1.4rem}',
        'back_url' => null,
        'back_label' => 'Zurück zum Formular',
        'render' => null,
        // Für die HTML-Seiten; null oder '' schaltet den Header ab
        'csp' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ];

    private const DEFAULT_FIELDS = [
        'name' => ['type' => 'line', 'label' => 'Name', 'max' => 120],
        'email' => ['type' => 'email', 'label' => 'E-Mail', 'required' => true],
        'nachricht' => ['type' => 'text', 'label' => 'Nachricht', 'required' => true, 'max' => 5000],
    ];

    private const DEFAULTS = [
        'transport' => 'smtp',
        'secret' => '',
        'smtp' => ['host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => ''],
        'from' => '',
        'fromName' => '',
        'to' => [],
        'replyTo' => 'visitor',
        'subject' => 'Anfrage über das Kontaktformular',
        'body' => null,
        'fields' => [],
        'honeypot' => 'website',
        'emailField' => null,
        'nameField' => null,
        'maxPerHour' => 5,
        'maxTotalPerHour' => 60,
        'allowedOrigins' => [],
        'storage' => '',
        'action' => null,
        'spamHeader' => 'X-Spamverdacht',
        'spamTerms' => SpamCheck::DEFAULT_TERMS,
        'spamMinSeconds' => 3,
    ];

    /** Rechner, an die sich das Paket auch ohne Verschlüsselung anmelden darf */
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    public readonly ?string $error;

    public readonly string $logPrefix;
    /** @var array<string, string> */
    public readonly array $texts;
    /** @var array<string, mixed> */
    public readonly array $page;

    public readonly string $transport;
    public readonly string $secret;
    /** @var array{host: string, port: int, encryption: string, username: string, password: string} */
    public readonly array $smtp;

    public readonly string $from;
    public readonly string $fromName;
    /** @var list<string> */
    public readonly array $to;
    public readonly string $replyTo;
    public readonly string|Closure $subject;
    public readonly ?Closure $body;

    /** @var array<string, Field> */
    public readonly array $fields;
    public readonly string $honeypot;
    public readonly ?string $emailField;
    public readonly ?string $nameField;

    public readonly int $maxPerHour;
    public readonly int $maxTotalPerHour;
    /** @var list<string> */
    public readonly array $allowedOrigins;
    public readonly string $storage;
    public readonly ?string $action;

    public readonly string $spamHeader;
    public readonly string $spamTerms;
    public readonly int $spamMinSeconds;

    /** @param array<string, mixed> $v Werte je Eigenschaft */
    private function __construct(array $v, ?string $error)
    {
        $this->error = $error;
        $this->logPrefix = $v['logPrefix'];
        $this->texts = $v['texts'];
        $this->page = $v['page'];
        $this->transport = $v['transport'];
        $this->secret = $v['secret'];
        $this->smtp = $v['smtp'];
        $this->from = $v['from'];
        $this->fromName = $v['fromName'];
        $this->to = $v['to'];
        $this->replyTo = $v['replyTo'];
        $this->subject = $v['subject'];
        $this->body = $v['body'];
        $this->fields = $v['fields'];
        $this->honeypot = $v['honeypot'];
        $this->emailField = $v['emailField'];
        $this->nameField = $v['nameField'];
        $this->maxPerHour = $v['maxPerHour'];
        $this->maxTotalPerHour = $v['maxTotalPerHour'];
        $this->allowedOrigins = $v['allowedOrigins'];
        $this->storage = $v['storage'];
        $this->action = $v['action'];
        $this->spamHeader = $v['spamHeader'];
        $this->spamTerms = $v['spamTerms'];
        $this->spamMinSeconds = $v['spamMinSeconds'];
    }

    /**
     * @param string $baseDir Projektordner außerhalb des Webroots; hier liegen .env und var/
     * @param array<string, mixed> $project Projektkonfiguration
     * @param string $documentRoot Webroot; eine .env oder ein Speicherordner darin wird abgelehnt
     * @param array<string, string>|null $env Zugangsdaten direkt übergeben (Tests) statt aus .env
     */
    public static function load(string $baseDir, array $project, string $documentRoot = '', ?array $env = null): self
    {
        // Texte und Layout gelten auch im Fehlerfall
        $base = [
            'logPrefix' => is_string($project['log_prefix'] ?? null) ? $project['log_prefix'] : 'simple-mailer',
            'texts' => array_merge(self::DEFAULT_TEXTS, array_filter((array) ($project['texts'] ?? []), 'is_string')),
            'page' => array_merge(self::DEFAULT_PAGE, (array) ($project['page'] ?? [])),
        ] + self::DEFAULTS;
        try {
            $baseDir = rtrim($baseDir, '/');
            $envFile = (string) ($project['env_file'] ?? $baseDir . '/.env');
            $v = self::applyEnv($base, $env ?? Env::load($envFile, $documentRoot));
            $v = self::applyProject($v, $baseDir, $project, $documentRoot);
            return new self($v, null);
        } catch (ConfigException $e) {
            return new self($base, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    private static function applyEnv(array $v, array $env): array
    {
        $v['secret'] = $env['MAILER_SECRET'] ?? '';
        if (strlen($v['secret']) < 32) {
            throw new ConfigException('MAILER_SECRET fehlt oder ist kürzer als 32 Zeichen');
        }
        $v['transport'] = ($env['MAILER_TRANSPORT'] ?? '') ?: 'smtp';
        if (!in_array($v['transport'], ['smtp', 'file'], true)) {
            throw new ConfigException('MAILER_TRANSPORT muss smtp oder file sein');
        }
        if ($v['transport'] === 'file') {
            return $v;
        }
        $encryption = strtolower($env['MAILER_SMTP_ENCRYPTION'] ?? 'tls');
        $encryption = $encryption === 'none' ? '' : $encryption;
        $smtp = [
            'host' => $env['MAILER_SMTP_HOST'] ?? '',
            'port' => (int) (($env['MAILER_SMTP_PORT'] ?? '') ?: 587),
            'encryption' => $encryption,
            'username' => $env['MAILER_SMTP_USERNAME'] ?? '',
            'password' => $env['MAILER_SMTP_PASSWORD'] ?? '',
        ];
        if ($smtp['host'] === '') {
            throw new ConfigException('MAILER_SMTP_HOST fehlt');
        }
        if ($smtp['port'] < 1 || $smtp['port'] > 65535) {
            throw new ConfigException('MAILER_SMTP_PORT ist ungültig');
        }
        if (!in_array($encryption, ['tls', 'ssl', ''], true)) {
            throw new ConfigException('MAILER_SMTP_ENCRYPTION muss tls, ssl oder leer sein');
        }
        // Ohne Verschlüsselung ginge das Passwort im Klartext über die Leitung
        if ($encryption === '' && $smtp['username'] !== '' && !in_array(strtolower($smtp['host']), self::LOCAL_HOSTS, true)) {
            throw new ConfigException('MAILER_SMTP_ENCRYPTION ist leer: Anmeldung ohne Verschlüsselung ist nur an localhost erlaubt');
        }
        $v['smtp'] = $smtp;
        return $v;
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function applyProject(array $v, string $baseDir, array $p, string $documentRoot): array
    {
        $v['from'] = (string) ($p['from'] ?? '');
        $v['fromName'] = (string) ($p['from_name'] ?? '');
        $v['to'] = array_values(array_map('strval', (array) ($p['to'] ?? [])));
        if (!filter_var($v['from'], FILTER_VALIDATE_EMAIL)) {
            throw new ConfigException('from fehlt oder ist keine E-Mail-Adresse');
        }
        if (!$v['to'] || array_filter($v['to'], fn($a) => !filter_var($a, FILTER_VALIDATE_EMAIL))) {
            throw new ConfigException('to fehlt oder enthält eine ungültige E-Mail-Adresse');
        }
        $v['replyTo'] = (string) ($p['reply_to'] ?? 'visitor');
        if (!in_array($v['replyTo'], ['visitor', ''], true) && !filter_var($v['replyTo'], FILTER_VALIDATE_EMAIL)) {
            throw new ConfigException('reply_to muss visitor, leer oder eine E-Mail-Adresse sein');
        }

        $subject = $p['subject'] ?? $v['subject'];
        if (!is_string($subject) && !is_callable($subject)) {
            throw new ConfigException('subject muss Text oder eine Funktion sein');
        }
        $v['subject'] = is_string($subject) ? $subject : Closure::fromCallable($subject);
        if (isset($p['body'])) {
            if (!is_callable($p['body'])) {
                throw new ConfigException('body muss eine Funktion sein');
            }
            $v['body'] = Closure::fromCallable($p['body']);
        }
        if (isset($v['page']['render']) && !is_callable($v['page']['render'])) {
            throw new ConfigException('page.render muss eine Funktion sein');
        }

        $definitions = $p['fields'] ?? self::DEFAULT_FIELDS;
        if (!is_array($definitions) || !$definitions) {
            throw new ConfigException('fields muss mindestens ein Feld enthalten');
        }
        $fields = [];
        foreach ($definitions as $name => $def) {
            if (!is_array($def)) {
                throw new ConfigException('fields: jedes Feld braucht ein Array mit Regeln');
            }
            $fields[(string) $name] = Field::fromArray((string) $name, $def);
        }
        $v['fields'] = $fields;
        $v['honeypot'] = (string) ($p['honeypot'] ?? 'website');
        if (isset($fields[$v['honeypot']])) {
            throw new ConfigException('honeypot darf kein Formularfeld sein');
        }

        // Rollen: Antwortadresse und Name für Reply-To und Spamprüfung
        $firstEmail = array_key_first(array_filter($fields, fn(Field $f) => $f->type === 'email'));
        $v['emailField'] = self::role($fields, $p, 'email_field', $firstEmail);
        $v['nameField'] = self::role($fields, $p, 'name_field', isset($fields['name']) ? 'name' : null);

        $v['maxPerHour'] = max(1, (int) ($p['max_per_hour'] ?? $v['maxPerHour']));
        $v['maxTotalPerHour'] = max(0, (int) ($p['max_total_per_hour'] ?? $v['maxTotalPerHour']));
        $v['allowedOrigins'] = array_values(array_map('strval', (array) ($p['allowed_origins'] ?? [])));
        $v['action'] = isset($p['action']) ? (string) $p['action'] : null;
        $v['storage'] = (string) ($p['storage'] ?? $baseDir . '/var');
        // Im Webroot wären limit.json und abgelegte .eml-Dateien öffentlich abrufbar
        if (Path::isInside($v['storage'], $documentRoot)) {
            throw new ConfigException('storage liegt im Document Root und wäre öffentlich abrufbar');
        }

        $spam = (array) ($p['spam'] ?? []);
        $v['spamHeader'] = (string) ($spam['header'] ?? $v['spamHeader']);
        $v['spamTerms'] = (string) ($spam['terms'] ?? $v['spamTerms']);
        $v['spamMinSeconds'] = (int) ($spam['min_seconds'] ?? $v['spamMinSeconds']);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $v['spamHeader'])) {
            throw new ConfigException('spam.header ist kein gültiger Header-Name');
        }
        if ($v['spamTerms'] !== '' && @preg_match($v['spamTerms'], '') === false) {
            throw new ConfigException('spam.terms ist kein gültiger regulärer Ausdruck');
        }
        return $v;
    }

    /**
     * @param array<string, Field> $fields
     * @param array<string, mixed> $p
     */
    private static function role(array $fields, array $p, string $key, ?string $default): ?string
    {
        if (!array_key_exists($key, $p)) {
            return $default;
        }
        if ($p[$key] === null || $p[$key] === '') {
            return null;
        }
        if (!isset($fields[(string) $p[$key]])) {
            throw new ConfigException("{$key} verweist auf ein unbekanntes Feld");
        }
        return (string) $p[$key];
    }
}
