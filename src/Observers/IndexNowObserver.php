<?php

namespace EduLazaro\IndexNow\Observers;

use EduLazaro\IndexNow\Change;
use EduLazaro\IndexNow\IndexNowManager;
use EduLazaro\IndexNow\Registration;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Turns model writes into submissions.
 *
 * The question is never "is this indexable now" but "did its presence in the
 * index change". A post that leaves the index matters as much as one that
 * enters it: the URL now returns a 404 and the engines should be told to look.
 *
 * Only past tense events are observed. `saved` would fire alongside `created`
 * and `updated` and duplicate every submission, and `forceDeleted` arrives
 * after `deleted` has already fired for the same removal.
 */
class IndexNowObserver
{
    /**
     * A new record, which can only have entered the index.
     *
     * @param Model $model
     * @return void
     */
    public function created(Model $model): void
    {
        $this->process($model, Change::CREATED, before: false);
    }

    /**
     * An edit, where what it was has to be compared against what it is.
     *
     * @param Model $model
     * @return void
     */
    public function updated(Model $model): void
    {
        $this->process($model, Change::UPDATED);
    }

    /**
     * A removal, which can only have taken it out of the index.
     *
     * @param Model $model
     * @return void
     */
    public function deleted(Model $model): void
    {
        $this->process($model, Change::DELETED, after: false);
    }

    /**
     * A soft delete undone, which can only have put it back.
     *
     * @param Model $model
     * @return void
     */
    public function restored(Model $model): void
    {
        $this->process($model, Change::RESTORED, before: false);
    }

    /**
     * Work out whether this write changed the record's presence in the index, and submit whatever it affected.
     *
     * @param Model $model
     * @param string $event
     * @param bool|null $before
     * @param bool|null $after
     * @return void
     */
    protected function process(Model $model, string $event, ?bool $before = null, ?bool $after = null): void
    {
        $manager = app(IndexNowManager::class);

        if (! $manager->enabled() || $manager->paused()) {
            return;
        }

        $registration = $manager->registrationFor($model);

        if (! $registration) {
            return;
        }

        $original = $this->originalState($model);

        // A transition rule, when there is one, decides on its own: it can see
        // both states, so it knows things the indexable predicate cannot.
        $decision = $registration->decide(new Change($model, $original, $event));

        if ($decision === false) {
            return;
        }

        if ($decision === null) {
            $before ??= $original ? $registration->passes($original) : false;
            $after ??= $registration->passes($model);

            if (! $before && ! $after) {
                return;
            }

            if ($before && $after && ! $this->contentChanged($model, $registration)) {
                return;
            }
        }

        $urls = [];

        if ($current = $registration->urlFor($model)) {
            $urls[] = $current;
        }

        if ($original && $previous = $registration->urlFor($original)) {
            if ($previous !== ($current ?? null)) {
                $urls[] = $previous;
            }
        }

        foreach ($registration->affectedUrls($model) as $affected) {
            $urls[] = $affected;
        }

        $this->afterCommit($model, fn () => $manager->submit($urls));
    }

    /**
     * Hold the submission until the surrounding transaction commits, so a
     * rolled back write never reaches a search engine. Runs immediately when
     * there is no transaction open.
     *
     * @param Model $model
     * @param callable $callback
     * @return void
     */
    protected function afterCommit(Model $model, callable $callback): void
    {
        try {
            $model->getConnection()->afterCommit($callback);
        } catch (RuntimeException) {
            $callback();
        }
    }

    /**
     * A throwaway copy of the model as it was before this write, used to answer
     * whether it used to be indexable and what its URL used to be. Relations
     * are carried over so conditions that touch them do not blow up, but they
     * reflect the current state, not the previous one.
     *
     * @param Model $model
     * @return Model|null
     */
    protected function originalState(Model $model): ?Model
    {
        $original = $model->getRawOriginal();

        if (! is_array($original) || $original === []) {
            return null;
        }

        $clone = $model->newInstance([], true);

        $clone->setRawAttributes($original, true);
        $clone->setRelations($model->getRelations());

        return $clone;
    }

    /**
     * Whether this write touched anything that matters. A bumped counter is a
     * write, not a content change, and submitting for it wastes the crawl
     * budget the protocol is supposed to protect.
     *
     * @param Model $model
     * @param Registration $registration
     * @return bool
     */
    protected function contentChanged(Model $model, Registration $registration): bool
    {
        $changed = array_keys($model->getChanges());

        if ($changed === []) {
            return false;
        }

        $ignored = array_merge(
            (array) config('indexnow.ignored_attributes', []),
            $registration->ignoredAttributes(),
            array_filter([$model->getUpdatedAtColumn(), $model->getCreatedAtColumn()]),
        );

        return array_diff($changed, $ignored) !== [];
    }
}
