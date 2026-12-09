<?php
// Projektkonfiguration für hmforge/simple-mailer. Kopieren nach mailer.config.php im
// Projektordner (außerhalb des Webroots) und anpassen. Diese Datei wird versioniert;
// Zugangsdaten stehen in der .env, nicht hier.
// Pflicht sind nur 'from' und 'to'. Alles andere hat Standardwerte.
return [
    'from' => 'website@example.org',       // feste Absenderadresse, muss zum SMTP-Konto passen
    'from_name' => 'Website',
    'to' => 'empfaenger@example.org',      // eine Adresse oder eine Liste
    'reply_to' => 'visitor',               // 'visitor', feste Adresse oder '' für keine
    'max_per_hour' => 5,                   // Anfragen je IP und Stunde
    'max_total_per_hour' => 60,            // Obergrenze über alle Absender, 0 = aus
    'allowed_origins' => [],               // weitere erlaubte Origins, z. B. 'http://localhost:4321'

    // Betreff: Text oder Funktion, die die bereinigten Feldwerte erhält
    'subject' => fn(array $f) => 'Anfrage über example.org' . ($f['unternehmen'] !== '' ? ': ' . $f['unternehmen'] : ''),

    // Felder in der Reihenfolge, in der sie in der Mail stehen.
    // Typen: line (einzeilig), text (mehrzeilig), email, phone, checkbox
    'fields' => [
        'name' => ['label' => 'Name', 'max' => 120],
        'unternehmen' => ['label' => 'Unternehmen', 'max' => 160],
        'email' => ['type' => 'email', 'label' => 'E-Mail', 'required' => true, 'messages' => [
            'invalid' => 'Bitte geben Sie eine gültige E-Mail-Adresse an, zum Beispiel name@firma.de.',
        ]],
        'telefon' => ['type' => 'phone', 'label' => 'Telefon'],
        'nachricht' => ['type' => 'text', 'label' => 'Nachricht', 'required' => true, 'max' => 5000, 'messages' => [
            'required' => 'Bitte beschreiben Sie kurz Ihr Anliegen.',
        ]],
        'datenschutz' => ['type' => 'checkbox', 'required' => true, 'messages' => [
            'required' => 'Bitte bestätigen Sie, dass Sie die Datenschutzerklärung zur Kenntnis genommen haben.',
        ]],
    ],

    // Texte für Antworten; nicht genannte behalten den Standard
    'texts' => [
        'failure' => 'Ihre Anfrage konnte nicht gesendet werden. Bitte versuchen Sie es erneut.',
    ],

    // Aussehen der HTML-Seiten (Ablauf ohne JavaScript)
    'page' => [
        'title' => 'Kontakt | Example',
        'back_url' => '/kontakt/',
    ],
];
