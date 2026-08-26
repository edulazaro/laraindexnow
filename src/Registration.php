<?php

namespace EduLazaro\IndexNow;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * How one model maps onto URLs. Built fluently from the registrar, or backed
 * by a Policy class.
 */
class Registration
{
    protected ?Closure $url = null;

    protected ?Closure $when = null;

    protected ?Closure $affects = null;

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
     * Define how the URL of a record is built.
     *
     * @param Closure(Model): ?string $resolver
     * @return static
     */
    public function url(Closure $resolver): static
    {
        $this->url = $resolver;

        return $this;
    }

    /**
     * Define when a record belongs in a search index.
     *
     * @param Closure(Model): bool $condition
     * @return static
     */
    public function when(Closure $condition): static
    {
        $this->when = $condition;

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
     * Define other URLs this record's writes leave out of date.
     *
     * @param Closure(Model): list<string> $resolver
     * @return static
     */
    public function affects(Closure $resolver): static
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
            return ($this->url)($model);
        }

        if ($policy = $this->policy()) {
            return $policy->url($model);
        }

        throw new LogicException(
            "No IndexNow URL resolver defined for [{$this->model}]. Call url() on the registration or pass a policy class to track()."
        );
    }

    /**
     * Whether the given state of the model belongs in a search index.
     *
     * @param Model $model
     * @return bool
     */
    public function passes(Model $model): bool
    {
        if ($this->when) {
            return (bool) ($this->when)($model);
        }

        if ($policy = $this->policy()) {
            return $policy->when($model);
        }

        return true;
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
            $this->affects !== null => ($this->affects)($model),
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
        if ($this->policy) {
            return $this->policy;
        }

        $parts = array_filter([
            $this->url ? 'url' : null,
            $this->when ? 'when' : null,
            $this->ignoring !== [] ? 'ignoring' : null,
            $this->affects ? 'affects' : null,
        ]);

        return $parts === [] ? 'closures (none defined)' : 'closures: ' . implode(', ', $parts);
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
