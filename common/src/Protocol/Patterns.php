<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The formats of names and ids in the contracts (PROTOCOL.md §4.1, D-BF-10). */
final class Patterns
{
    /** A project's name (manifest `name`) or a client's name */
    public const string NAME = '/^[a-z0-9][a-z0-9-]*$/D';

    /** `<project>/<YYYYMMDD-HHMMSS>` */
    public const string RUN = '/^[a-z0-9][a-z0-9-]*\/\d{8}-\d{6}$/D';

    /** `<project>/<code>`, the key of a lease reply's `bundles` */
    public const string PROJECT_CODE = '/^[a-z0-9][a-z0-9-]*\/[0-9a-f]{10}(\+[0-9a-f]{8})?$/D';

    public const string SHA256 = '/^[0-9a-f]{64}$/D';

    /** A command's outcome in an ack */
    public const string OUTCOME = '/^(done|failed: .+)$/sD';
}
