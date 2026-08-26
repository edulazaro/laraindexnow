<?php

namespace EduLazaro\IndexNow;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * One write, with both states of the record: what it was and what it is.
 *
 * This is what a rule needs in order to talk about transitions. Asking whether
 * a record is published now cannot tell you that it just became published, and
 * that difference is the whole point of the protocol: you submit a URL because
 * something changed, not because of what it currently holds.
 */
final class Change
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const DELETED = 'deleted';

    public const RESTORED = 'restored';

    /**
     * Create the change.
     *
     * @param Model $model The record as it is now.
     * @param Model|null $original The record as it was, null when it was just created.
     * @param string $event
     * @return void
     */
    public function __construct(
        public readonly Model $model,
        public readonly ?Model $original,
        public readonly string $event,
    ) {
    }

    /**
     * The value an attribute holds now.
     *
     * @param string $attribute
     * @return mixed
     */
    public function is(string $attribute): mixed
    {
        return $this->model->getAttribute($attribute);
    }

    /**
     * The value an attribute held before this write.
     *
     * @param string $attribute
     * @return mixed
     */
    public function was(string $attribute): mixed
    {
        return $this->original?->getAttribute($attribute);
    }

    /**
     * Whether any of the given attributes hold a different value than before.
     * With no arguments, whether anything at all changed.
     *
     * @param string ...$attributes
     * @return bool
     */
    public function changed(string ...$attributes): bool
    {
        if ($attributes === []) {
            // Not getChanges(): Eloquent only fills it on updates, so it is
            // empty on a create, which would read as "nothing changed".
            return $this->original === null
                || $this->model->getAttributes() != $this->original->getAttributes();
        }

        foreach ($attributes as $attribute) {
            if ($this->normalise($this->was($attribute)) !== $this->normalise($this->is($attribute))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an attribute just took a value it did not hold before. Give it a
     * `from` as well to require the exact transition:
     *
     *     $change->became('status', 'published')
     *     $change->became('status', 'published', from: 'draft')
     *
     * Backed enums are compared by their value, so a cast attribute can be
     * matched against a plain string.
     *
     * @param string $attribute
     * @param mixed $to
     * @param mixed $from
     * @return bool
     */
    public function became(string $attribute, mixed $to, mixed $from = null): bool
    {
        if ($this->normalise($this->is($attribute)) !== $this->normalise($to)) {
            return false;
        }

        $previous = $this->normalise($this->was($attribute));

        return $from === null
            ? $previous !== $this->normalise($to)
            : $previous === $this->normalise($from);
    }

    /**
     * Whether an attribute stopped holding a value it held before.
     *
     * @param string $attribute
     * @param mixed $from
     * @return bool
     */
    public function left(string $attribute, mixed $from): bool
    {
        return $this->normalise($this->was($attribute)) === $this->normalise($from)
            && $this->normalise($this->is($attribute)) !== $this->normalise($from);
    }

    /**
     * Whether an attribute holds this value now, comparing backed enums by
     * their value.
     *
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function holds(string $attribute, mixed $value): bool
    {
        return $this->normalise($this->is($attribute)) === $this->normalise($value);
    }

    /**
     * Whether an attribute held this value before this write.
     *
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function held(string $attribute, mixed $value): bool
    {
        return $this->normalise($this->was($attribute)) === $this->normalise($value);
    }

    /**
     * Whether the record was just created.
     *
     * @return bool
     */
    public function created(): bool
    {
        return $this->event === self::CREATED;
    }

    /**
     * Whether the record was just edited.
     *
     * @return bool
     */
    public function updated(): bool
    {
        return $this->event === self::UPDATED;
    }

    /**
     * Whether the record was just deleted.
     *
     * @return bool
     */
    public function deleted(): bool
    {
        return $this->event === self::DELETED;
    }

    /**
     * Whether the record was just restored from a soft delete.
     *
     * @return bool
     */
    public function restored(): bool
    {
        return $this->event === self::RESTORED;
    }

    /**
     * Unwrap backed enums so a cast attribute compares against a plain value.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function normalise(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
