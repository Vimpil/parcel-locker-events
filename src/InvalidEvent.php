<?php

declare(strict_types=1);

namespace Lockers;

/** The message itself is malformed. It is refused at the door and never stored. */
final class InvalidEvent extends \InvalidArgumentException
{
}
