<?php

namespace EduLazaro\IndexNow;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use EduLazaro\IndexNow\Support\Value;
use InvalidArgumentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use LogicException;
use Throwable;

/**
 * How one model maps onto URLs, and which writes are worth announcing.
 *
 * Conditions are declared by chaining, and every one of them has to hold: they
 * combine with AND. Within a single condition, an array of values is an OR.
 *
 *     ->when('review', 'correct')
 *     ->when('status', ['published', 'featured'])
 *     ->whenBecame('published', true)
 *
 * Two kinds of condition live here, and the difference decides where each one
 * can be used. `when` and `whenHolds` ask about the record as it stands, so
 * they work anywhere, `indexnow:sync` included. The rest ask about a change,
 * which only exists during a write, so they only apply to model events.
 */
class Registration
{
    /** @var string Stands for "no constraint", so a condition can still match a literal null. */
    public const ANY = "\0indexnow:any";

    /**
     * Condition types that ask about the record as it stands rather than about
     * a change. These are the ones a backfill can answer, so they are also the
     * ones that do not turn a registration into a transition rule.
     *
     * @var list<string>
     */
    protected const STATE_TYPES = ['predicate', 'holds', 'truthy', 'falsy', 'compare'];

    /** @var list<array<string, mixed>> Declared conditions, combined with AND. */
    protected array $conditions = [];

    protected Closure|string|null $url = null;

    protected Closure|string|array|null $affects = null;

    /** @var list<string> */
    protected array $ignoring = [];

    /** @var array{attribute: string, value: mixed}|null */
    protected ?array $sets = null;

    protected ?string $publishesAt = null;

    protected ?string $changesAt = null;

    protected ?Policy $resolvedPolicy = null;

    /**
     * Create the registration for one model.
     *
     * @param class-string<Model> $model
     * @param class-string<Policy>|null $policy
     * @return void
     */
    public function __construct(
        public readonly string $model,
        protected ?string $policy = null,
    ) {
    }

    /**
     * Define how the URL of a record is built. A closure receives the record;
     * a string is taken as a route name and resolved with the record bound to
     * it, unless it already looks like a URL or an absolute path.
     *
     *     ->url('blog.show')
     *     ->url(fn (Post $post) => route('blog.show', $post->slug))
     *     ->url('https://example.com/about')
     *
     * @param Closure(Model): ?string|string $resolver
     * @return static
     */
    public function url(Closure|string $resolver): static
    {
        $this->url = $resolver;

        return $this;
    }

    /**
     * The value an attribute has to hold right now. Pass an array to accept
     * any of several values, or a closure to judge the whole record.
     *
     *     ->when('published')                                  // holds something true
     *     ->when('status', 'published')                        // holds that value
     *     ->when('comment_count', '>', 0)                      // compared
     *     ->when(['status' => 'published', 'review' => 'correct'])
     *     ->when(fn (Post $post) => $post->published_at?->isPast())
     *
     * Named on its own, an attribute has to hold something true, read the way
     * PHP reads it: 1 and true pass, 0 and "0" and null and "" do not. That is
     * the shape a flag column takes, whichever way it reached memory.
     *
     * With three arguments it is compared instead of matched. Operators:
     * =, ==, !=, <>, >, >=, < and <=. Numbers are compared as numbers, however
     * the driver hands them over, so a count in a string still orders right.
     *
     * A map of attributes is an AND. For several possible values of one
     * attribute, use whenIn().
     *
     * @param string|Closure|array<string, mixed> $attribute
     * @param mixed $operator An operator when a third argument follows, the expected value otherwise.
     * @param mixed $value
     * @return static
     */
    public function when(string|Closure|array $attribute, mixed $operator = self::ANY, mixed $value = self::ANY): static
    {
        if ($attribute instanceof Closure) {
            $this->conditions[] = ['type' => 'predicate', 'callback' => $attribute];

            return $this;
        }

        // Named on its own: nothing to match against, so it is a truth test.
        if (! is_array($attribute) && $operator === self::ANY) {
            $this->conditions[] = ['type' => 'truthy', 'attribute' => $attribute];

            return $this;
        }

        if ($value === self::ANY) {
            return $this->add('holds', $attribute, $operator);
        }

        $this->conditions[] = [
            'type' => 'compare',
            'attribute' => $attribute,
            'operator' => $this->operator($operator),
            'value' => $value,
        ];

        return $this;
    }

