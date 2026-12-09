<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** HTML-Seiten für den Ablauf ohne JavaScript. */
final class Page
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    /** @param array<string, string> $errors */
    public function result(int $status, bool $ok, string $message, array $errors): string
    {
        $t = $this->config->texts;
        $list = $errors ? '<ul><li>' . implode('</li><li>', array_map(self::e(...), $errors)) . '</li></ul>' : '';
        return $this->render($status, '<h1>' . self::e($ok ? $t['title_success'] : $t['title_failure']) . '</h1><p>' . self::e($message) . '</p>' . $list);
    }

    /**
     * Zwischenseite: zeigt die Angaben und schickt sie mit frischem Token erneut ab.
     *
     * @param array<string, string> $values
     */
    public function confirm(array $values, string $token, string $action): string
    {
        $shown = '';
        $hidden = '';
        foreach ($this->config->fields as $name => $field) {
            $value = $values[$name] ?? '';
            if ($value === '') {
                continue;
            }
            $hidden .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
            if ($field->type !== 'checkbox') {
                $shown .= '<p class="sm-field' . ($field->isMultiline() ? ' sm-multiline' : '') . '">' . self::e($value) . '</p>';
            }
        }
        $hidden .= '<input type="hidden" name="token" value="' . self::e($token) . '">';
        $t = $this->config->texts;
        return $this->render(200, '<h1>' . self::e($t['title_confirm']) . '</h1>' . $shown
            . '<form method="post" action="' . self::e($action) . '">' . $hidden
            . '<button class="sm-button">' . self::e($t['confirm_button']) . '</button></form>');
    }

    private function render(int $status, string $content): string
    {
        $p = $this->config->page;
        if (is_callable($p['render'])) {
            return (string) $p['render']($content, $status);
        }
        $back = is_string($p['back_url']) && $p['back_url'] !== ''
            ? '<p><a href="' . self::e($p['back_url']) . '">' . self::e((string) $p['back_label']) . '</a></p>'
            : '';
        return '<!doctype html><html lang="' . self::e((string) $p['lang']) . '"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . self::e((string) $p['title']) . '</title><style>' . str_replace('</', '<\/', (string) $p['css']) . '</style>'
            . '<body>' . $content . $back . '</body></html>';
    }
}
