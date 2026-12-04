<?php

namespace App\Support;

use RuntimeException;

/** Only fixed, non-secret diagnostic messages may enter this exception. */
final class AaaInventoryException extends RuntimeException
{
}
