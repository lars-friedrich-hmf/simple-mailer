# hmforge/simple-mailer

Nimmt die Daten eines Kontaktformulars entgegen, prüft sie, wehrt Spam ab und
verschickt eine E-Mail. Für Websites ohne Framework: statischer Build plus eine
PHP-Datei. Einzige Abhängigkeit ist PHPMailer. Keine Cookies, keine Sitzung.

## Einbindung

```bash
composer require hmforge/simple-mailer
```

Ordner des Projekts auf dem Server:

```
projekt/
  public/              Webroot
    api/kontakt.php
  vendor/
  mailer.config.php    Projektwerte, versioniert
  .env                 Zugangsdaten, nicht versioniert
  var/                 Laufzeitdaten, beschreibbar
```

`public/api/kontakt.php`:

```php
<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';

HmForge\SimpleMailer\Handler::run(dirname(__DIR__, 2), require dirname(__DIR__, 2) . '/mailer.config.php');
```

Das erste Argument ist der Projektordner. Dort sucht das Paket die `.env` und
legt `var/` an.

## Auslieferung

`.env` und `var/` entstehen auf dem Server und gehören weder ins Repository
noch in den Build. Zwei Dinge müssen dafür im Projekt eingerichtet sein:

- **`.gitignore`** des Projekts: `/.env` und `/var/` eintragen.
- **Deployment:** Löscht die Auslieferung auf dem Server alles, was nicht im
  Build liegt (rsync mit `--delete`), müssen beide ausgenommen sein. Sonst
  verschwinden die Zugangsdaten und die Limit-Datei bei der nächsten
  Auslieferung. Mit dem zentralen Deploy-Workflow in der `deploy.config.json`:

  ```json
  { "exclude": ["/.env", "/var/"] }
  ```

  Bei direktem rsync: `--exclude=/.env --exclude=/var/`.

Ausgeliefert werden `public/`, `vendor/` (per `composer install --no-dev
--optimize-autoloader`) und die `mailer.config.php`. Der Document Root der
Website zeigt auf `public/`. Der Projektordner muss für PHP beschreibbar sein,
damit das Paket `var/` anlegen kann.

## Zugangsdaten (.env)

Vorlage: [`.env.example`](.env.example). Bereits gesetzte Umgebungsvariablen
haben Vorrang vor der Datei.

| Schlüssel | Bedeutung |
|---|---|
| `MAILER_TRANSPORT` | `smtp` (Standard) oder `file`: legt nur eine `.eml`-Datei in `var/` ab |
| `MAILER_SECRET` | Signier-Secret, mindestens 32 Zeichen |
| `MAILER_SMTP_HOST` | SMTP-Server |
| `MAILER_SMTP_PORT` | Standard `587` |
| `MAILER_SMTP_ENCRYPTION` | `tls` (Standard), `ssl` oder leer |
| `MAILER_SMTP_USERNAME`, `MAILER_SMTP_PASSWORD` | Anmeldung; ohne Benutzer wird keine Anmeldung versucht |

Die `.env` und der Ordner `var/` dürfen nicht im Webroot liegen, dort wären sie
öffentlich abrufbar. Liegt eines davon im Document Root, antwortet das Paket
auf jede Anfrage mit 500.

Eine Anmeldung ohne Verschlüsselung (`MAILER_SMTP_ENCRYPTION` leer, Benutzer
gesetzt) lässt das Paket nur an `localhost` zu, sonst ginge das Passwort im
Klartext über die Leitung.

## Projektkonfiguration

Vorlage mit allen üblichen Angaben: [`mailer.config.example.php`](mailer.config.example.php).
Pflicht sind nur `from` und `to`.

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `from` | Pflicht | Absenderadresse |
| `from_name` | leer | Absendername |
| `to` | Pflicht | Empfänger, Adresse oder Liste |
| `reply_to` | `visitor` | `visitor` (Adresse aus dem Formular), feste Adresse oder leer |
| `subject` | `Anfrage über das Kontaktformular` | Text oder `fn(array $werte): string` |
| `body` | Felder als Liste | `fn(array $werte): string` für einen eigenen Mailtext |
| `fields` | `name`, `email`, `nachricht` | Felder, siehe unten |
| `email_field` | erstes Feld vom Typ `email` | Feld für `Reply-To` |
| `name_field` | `name`, falls vorhanden | Feld für den Namen in `Reply-To` und die Spamprüfung |
| `honeypot` | `website` | Name des Honeypot-Felds |
| `max_per_hour` | `5` | Anfragen je IP und Stunde; bei IPv6 je /64-Netz |
| `max_total_per_hour` | `60` | Obergrenze über alle Absender je Stunde, `0` schaltet sie ab |
| `allowed_origins` | `[]` | weitere erlaubte Origins neben dem eigenen Host |
| `storage` | `<Projektordner>/var` | Ordner für `limit.json` und `.eml`-Dateien, außerhalb des Webroots |
| `env_file` | `<Projektordner>/.env` | Pfad der `.env` |
| `action` | Pfad der Anfrage | Ziel des Formulars auf der Zwischenseite |
| `texts` | deutsche Standardtexte | Antworttexte, siehe `Config::DEFAULT_TEXTS` |
| `page` | neutrales Layout | Aussehen der HTML-Seiten, siehe unten |
| `spam` | | `header` (Standard `X-Spamverdacht`), `terms` (regulärer Ausdruck), `min_seconds` (Standard `3`) |
| `log_prefix` | `simple-mailer` | Präfix der Zeilen im Fehlerlog |

