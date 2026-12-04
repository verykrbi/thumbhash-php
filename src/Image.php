<?php

namespace krbi\ThumbHash;

/**
 * A decoded placeholder image.
 */
final class Image
{
    /**
     * @param string $rgba Binary string of `$width * $height * 4` bytes, row by row. RGB is not premultiplied by A.
     */
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $rgba,
    ) {
    }
}