    /**
     * The opposite of naming an attribute on its own: it has to hold something
     * false. Given a value, it has to hold anything but that value.
     *
     *     ->whenNot('index_now_sent')
     *     ->whenNot('status', 'draft')
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function whenNot(string $attribute, mixed $value = self::ANY): static
    {
        if ($value === self::ANY) {
            $this->conditions[] = ['type' => 'falsy', 'attribute' => $attribute];

            return $this;
        }

        return $this->when($attribute, '!=', $value);
    }

    /**
     * Check an operator at declaration time rather than leaving a typo to fail
     * silently on a write months later.
     *
     * @param mixed $operator
     * @return string
     */
    protected function operator(mixed $operator): string
    {
        $known = ['=', '==', '!=', '<>', '>', '>=', '<', '<='];

        if (! is_string($operator) || ! in_array($operator, $known, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown IndexNow operator [%s]. Use one of: %s.',
                is_string($operator) ? $operator : get_debug_type($operator),
                implode(', ', $known),
            ));
        }

        return $operator;
    }

    /**
     * Any of several values an attribute may hold right now.
     *
     *     ->whenIn('status', ['published', 'featured'])
     *
     * @param string $attribute
     * @param array<int, mixed> $values
     * @return static
     */
    public function whenIn(string $attribute, array $values): static
    {
        return $this->add('holds', $attribute, $values);
    }

    /**
     * Any of several values an attribute may have held before this write.
     *
     * @param string $attribute
     * @param array<int, mixed> $values
     * @return static
     */
    public function whenWasIn(string $attribute, array $values): static
    {
        return $this->add('was', $attribute, $values);
    }

    /**
     * Any of several values an attribute may have just taken.
     *
     *     ->whenBecameIn('status', ['published', 'featured'])
     *
     * @param string $attribute
     * @param array<int, mixed> $values
     * @return static
     */
    public function whenBecameIn(string $attribute, array $values): static
    {
        return $this->add('became', $attribute, $values);
    }

    /**
     * Any of several values an attribute may have stopped holding.
     *
     * @param string $attribute
     * @param array<int, mixed> $values
     * @return static
     */
    public function whenLeftIn(string $attribute, array $values): static
    {
        return $this->add('left', $attribute, $values);
    }

    /**
     * The same as when(), spelled out. Reads better next to whenWas().
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function whenHolds(string|array $attribute, mixed $value = self::ANY): static
    {
        return $this->add('holds', $attribute, $value);
    }

    /**
     * The value an attribute had before this write.
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function whenWas(string|array $attribute, mixed $value = self::ANY): static
    {
        return $this->add('was', $attribute, $value);
    }

    /**
     * The attributes that have to have changed, whatever their values.
     *
     * @param string ...$attributes
     * @return static
     */
    public function whenChanged(string|array ...$attributes): static
    {
        $flat = [];

        foreach ($attributes as $attribute) {
            foreach ((array) $attribute as $name) {
                $flat[] = $name;
            }
        }

        $this->conditions[] = ['type' => 'changed', 'attributes' => $flat];

        return $this;
    }

    /**
     * The value an attribute has to have just taken, having held something
     * else before.
     *
     *     ->whenBecame('published', true)
     *
     * For several possible values, use whenBecameIn().
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function whenBecame(string|array $attribute, mixed $value = self::ANY): static
    {
        return $this->add('became', $attribute, $value);
    }

    /**
     * The exact transition, both ends pinned down.
     *
     *     ->whenBecameFrom('status', 'published', 'draft')
     *
     * Either end accepts an array of values, meaning any of them.
     *
     * @param string $attribute
     * @param mixed $to
     * @param mixed $from
     * @return static
     */
    public function whenBecameFrom(string $attribute, mixed $to, mixed $from): static
    {
        $this->conditions[] = ['type' => 'becameFrom', 'attribute' => $attribute, 'value' => $to, 'from' => $from];

        return $this;
    }

    /**
     * The value an attribute has to have stopped holding.
     *
     *     ->whenLeft('status', 'published')
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function whenLeft(string|array $attribute, mixed $value = self::ANY): static
    {
        return $this->add('left', $attribute, $value);
    }

    /**
     * Match when a numeric attribute goes up. Only the direction matters, not
     * how much: a counter moving from 3 to 4 matches just like one moving from
     * 0 to 90. A previous value that is missing or not numeric counts as zero,
     * so the first time a counter is written it reads as a rise.
     *
     *     ->whenIncrements('comment_count')
     *
     * To catch only the first rise, which is the usual "this record now has
     * enough content to be worth indexing" case, use whenLeft($attribute, 0)
     * instead: this one fires on every later rise as well.
     *
     * @param string $attribute
     * @return static
     */
    public function whenIncrements(string $attribute): static
    {
        return $this->add('increments', $attribute, self::ANY);
    }

    /**
     * Turn a string into a URL: left alone when it already is one, resolved as
     * a route name with the record bound to it otherwise.
     *
     * @param string $url
     * @param Model $model
     * @return string|null
     */
    protected function resolveUrl(string $url, Model $model): ?string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, '/')) {
            return $url;
        }

        // A state of the record can be missing what the route needs: a slug an
        // observer fills in during the same write, or the state the record held
        // *before* that write, which the observer resolves to announce the URL
        // that is going away. Neither names a URL that ever existed, so there is
        // nothing to submit and null is the honest answer.
        //
        // Throwing here would propagate out of the model observer and abort the
        // caller's save, which is a far worse failure than a missed submission:
        // announcing a URL is never worth losing the write it was announcing.
        // A route name that does not exist still throws, because that is a
        // configuration mistake rather than a record without a URL.
        try {
            return route($url, $model);
        } catch (UrlGenerationException) {
            return null;
        }
    }

    /**
     * Record one condition, or several when given a map of attributes. A map
     * is an AND: every pair becomes a condition of its own.
     *
     * @param string $type
     * @param string|array<string, mixed> $attribute
     * @param mixed $value
     * @return static
     */
    protected function add(string $type, string|array $attribute, mixed $value): static
    {
        if (is_array($attribute)) {
            foreach ($attribute as $name => $expected) {
                $this->conditions[] = ['type' => $type, 'attribute' => $name, 'value' => $expected];
            }

            return $this;
        }

        $this->conditions[] = ['type' => $type, 'attribute' => $attribute, 'value' => $value];

        return $this;
    }

    /**
     * Write an attribute on the record once its URL has been handed over, so
     * "already submitted" lives in the database instead of having to be
     * inferred from a transition landing on exactly the right write.
     *
     *     ->whenNot('index_now_sent')
     *     ->sets('index_now_sent')
     *
     * The value defaults to true, which is the flag column case. Pass another
     * one for anything else, and a closure to build it from the record:
     *
     *     ->sets('indexed_at', fn () => now())
     *     ->sets('index_state', 'submitted')
     *
     * Put the same attribute in the conditions, as above, and the record drops
     * out of the registration the moment it is written: submitted once, ever,
     * however many times it is saved afterwards. It also makes indexnow:sync
     * resumable, since each pass only picks up what is left.
     *
     * The write is quiet. It has to be: the attribute is part of the conditions,
     * so a normal save would fire another event, the record would read as having
     * just left the index, and the URL would go out a second time.
     *
     * Writing it means handed over, not accepted by a search engine. The buffer
     * carries URLs and nothing else, so by the time a submission succeeds or
     * fails there is no record left to point back at. Listen for
     * SubmissionFailed if a failure has to undo it.
     *
     * @param string $attribute
     * @param mixed $value
     * @return static
     */
    public function sets(string $attribute, mixed $value = true): static
    {
        $this->sets = ['attribute' => $attribute, 'value' => $value];

        return $this;
    }

    /**
     * Write what sets() declared, when it declared anything. Quiet, and never
     * on a record that is no longer there to write to.
     *
     * @param Model $model
     * @return void
     */
    public function applySet(Model $model): void
    {
        if ($this->sets === null || ! $model->exists) {
            return;
        }

        $value = $this->sets['value'];

        $model->setAttribute(
            $this->sets['attribute'],
            $value instanceof Closure ? $value($model) : $value,
        );

        $model->saveQuietly();
    }

    /**
     * The column holding the moment a record goes public, which makes this
     * registration a source for indexnow:due as well as an observer.
     *
     *     ->publishesAt('published_at')
     *
     * A scheduled record produces no write when its date arrives, so no event
     * ever announces it. This lets indexnow:due find it once the date passes,
     * applying the same when() conditions and the same url() as everywhere
     * else. Only conditions about the record as it stands take part, exactly
     * as in indexnow:sync.
     *
     * @param string $column
     * @return static
     */
    public function publishesAt(string $column): static
    {
        $this->publishesAt = $column;

        return $this;
    }

    /**
     * The column holding the moment the content of a published record last
     * changed. Without it only the publish date counts, so an edit to a
     * published record made through the query builder is never announced.
     * Needs publishesAt().
     *
     *     ->publishesAt('published_at')->changesAt('content_updated_at')
     *
     * @param string $column
     * @return static
     */
    public function changesAt(string $column): static
    {
        $this->changesAt = $column;

        return $this;
    }

    /**
     * The publish date column declared with publishesAt(), if any.
     *
     * @return string|null
     */
    public function publishColumn(): ?string
    {
        return $this->publishesAt;
    }

    /**
     * The change date column declared with changesAt(), if any.
     *
     * @return string|null
     */
    public function changeColumn(): ?string
    {
        return $this->changesAt;
    }

    /**
     * Define which attributes do not count as a content change.
     *
     * @param list<string> $attributes
     * @return static
     */
    public function ignoring(array $attributes): static
    {
        $this->ignoring = array_values($attributes);

        return $this;
    }

    /**
     * Define other URLs this record's writes leave out of date. Accepts a
     * closure, a route name, a literal URL, or an array of any of those.
     *
     *     ->affects('blog.index')
     *     ->affects(['blog.index', 'https://example.com/sitemap-page'])
     *     ->affects(fn (Post $post) => [route('blog.category', $post->category)])
     *
     * @param Closure(Model): list<string>|string|array<int, string> $resolver
     * @return static
     */
    public function affects(Closure|string|array $resolver): static
    {
        $this->affects = $resolver;

        return $this;
    }

    /**
     * The URL of a record, from the closure or from the policy.
     *
     * @param Model $model
     * @return string|null
     */
    public function urlFor(Model $model): ?string
    {
        if ($this->url) {
            return $this->url instanceof Closure
                ? ($this->url)($model)
                : $this->resolveUrl($this->url, $model);
        }

        if ($policy = $this->policy()) {
            return $policy->url($model);
        }

        throw new LogicException(
            "No IndexNow URL resolver defined for [{$this->model}]. Call url() on the registration or pass a policy class to track()."
        );
    }

    /**
     * Whether the given state of the record belongs in a search index.
     *
     * Only the conditions that can be answered from one state take part, which
     * is what lets indexnow:sync walk a table where no previous state exists.
     *
     * @param Model $model
     * @return bool
     */
    public function passes(Model $model): bool
    {
        if (! $this->isPublished($model)) {
            return false;
        }

        foreach ($this->conditions as $condition) {
            if (! in_array($condition['type'], self::STATE_TYPES, true)) {
                continue;
            }

            if (! $this->stateHolds($model, $condition)) {
                return false;
            }
        }

        return $this->policy()?->when($model) ?? true;
    }

    /**
     * Whether the date declared with publishesAt() has arrived. A record with
     * no date, or with one still ahead, is not public yet: indexnow:due
     * announces it when the date comes, so a scheduled post is neither
     * submitted on save nor listed by indexnow:sync.
     *
     * @param Model $model
     * @return bool
     */
    public function isPublished(Model $model): bool
    {
        if ($this->publishesAt === null) {
            return true;
        }

        $date = $model->getAttribute($this->publishesAt);

        if ($date === null || $date === '') {
            return false;
        }

        try {
            $date = $date instanceof DateTimeInterface ? CarbonImmutable::instance($date) : CarbonImmutable::parse((string) $date);
        } catch (Throwable) {
            return false;
        }

        return $date->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * Whether a condition about the record as it stands holds. Shared with
     * conditionHolds() so a transition rule and a backfill read a condition
     * exactly the same way.
     *
     * @param Model $model
     * @param array<string, mixed> $condition
     * @return bool
     */
    protected function stateHolds(Model $model, array $condition): bool
    {
        $attribute = $condition['attribute'] ?? null;

        return match ($condition['type']) {
            'predicate' => (bool) ($condition['callback'])($model),
            'holds' => $this->valueMatches($model->getAttribute($attribute), $condition['value']),
            'truthy' => (bool) Value::normalise($model->getAttribute($attribute)),
            'falsy' => ! Value::normalise($model->getAttribute($attribute)),
            'compare' => $this->compares($model->getAttribute($attribute), $condition['operator'], $condition['value']),
            default => true,
        };
    }

    /**
     * Whether a value stands in the given relation to another. Numbers are
     * compared as numbers whatever their PHP type, since a driver may hand a
     * count over as a string and "9" > "10" would otherwise be true.
     *
     * @param mixed $actual
     * @param string $operator
     * @param mixed $expected
     * @return bool
     */
    protected function compares(mixed $actual, string $operator, mixed $expected): bool
    {
        $actual = Value::normalise($actual);
        $expected = Value::normalise($expected);

        if ($operator === '=' || $operator === '==') {
            return Value::matches($actual, $expected);
        }

        if ($operator === '!=' || $operator === '<>') {
            return ! Value::matches($actual, $expected);
        }

        // Ordering something against nothing has no answer, so it is not one.
        if ($actual === null || $expected === null) {
            return false;
        }

        if (is_numeric($actual) && is_numeric($expected)) {
            $actual = $actual + 0;
            $expected = $expected + 0;
        }

        return match ($operator) {
            '>' => $actual > $expected,
            '>=' => $actual >= $expected,
            '<' => $actual < $expected,
            default => $actual <= $expected,
        };
    }

    /**
     * Whether this write should be submitted, judged from the change itself.
     *
     * Returns null when no transition condition was declared, which leaves the
     * decision to whether the record entered or left the index.
     *
     * @param Change $change
     * @return bool|null
     */
    public function decide(Change $change): ?bool
    {
        if (! $this->hasTransitions()) {
            return null;
        }

        if (! $this->isPublished($change->model)) {
            return false;
        }

        foreach ($this->conditions as $condition) {
            if (! $this->conditionHolds($change, $condition)) {
                return false;
            }
        }

        return $this->policy()?->when($change->model) ?? true;
    }

    /**
     * Whether any declared condition talks about a change rather than a state.
     *
     * @return bool
     */
    public function hasTransitions(): bool
    {
        foreach ($this->conditions as $condition) {
            if (! in_array($condition['type'], self::STATE_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one condition holds for this change.
     *
     * @param Change $change
     * @param array<string, mixed> $condition
     * @return bool
     */
    protected function conditionHolds(Change $change, array $condition): bool
    {
        $attribute = $condition['attribute'] ?? null;
        $value = $condition['value'] ?? null;

        if (in_array($condition['type'], self::STATE_TYPES, true)) {
            return $this->stateHolds($change->model, $condition);
        }

        return match ($condition['type']) {
            'was' => $this->valueMatches($change->was($attribute), $value),
            'changed' => $change->changed(...$condition['attributes']),
            'became' => $this->any($value, fn ($candidate) => $change->became($attribute, $candidate)),
            'becameFrom' => $this->any($value, fn ($candidate) => $change->holds($attribute, $candidate))
                && $this->any($condition['from'], fn ($candidate) => $change->held($attribute, $candidate)),
            'left' => $this->any($value, fn ($candidate) => $change->left($attribute, $candidate)),
            'increments' => $this->increased($change->was($attribute), $change->is($attribute)),
            default => true,
        };
    }

    /**
     * Whether a numeric value went up. A previous value that is missing or not
     * numeric counts as zero, so writing a counter for the first time reads as
     * a rise; a new value that is not numeric never does.
     *
     * @param mixed $before
     * @param mixed $after
     * @return bool
     */
    protected function increased(mixed $before, mixed $after): bool
    {
        if (! is_numeric($after)) {
            return false;
        }

        return ($after + 0) > (is_numeric($before) ? $before + 0 : 0);
    }

    /**
     * Whether an attribute matches an expected value, where an array of values
     * means any of them and ANY means no constraint at all. Comparison is
     * strict, bar the boolean case Value handles.
     *
     * @param mixed $actual
     * @param mixed $expected
     * @return bool
     */
    protected function valueMatches(mixed $actual, mixed $expected): bool
    {
        if ($expected === self::ANY) {
            return true;
        }

        return $this->any($expected, fn ($candidate) => Value::matches($actual, $candidate));
    }

    /**
     * Run a test against one value or against any value of an array.
     *
     * @param mixed $expected
     * @param Closure(mixed): bool $test
     * @return bool
     */
    protected function any(mixed $expected, Closure $test): bool
    {
        foreach (is_array($expected) ? $expected : [$expected] as $candidate) {
            if ($test($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The other URLs left out of date by writing this record.
     *
     * @param Model $model
     * @return list<string>
     */
    public function affectedUrls(Model $model): array
    {
        $urls = match (true) {
            $this->affects instanceof Closure => ($this->affects)($model),
            $this->affects !== null => array_map(
                fn ($url) => $this->resolveUrl($url, $model),
                (array) $this->affects,
            ),
            $this->policy() !== null => $this->policy()->affects($model),
            default => [],
        };

        return array_values(array_filter((array) $urls));
    }

    /**
     * The attributes whose change is not a content change.
     *
     * @return list<string>
     */
    public function ignoredAttributes(): array
    {
        if ($this->ignoring !== []) {
            return $this->ignoring;
        }

        return $this->policy()?->ignoring() ?? [];
    }

    /**
     * The policy class backing this registration, if there is one.
     *
     * @return string|null
     */
    public function policyClass(): ?string
    {
        return $this->policy;
    }

    /**
     * How this registration was configured, for the models command.
     *
     * @return string
     */
    public function describe(): string
    {
        $parts = array_map(static fn ($condition) => $condition['type'], $this->conditions);

        if ($this->policy) {
            array_unshift($parts, $this->policy);
        }

        return $parts === [] ? 'no conditions' : implode(', ', $parts);
    }

    /**
     * The resolved policy instance, if this registration has one.
     *
     * @return Policy|null
     */
    protected function policy(): ?Policy
    {
        if (! $this->policy) {
            return null;
        }

        return $this->resolvedPolicy ??= app($this->policy);
    }
}
