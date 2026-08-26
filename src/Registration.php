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
     * @param class-string<Model> $model
     * @param class-string<Policy>|null $policy
     */
    public function __construct(
        public readonly string $model,
        protected ?string $policy = null,
    ) {
    }

    /**
     * @param Closure(Model): ?string $resolver
     */
    public function url(Closure $resolver): static
    {
        $this->url = $resolver;

        return $this;
    }

    /**
     * @param Closure(Model): bool $condition
     */
    public function when(Closure $condition): static
    {
        $this->when = $condition;

        return $this;
    }

    /**
     * @param list<string> $attributes
     */
    public function ignoring(array $attributes): static
    {
        $this->ignoring = array_values($attributes);

        return $this;
    }

    /**
     * @param Closure(Model): list<string> $resolver
     */
    public function affects(Closure $resolver): static
    {
        $this->affects = $resolver;

        return $this;
    }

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
     * @return list<string>
     */
    public function ignoredAttributes(): array
    {
        if ($this->ignoring !== []) {
            return $this->ignoring;
        }

        return $this->policy()?->ignoring() ?? [];
    }

    public function policyClass(): ?string
    {
        return $this->policy;
    }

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

    protected function policy(): ?Policy
    {
        if (! $this->policy) {
            return null;
        }

        return $this->resolvedPolicy ??= app($this->policy);
    }
}
