<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Ein Formularfeld mit seinen Regeln. */
final class Field
{
    public const TYPES = ['line', 'text', 'email', 'phone', 'checkbox'];

    private const DEFAULT_MAX = ['line' => 200, 'text' => 5000, 'email' => 254, 'phone' => 50, 'checkbox' => 0];

    private const DEFAULT_MESSAGES = [
        'required' => 'Bitte füllen Sie das Feld „{label}“ aus.',
        'max' => 'Bitte kürzen Sie das Feld „{label}“ auf höchstens {max} Zeichen.',
        'invalid' => 'Bitte prüfen Sie das Feld „{label}“.',
    ];

    private const TYPE_MESSAGES = [
        'email' => [
            'required' => 'Bitte geben Sie eine gültige E-Mail-Adresse an.',
            'invalid' => 'Bitte geben Sie eine gültige E-Mail-Adresse an.',
        ],
        'phone' => ['invalid' => 'Bitte geben Sie eine gültige Telefonnummer an oder lassen Sie das Feld leer.'],
        'checkbox' => ['required' => 'Bitte bestätigen Sie das Feld „{label}“.'],
    ];

    /** @param array<string, string> $messages */
    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $label,
        public readonly bool $required,
        public readonly int $max,
        public readonly ?string $pattern,
        public readonly string $value,
        private readonly array $messages,
    ) {
    }

    /** @param array<string, mixed> $def */
    public static function fromArray(string $name, array $def): self
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name) || $name === 'token') {
            throw new ConfigException("fields: ungültiger Feldname „{$name}“");
        }
        $type = $def['type'] ?? 'line';
        if (!in_array($type, self::TYPES, true)) {
            throw new ConfigException("fields.{$name}.type: unbekannter Typ");
        }
        $pattern = $def['pattern'] ?? ($type === 'phone' ? '~^[0-9+()/ .\-]{5,50}$~' : null);
        if ($pattern !== null && (!is_string($pattern) || @preg_match($pattern, '') === false)) {
            throw new ConfigException("fields.{$name}.pattern: kein gültiger regulärer Ausdruck");
        }
        $messages = $def['messages'] ?? [];
        return new self(
            $name,
            $type,
            (string) ($def['label'] ?? ucfirst($name)),
            (bool) ($def['required'] ?? false),
            $type === 'email' ? 254 : (int) ($def['max'] ?? self::DEFAULT_MAX[$type]),
            $pattern,
            (string) ($def['value'] ?? '1'),
            is_array($messages) ? $messages : [],
        );
    }

    public function isMultiline(): bool
    {
        return $this->type === 'text';
    }

    /**
     * Bereinigt den Rohwert. Einzeilige Felder verlieren Steuerzeichen (verhindert Header-Injection).
     * Die E-Mail-Adresse bleibt unverändert, damit ein Zeilenumbruch darin als ungültig auffällt.
     */
    public function clean(mixed $raw): string
    {
        $value = is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? trim($raw) : '';
        return match ($this->type) {
            'line', 'phone' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)),
            'checkbox' => $value === $this->value ? $value : '',
            default => $value,
        };
    }

    /** Liefert die Fehlermeldung oder null, wenn der Wert gültig ist. */
    public function validate(string $value): ?string
    {
        if ($value === '') {
            return $this->required ? $this->message('required') : null;
        }
        return match ($this->type) {
            'email' => strlen($value) > 254 || !filter_var($value, FILTER_VALIDATE_EMAIL) ? $this->message('invalid') : null,
            'text' => mb_strlen(str_replace("\r\n", "\n", $value)) > $this->max ? $this->message('max') : null,
            'line', 'phone' => match (true) {
                mb_strlen($value) > $this->max => $this->message($this->type === 'phone' ? 'invalid' : 'max'),
                $this->pattern !== null && !preg_match($this->pattern, $value) => $this->message('invalid'),
                default => null,
            },
            default => null,
        };
    }

    private function message(string $key): string
    {
        $text = $this->messages[$key] ?? self::TYPE_MESSAGES[$this->type][$key] ?? self::DEFAULT_MESSAGES[$key];
        return strtr((string) $text, ['{label}' => $this->label, '{max}' => (string) $this->max]);
    }
}
