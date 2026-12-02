<?php

namespace EduLazaro\IndexNow\Sources;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Page;
use EduLazaro\IndexNow\Registration;
use Illuminate\Database\Eloquent\Model;

/**
 * The records of a tracked model whose publish or change date fell inside the
 * window. This is what a registration declaring publishesAt() contributes.
 *
 * It does not decide what is indexable or where it lives: the registration's
 * own when() conditions and url() do, the same ones the observer and
 * indexnow:sync use, so there is no second copy of the rules to drift.
 */
class ModelSource implements Source
{
    /**
     * Create the source for one registration.
     *
     * @param Registration $registration
     * @return void
     */
    public function __construct(protected Registration $registration)
    {
    }

    /**
     * The pages whose publish or change date lies between the given moment and
     * now.
     *
     * The window is a query, so the table is not walked. Dates in the future
     * are excluded by the upper bound: a scheduled record is not public yet.
     *
     * Each page carries the later of the two dates that fall inside the window.
     * A record published a month ago and edited yesterday is announced as
     * changed yesterday, and the month old date is ignored.
     *
     * The URLs the registration says are left out of date by the record
     * (affects()) are returned with the same date, as the observer would
     * submit them.
     *
     * @param CarbonImmutable $since
     * @return iterable<Page>
     */
    public function changedSince(CarbonImmutable $since): iterable
    {
        $until = CarbonImmutable::now();
        $columns = array_values(array_filter([
            $this->registration->publishColumn(),
            $this->registration->changeColumn(),
        ]));

        // Dates are stored in the application's timezone, and a Carbon bound
        // into a query is formatted in its own.
        $timezone = config('app.timezone');
        $from = $since->setTimezone($timezone);
        $to = $until->setTimezone($timezone);

        $query = $this->registration->model::query()->where(function ($query) use ($columns, $from, $to) {
            foreach ($columns as $column) {
                $query->orWhere(fn ($within) => $within->where($column, '>=', $from)->where($column, '<=', $to));
            }
        });

        foreach ($query->lazyById(500) as $model) {
            $changedAt = $this->changedAt($model, $columns, $since, $until);

            if ($changedAt === null || ! $this->registration->passes($model)) {
                continue;
            }

            $urls = array_merge(
                array_filter([$this->registration->urlFor($model)]),
                $this->registration->affectedUrls($model),
            );

            foreach (array_unique($urls) as $url) {
                yield new Page($url, $changedAt);
            }
        }
    }

    /**
     * The latest of the record's dates that lies inside the window.
     *
     * @param Model $model
     * @param list<string> $columns
     * @param CarbonImmutable $since
     * @param CarbonImmutable $until
     * @return CarbonImmutable|null
     */
    protected function changedAt(Model $model, array $columns, CarbonImmutable $since, CarbonImmutable $until): ?CarbonImmutable
    {
        $latest = null;

        foreach ($columns as $column) {
            $date = $this->date($model->getAttribute($column));

            if ($date === null || $date < $since || $date > $until) {
                continue;
            }

            if ($latest === null || $date > $latest) {
                $latest = $date;
            }
        }

        return $latest;
    }

    /**
     * An attribute as a date, whether or not the model casts it.
     *
     * @param mixed $value
     * @return CarbonImmutable|null
     */
    protected function date(mixed $value): ?CarbonImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value),
            is_int($value) => CarbonImmutable::createFromTimestamp($value),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value, config('app.timezone')),
            default => null,
        };
    }
}
