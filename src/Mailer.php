<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

use PHPMailer\PHPMailer\PHPMailer;

/** Baut die E-Mail und übergibt sie an SMTP oder legt sie als .eml-Datei ab. */
final class Mailer
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<string, string> $values bereinigte Feldwerte
     * @param list<string> $signals weiche Spam-Signale
     * @throws MailException wenn der Versand scheitert
     */
    public function send(array $values, array $signals, string $tokenId, int $now): void
    {
        $m = new PHPMailer(true);
        try {
            $this->deliver($m, $values, $signals, $tokenId, $now);
        } catch (\Throwable $ex) {
            throw new MailException($this->reason($m, $ex), 0, $ex);
        }
    }

    /**
     * Grund für das Log. Die Meldung der Ausnahme und die Antwort des Servers bleiben draußen,
     * weil sie Adressen aus dem Formular zitieren können. PHPMailers eigener Kurztext und der
     * SMTP-Code reichen zur Diagnose.
     */
    private function reason(PHPMailer $m, \Throwable $ex): string
    {
        $reason = get_class($ex);
        if ($this->config->transport === 'smtp') {
            $error = $m->getSMTPInstance()->getError();
            $reason .= rtrim(' ' . preg_replace('/[^\x20-\x7E]+/', ' ', (string) ($error['error'] ?? '')));
            if (($error['smtp_code'] ?? '') !== '') {
                $reason .= ' (SMTP ' . (int) $error['smtp_code'] . ')';
            }
        }
        return $reason;
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $signals
     */
    private function deliver(PHPMailer $m, array $values, array $signals, string $tokenId, int $now): void
    {
        $c = $this->config;
        $m->CharSet = 'UTF-8';
        $m->XMailer = ' ';
        $m->setFrom($c->from, $c->fromName);
        foreach ($c->to as $address) {
            $m->addAddress($address);
        }
        $visitor = $c->emailField !== null ? ($values[$c->emailField] ?? '') : '';
        if ($c->replyTo === 'visitor') {
            if ($visitor !== '') {
                $m->addReplyTo($visitor, $c->nameField !== null ? ($values[$c->nameField] ?? '') : '');
            }
        } elseif ($c->replyTo !== '') {
            $m->addReplyTo($c->replyTo);
        }

        $subject = is_string($c->subject) ? $c->subject : (string) ($c->subject)($values);
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $subject));
        $body = $c->body !== null ? (string) ($c->body)($values) : $this->defaultBody($values);
        if ($signals) {
            $list = implode(', ', $signals);
            $m->addCustomHeader($c->spamHeader, $list);
            $subject = $c->texts['spam_subject'] . $subject;
            $body = str_replace('{signals}', $list, $c->texts['spam_notice']) . "\n\n" . $body;
        }
        $m->Subject = $subject;
        $m->Body = $body;

        if ($c->transport === 'file') {
            $m->preSend();
            $file = $c->storage . '/' . date('Ymd-His', $now) . '-' . $tokenId . '.eml';
            if (file_put_contents($file, $m->getSentMIMEMessage()) === false) {
                throw new \RuntimeException('eml');
            }
            return;
        }
        $s = $c->smtp;
        $m->isSMTP();
        $m->Timeout = 15;
        $m->Host = $s['host'];
        $m->Port = $s['port'];
        $m->SMTPSecure = $s['encryption']; // 'tls' (STARTTLS), 'ssl' oder ''
        $m->SMTPAutoTLS = $s['encryption'] !== '';
        $m->SMTPAuth = $s['username'] !== '';
        $m->Username = $s['username'];
        $m->Password = $s['password'];
        $m->send();
    }

    /**
     * Einzeilige Felder als „Bezeichnung: Wert“, danach die mehrzeiligen Texte.
     *
     * @param array<string, string> $values
     */
    private function defaultBody(array $values): string
    {
        $lines = '';
        $texts = [];
        foreach ($this->config->fields as $name => $field) {
            if ($field->type === 'checkbox') {
                continue;
            }
            if ($field->isMultiline()) {
                $texts[$field->label] = $values[$name] ?? '';
            } else {
                $lines .= $field->label . ': ' . ($values[$name] ?? '') . "\n";
            }
        }
        $body = $lines;
        foreach ($texts as $label => $text) {
            $body .= "\n" . (count($texts) > 1 ? $label . ":\n" : '') . $text . "\n";
        }
        return $body;
    }
}
