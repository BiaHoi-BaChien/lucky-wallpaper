<?php

namespace App\Exceptions;

use RuntimeException;

/** The current worker slice is over. The run still has budget left. */
final class NotionSyncYield extends RuntimeException {}
