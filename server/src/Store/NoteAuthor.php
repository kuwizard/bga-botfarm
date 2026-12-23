<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** `cluster_notes.author` (§4.7). */
enum NoteAuthor: string
{
    case Pavel = 'pavel';
    case Claude = 'claude';
}
