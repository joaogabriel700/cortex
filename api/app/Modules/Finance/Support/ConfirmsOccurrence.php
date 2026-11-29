<?php

namespace App\Modules\Finance\Support;

use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use Closure;
use Ramsey\Uuid\Uuid;

/** For the writers of the records that "confirm payment" creates. The link is only made there. */
trait ConfirmsOccurrence
{
    /** The occurrence being confirmed, only while createConfirmation() runs. */
    private ?string $confirming = null;

    /** @return array{0: object, 1: bool} */
    public function createConfirmation(string $userId, string $occurrenceId, array $input): array
    {
        $this->confirming = $occurrenceId;

        try {
            return $this->create($userId, $input);
        } finally {
            $this->confirming = null;
        }
    }

    /** A confirmation also accepts the deterministic id of its occurrence (sync.md §6). */
    protected function checkId(string $id): void
    {
        if ($this->confirming === null
            || $id !== Uuid::uuid5(OccurrenceGenerator::ID_NAMESPACE, "confirm|{$this->confirming}")->toString()) {
            parent::checkId($id);
        }
    }

    /** The link stays as it is: null for a new record, the stored occurrence for a confirmation. */
    private function occurrenceRule(?object $current): Closure
    {
        return fn (mixed $v): ?string => $v === ($this->confirming ?? $current?->recurrence_occurrence_id) ? null : 'prohibited';
    }
}
