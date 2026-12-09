<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Inhaltliche Spamprüfung: eindeutige Merkmale und weiche Signale. */
final class SpamCheck
{
    public const DEFAULT_TERMS = '~\b(viagra|cialis|casino|porn|escort|crypto|bitcoin|seo services?)\b~i';

    private const URLS = '~(https?://|www\.)~i';

    public function __construct(
        private readonly string $terms = self::DEFAULT_TERMS,
        private readonly int $minSeconds = 3,
    ) {
    }

    /** Link-Markup aus Foren-Software tippt kein Mensch in ein Kontaktformular. */
    public function hasLinkMarkup(string $message): bool
    {
        return (bool) preg_match('~\[(url|link)[=\]]|<a\s|href\s*=~i', $message);
    }

    /**
     * Weiche Signale: einzeln auch bei echten Anfragen möglich.
     *
     * @return list<string>
     */
    public function signals(string $message, string $name, int $tokenAge): array
    {
        $letters = preg_match_all('~\p{L}~u', $message . $name);
        $foreign = preg_match_all('~[\p{Cyrillic}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Thai}]~u', $message . $name);
        return array_keys(array_filter([
            'schnell abgeschickt' => $tokenAge < $this->minSeconds,
            'viele Links' => preg_match_all(self::URLS, $message) > 2,
            'Link im Namen' => (bool) preg_match(self::URLS, $name),
            'Spam-Begriff' => $this->terms !== '' && preg_match($this->terms, $message . ' ' . $name),
            'fremde Schrift' => $letters > 20 && $foreign / $letters > 0.3,
        ]));
    }
}
