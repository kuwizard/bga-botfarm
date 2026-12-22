<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

use Botfarm\Server\Service\Os;

/** A notification on this Mac, through `osascript`. */
final class MacNotification implements Channel
{
    public function __construct(private readonly Os $os)
    {
    }

    public function send(string $title, string $message): ?string
    {
        $osascript = $this->os->find('osascript', ['/usr/bin']);
        if ($osascript === null) {
            return 'no osascript on this machine';
        }
        // The texts go as arguments, not into the script: a quote in a failure's message can't break it (or run
        // anything). The title comes first, because osascript would read a message starting with "-" as an option
        [$code, $output] = $this->os->run([
            $osascript, '-e', 'on run argv', '-e', 'display notification (item 2 of argv) with title (item 1 of argv)', '-e', 'end run',
            "Botfarm: {$title}", $message,
        ]);

        return $code === 0 ? null : "osascript exited with {$code}: " . trim($output);
    }
}
