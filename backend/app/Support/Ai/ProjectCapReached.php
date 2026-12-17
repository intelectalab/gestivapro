<?php

namespace App\Support\Ai;

use RuntimeException;

/** S47-S48 (IAJ-03, RN-235): el proyecto llegó a su propio tope mensual de IA; las corridas de otros proyectos siguen. */
class ProjectCapReached extends RuntimeException {}
