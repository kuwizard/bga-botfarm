<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** The database can't be opened or migrated, or a row doesn't hold what its column should. */
final class StoreException extends \RuntimeException
{
}
