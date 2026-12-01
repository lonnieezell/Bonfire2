<?php

/**
 * This file is part of Bonfire.
 *
 * (c) Lonnie Ezell <lonnieje@gmail.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Bonfire\Content;

use Throwable;

/**
 * The tree file was written, but something after it failed, such as updating the index or recording the redirects.
 */
final class SavedWithErrorException extends ContentException
{
    /**
     * @param string $hash the hash of the tree file that was written
     */
    public function __construct(string $message, public readonly string $hash, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
