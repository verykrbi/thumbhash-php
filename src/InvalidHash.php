<?php

namespace krbi\ThumbHash;

use InvalidArgumentException;

/**
 * Thrown when a hash is too short to be decoded.
 */
final class InvalidHash extends InvalidArgumentException
{
}
