<?php

declare(strict_types=1);

namespace Lockers;

enum Received
{
    /** Stored for the first time. */
    case New;
    /** Already stored with the same content. Nothing to do. */
    case Repeat;
    /** The number is taken by different content. The sender is broken; nothing was changed. */
    case Conflict;
    case UnknownLocker;
}
