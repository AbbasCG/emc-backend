<?php

namespace App\Exceptions;

use Exception;

/** Internal signal of ProgramEvaluationService::issue(): the ledger already holds this message, so the invitation created for it is rolled back. */
final class EvaluationLedgerDuplicate extends Exception
{
}
