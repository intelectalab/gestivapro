<?php

namespace App\Support\Ai;

use RuntimeException;

/** S51 (OPI-02): el proveedor de IA respondió 429 (saturado o límite de la cuenta). En la cola se reintenta con espera. */
class AiRateLimited extends RuntimeException {}
