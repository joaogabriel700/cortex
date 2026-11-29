<?php

namespace App\Modules\Finance\Support;

use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Ramsey\Uuid\Uuid;

/**
 * Records whose id comes from the fields that identify them (sync.md §6): there is one row for
 * each identity, so removing it and setting it again revives it.
 */
abstract class IdentityWriter extends RecordWriter
{
    private const ID_NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca';

    /** @return list<string> the fields that make the id; they never change */
    abstract protected function identity(): array;

    /** The text the id is derived from. */
    abstract protected function identityName(string $userId, array $data): string;

    public static function uuid5(string $name): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, $name)->toString();
    }

    /** The id was checked against the fields before. */
    protected function checkId(string $id): void {}

    protected function checkIdentity(array $data, ?object $current): void
    {
        foreach ($current === null ? [] : $this->identity() as $field) {
            if ((string) $data[$field] !== (string) $current->{$field}) {
                throw new ProblemException('identity_field_immutable', 422);
            }
        }
    }

    /**
     * Creates (If-None-Match "*") or changes (If-Match) the record.
     *
     * @return array{0: object, 1: bool} the row and whether it was created now
     */
    public function put(string $userId, string $id, ?string $ifMatch, bool $onlyNew, array $input): array
    {
        if (! $onlyNew) {
            return [$this->update($userId, $id, $ifMatch, $input), false];
        }

        $data = $this->normalize(Fields::check($input, $this->rules(null)));
        $id = strtolower($id);

        if ($id !== self::uuid5($this->identityName($userId, $data))) {
            throw new ProblemException('invalid_deterministic_id', 422);
        }

        $this->lock($userId);
        $removed = $this->find($userId, $id, withDeleted: true);

        if ($removed !== null && $removed->deleted_at !== null) {
            $this->checkReferences($userId, $id, $data, null);
            $this->change($userId, $removed, $data + ['deleted_at' => null], $this->nextInstant($removed));

            return [$this->find($userId, $id), true];
        }

        return $this->create($userId, ['id' => $id] + $data);
    }
}
