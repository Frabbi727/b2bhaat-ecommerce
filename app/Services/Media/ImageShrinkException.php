<?php

declare(strict_types=1);

namespace App\Services\Media;

use RuntimeException;

/**
 * An upload that cannot be turned into a stored image; the message is safe to show to the uploader.
 */
class ImageShrinkException extends RuntimeException {}
