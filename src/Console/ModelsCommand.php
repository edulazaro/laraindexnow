<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Console\Command;

/**
 * Tracked models live in a service provider rather than on the models
 * themselves, so this is how you see what is being watched.
 */
class ModelsCommand extends Command
{
    protected $signature = 'indexnow:models';

    protected $description = 'List the models tracked by IndexNow';

    /**
     * List the models being tracked.
     *
     * @param IndexNowManager $manager
     * @return int
     */
    public function handle(IndexNowManager $manager): int
    {
        $registrations = $manager->registrations();

        if ($registrations === []) {
            $this->warn('No models are tracked.');
            $this->newLine();
            $this->line('  Register them in a service provider:');
            $this->newLine();
            $this->line('      IndexNow::track(Post::class)');
            $this->line("          ->url(fn (Post \$post) => route('blog.show', \$post->slug))");
            $this->line("          ->when(fn (Post \$post) => \$post->status === 'published');");
            $this->newLine();

            return self::SUCCESS;
        }

        $this->table(
            ['Model', 'Configured by'],
            array_map(
                static fn ($registration) => [$registration->model, $registration->describe()],
                array_values($registrations),
            ),
        );

        $this->line('  Remember that Eloquent events do not fire for query builder writes:');
        $this->line('  a mass update or delete is invisible here. Use indexnow:sync for those.');
        $this->newLine();

        return self::SUCCESS;
    }
}
