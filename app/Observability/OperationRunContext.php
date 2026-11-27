<?php

namespace App\Observability;

use App\Models\OperationRun;

final class OperationRunContext
{
    public function __construct(
        public ?OperationRun $run,
        public int $startedAtNanoseconds
    ) {
    }
}
