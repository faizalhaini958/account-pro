<?php

namespace App\Services\Payments\Chip;

/** G4-01: a CHIP API call failed. The message is safe to show (never contains the key). */
class ChipException extends \RuntimeException {}
