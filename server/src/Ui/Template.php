<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

/** Renders `server/templates/<name>.php` inside `layout.php`: the pages' shells, which the JS fills in. */
final class Template
{
    private const string DIR = __DIR__ . '/../../templates';

    /**
     * @param array<string, string> $vars what the template reads as `$vars['…']`; it escapes them with {@see e()}
     * @param ?string $script the ES module under `/assets/` that runs the page; null = a page without JS
     */
    public static function page(string $name, string $title, array $vars = [], ?string $script = null): string
    {
        return self::render('layout', ['title' => $title, 'script' => $script ?? '', 'content' => self::render($name, $vars)]);
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string, string> $vars */
    private static function render(string $name, array $vars): string
    {
        ob_start();
        try {
            // Its own scope, so a template sees $vars and nothing else
            (static function (string $file, array $vars): void {
                require $file;
            })(self::DIR . "/{$name}.php", $vars);
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
