<?php
declare(strict_types=1);

namespace HmForge\SimpleMailer;

/** Pfadprüfung: Liegt etwas im Webroot und wäre damit öffentlich abrufbar? */
final class Path
{
    /** Wahr, wenn $path der Ordner $directory selbst ist oder darin liegt. $path muss noch nicht existieren. */
    public static function isInside(string $path, string $directory): bool
    {
        if ($path === '' || $directory === '') {
            return false;
        }
        $directory = realpath($directory);
        $path = self::resolve($path);
        if ($directory === false || $path === null) {
            return false;
        }
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        return $path === $directory || str_starts_with($path, $directory . DIRECTORY_SEPARATOR);
    }

    /** Löst Symlinks über den nächsten vorhandenen Elternordner auf. */
    private static function resolve(string $path): ?string
    {
        $rest = '';
        while (($real = realpath($path)) === false) {
            $parent = dirname($path);
            if ($parent === $path) {
                return null;
            }
            $rest = DIRECTORY_SEPARATOR . basename($path) . $rest;
            $path = $parent;
        }
        return rtrim($real, DIRECTORY_SEPARATOR) . $rest;
    }
}
