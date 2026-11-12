<?php

namespace App\Support\Planning;

use RuntimeException;

/** S32 (RN-134): otra persona cambió las fechas desde que se leyeron (responde 409). */
class GanttConflict extends RuntimeException {}