### Felder

```php
'fields' => [
    'name'      => ['label' => 'Name', 'max' => 120],
    'email'     => ['type' => 'email', 'required' => true],
    'nachricht' => ['type' => 'text', 'required' => true, 'max' => 5000,
                    'messages' => ['required' => 'Bitte beschreiben Sie kurz Ihr Anliegen.']],
    'datenschutz' => ['type' => 'checkbox', 'required' => true],
],
```

| Typ | Prüfung |
|---|---|
| `line` (Standard) | einzeilig, Steuerzeichen werden entfernt; `max` (Standard 200), optional `pattern` |
| `text` | mehrzeilig; `max` (Standard 5000) |
| `email` | gültige Adresse, höchstens 254 Zeichen |
| `phone` | Ziffern und `+()/ .-`, 5 bis 50 Zeichen |
| `checkbox` | muss den Wert `value` haben (Standard `1`) |

Je Feld: `label`, `required`, `max`, `pattern`, `messages` mit den Schlüsseln
`required`, `max`, `invalid`. In Meldungen werden `{label}` und `{max}` ersetzt.

### Seiten

Ohne JavaScript antwortet das Paket mit einfachen HTML-Seiten. `page` nimmt
`lang`, `title`, `css`, `back_url`, `back_label` und `csp` entgegen. Für ein
eigenes Grundgerüst:

```php
'page' => ['render' => fn(string $inhalt, int $status): string => '<!doctype html>…' . $inhalt . '…'],
```

`$inhalt` ist fertiges HTML. Die Zwischenseite nutzt die Klassen `sm-field`,
`sm-multiline` und `sm-button`.

Die HTML-Seiten tragen eine strikte `Content-Security-Policy`: nur
Inline-Styles, keine Bilder, Schriften oder Skripte, Formulare nur an den
eigenen Host. Braucht ein eigenes Grundgerüst mehr, setzt `page.csp` eine
andere Richtlinie; `null` schaltet den Header ab.

## Formular

- Das Formular sendet per `POST` an die PHP-Datei. Feldnamen wie in `fields`.
- Mit JavaScript: Beim Laden `GET kontakt.php?token` abrufen, das Token als
  Feld `token` mitsenden und `Accept: application/json` setzen. Antwort:
  `{"ok": true|false, "message": "…", "errors": {"feld": "…"}}`.
- Ohne JavaScript: Das Formular funktioniert ohne Token. Es erscheint eine
  Zwischenseite „Anfrage bestätigen“, die ein frisches Token mitbringt.
- Honeypot: ein für Menschen unsichtbares Feld `website`, das leer bleiben muss.

| Status | Bedeutung |
|---|---|
| 200 | zugestellt (oder Spam still verworfen), auch Zwischenseite |
| 400 | Token fehlt, ist ungültig oder älter als 4 Stunden (nur JSON) |
| 403 | `Origin` passt nicht |
| 405 | andere Methode als `POST` |
| 422 | Eingaben ungültig, `errors` nennt die Felder |
| 429 | Token schon verwendet, Limit je IP oder Obergrenze insgesamt erreicht |
| 500 | Konfiguration unvollständig oder `var/` nicht beschreibbar |
| 502 | Versand gescheitert; das Token bleibt gültig, dieselbe Anfrage kann erneut gesendet werden |

## Spamschutz

- Eindeutiger Spam (Honeypot ausgefüllt, Link-Markup wie `[url=` oder `<a `)
  wird still verworfen. Der Absender sieht eine Erfolgsmeldung.
- Weiche Signale: schnell abgeschickt, mehr als zwei Links, Link im Namen,
  Spam-Begriff, überwiegend fremde Schrift. Bei ein oder zwei Signalen wird
  zugestellt, der Betreff beginnt mit `[Spamverdacht]` und der Header
  `X-Spamverdacht` nennt die Signale. Ab drei wird verworfen.
- Jedes Token gilt einmal und höchstens 4 Stunden.
- Limit je IP, bei IPv6 je /64-Netz, dazu eine Obergrenze über alle Absender.
  Gespeichert wird nur ein HMAC-Hash der IP, Einträge verfallen nach 4 Stunden.

Ins Fehlerlog schreibt das Paket nur Gründe, nie Formularinhalte. Bei einem
Versandfehler stehen dort die Art des Fehlers und der SMTP-Code, nicht die
Antwort des Servers.

## Tests

```bash
composer install
composer test       # PHPUnit
composer analyse    # PHPStan, Stufe 8
```

Die Tests verschicken keine echte Mail. Sie nutzen den Transport `file` und
einen SMTP-Auffangserver auf `127.0.0.1`.

## Lizenz

MIT
