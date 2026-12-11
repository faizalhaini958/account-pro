<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A document action is not allowed in the document's current state (already
 * posted, not enough stock, allocation over the balance, ...). Thrown inside the
 * locking transaction so the check and the write are atomic; rendered as a
 * redirect back with an `error` flash (see bootstrap/app.php).
 */
class DocumentStateException extends RuntimeException {}
