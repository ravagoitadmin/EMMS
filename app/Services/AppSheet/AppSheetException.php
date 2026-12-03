<?php

namespace App\Services\AppSheet;

use RuntimeException;

/**
 * The AppSheet API refused or failed a request. The message is safe to show (it never contains the access key).
 */
class AppSheetException extends RuntimeException {}
