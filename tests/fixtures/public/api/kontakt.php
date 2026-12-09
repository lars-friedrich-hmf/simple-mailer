<?php
// Einbindung wie in einem echten Projekt: Webroot ist public/, Projektordner liegt darüber.
require dirname(__DIR__, 4) . '/vendor/autoload.php';

$base = getenv('TEST_BASE_DIR');
HmForge\SimpleMailer\Handler::run($base, require $base . '/mailer.config.php');
