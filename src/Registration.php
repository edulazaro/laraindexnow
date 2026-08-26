<?php

namespace EduLazaro\IndexNow;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;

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

    /** @var list<array<string, mixed>> Declared conditions, combined with AND. */
    protected array $conditions = [];

    protected Closure|string|null $url = null;

    protected Closure|string|array|null $affects = null;

    /** @var list<string> */
    protected array $ignoring = [];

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
     *     ->when('status', 'published')
     *     ->when(['status' => 'published', 'review' => 'correct'])
     *     ->when(fn (Post $post) => $post->published_at?->isPast())
     *
     * A map of attributes is an AND. For several possible values of one
     * attribute, use whenIn().
     *
     * @param string|Closure|array<string, mixed> $attribute
     * @param mixed $value
     * @return static
     */
    public function when(string|Closure|array $attribute, mixed $value = self::ANY): static
    {
        if ($attribute instanceof Closure) {
            $this->conditions[] = ['type' => 'predicate', 'callback' => $attribute];

            return $this;
        }

        return $this->add('holds', $attribute, $value);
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

        return route($url, $model);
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
        foreach ($this->conditions as $condition) {
            if ($condition['type'] === 'predicate' && ! ($condition['callback'])($model)) {
                return false;
            }

            if ($condition['type'] === 'holds' && ! $this->valueMatches($model->getAttribute($condition['attribute']), $condition['value'])) {
                return false;
            }
        }

        return $this->policy()?->when($model) ?? true;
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
            if (! in_array($condition['type'], ['holds', 'predicate'], true)) {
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

        return match ($condition['type']) {
            'predicate' => (bool) ($condition['callback'])($change->model),
            'holds' => $this->valueMatches($change->is($attribute), $value),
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
     * means any of them and ANY means no constraint at all.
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

        $actual = $actual instanceof \BackedEnum ? $actual->value : $actual;

        return $this->any($expected, function ($candidate) use ($actual) {
            return $actual === ($candidate instanceof \BackedEnum ? $candidate->value : $candidate);
        });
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
