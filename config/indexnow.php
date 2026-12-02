<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    |
    | When disabled nothing leaves the application: model events are still
    | observed but every submission is discarded. Useful to silence the
    | package globally without unregistering your models.
    |
    | This is the one setting that reads the environment, because it is an
    | operational kill switch rather than configuration: turning submissions
    | off during an incident should not need a deploy. Everything else below
    | describes how the application works and belongs in this file.
    |
    */

    'enabled' => env('INDEXNOW_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Environments
    |--------------------------------------------------------------------------
    |
    | Submissions only happen in these environments. This is the guard that
    | stops a local or staging machine from telling search engines to crawl
    | URLs that only resolve on your laptop.
    |
    */

    'environments' => ['production'],

    /*
    |--------------------------------------------------------------------------
    | Endpoint
    |--------------------------------------------------------------------------
    |
    | Submitting to the shared endpoint propagates to every participating
    | search engine, so there is no reason to target one of them directly.
    | Engine specific endpoints exist (bing.com/indexnow, yandex.com/indexnow)
    | but using them only narrows the reach of your submission.
    |
    */

    'endpoint' => 'https://api.indexnow.org/indexnow',

    'timeout' => 10,

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    |
    | http  talk to the endpoint
    | null  go through the whole pipeline and drop the request at the last step
    |
    | Pair `null` with the `log` setting below to watch what a staging machine
    | would have submitted without submitting it.
    |
    */

    'driver' => 'http',

    /*
    |--------------------------------------------------------------------------
    | Keys
    |--------------------------------------------------------------------------
    |
    | A key is 8 to 128 characters long and may only contain letters, numbers
    | and dashes. Generate one with `php artisan indexnow:key`.
    |
    | Map a key per host when you serve several domains from one application.
    | Hosts not listed here fall back to the single `key` below, which is what
    | most single domain applications will use.
    |
    | The key must be publicly readable at https://{host}/{key}.txt. The
    | package serves that file for you, see `serve_key_file` below.
    |
    | `indexnow:key` writes INDEXNOW_KEY to your .env when there is one, and
    | falls back to writing the value here when there is not. Either place
    | works. Worth knowing before you choose: unlike most keys this one is
    | public by design, since it is published as a text file, and it has to
    | match a file that lives in the repository. Keeping both in version
    | control means they cannot drift apart and a deploy needs nothing else;
    | keeping it in .env means a server that misses the variable serves a key
    | file that no longer matches, and nothing says so until a submission is
    | rejected.
    |
    */

    'keys' => [
        // 'example.com' => 'ecd5c0c8f2ad4b0e9a0d1f2c3b4a5968',
    ],

    'key' => env('INDEXNOW_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Key location
    |--------------------------------------------------------------------------
    |
    | Set this only if you host the key file somewhere other than the root of
    | the domain, for instance https://example.com/keys/abc.txt. Leave it null
    | and the default location is used.
    |
    */

    'key_location' => null,

    'serve_key_file' => true,

    /*
    |--------------------------------------------------------------------------
    | Allowed hosts
    |--------------------------------------------------------------------------
    |
    | URLs whose host is not in this list are never submitted. Leave it empty
    | and the list is derived from the keys above, or from `app.url` when no
    | per host key is configured.
    |
    */

    'hosts' => [],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | With the queue enabled, model events push URLs into a buffer and a single
    | delayed job sends them, so saving a hundred rows does not fire a hundred
    | HTTP requests. Disable it and every submission goes out inline, which is
    | rarely what you want outside of tests.
    |
    */

    'queue' => [
        'enabled' => true,
        'connection' => null,
        'queue' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Buffer
    |--------------------------------------------------------------------------
    |
    | `delay` is how long the buffer waits before it is flushed, in seconds.
    | A short delay is enough to collapse the burst of events produced by one
    | request or one command. `max_urls` caps how much the buffer may hold
    | before it flushes early. The protocol allows 10000 URLs per request.
    |
    */

    'buffer' => [
        'store' => null,
        'key' => 'indexnow:buffer',
        'delay' => 60,
        'max_urls' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Deduplication
    |--------------------------------------------------------------------------
    |
    | The same URL is not submitted twice within this window, in seconds. This
    | exists to absorb bursts: editing a post five times in ten minutes is one
    | submission, not five.
    |
    | Keep the window short. It is not a record of what is already indexed, and
    | a long window swallows legitimate edits: publish at 9:00 with a 24 hour
    | window and the correction you make at 15:00 never gets submitted.
    |
    */

    'dedupe' => [
        'enabled' => true,
        'ttl' => 3600,
        'prefix' => 'indexnow:sent:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Due
    |--------------------------------------------------------------------------
    |
    | indexnow:due announces what became public or changed without a write the
    | observers could see. It has no memory: on every run it looks back this
    | many hours, unless --hours says otherwise, and submits what it finds.
    |
    | Keep the window a little longer than the interval you schedule the
    | command at, so a late run leaves no gap. The default suits a daily run.
    | A run missed for longer than the window is never announced.
    |
    */

    'due' => [
        'hours' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sources
    |--------------------------------------------------------------------------
    |
    | Where indexnow:due finds pages besides the models you track with
    | publishesAt(), and the sources you register with IndexNow::source() or
    | IndexNow::sitemap().
    |
    | larablog  read the posts of every Larablog collection, when Larablog is
    |           installed. Does nothing when it is not.
    |
    */

    'sources' => [
        'larablog' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Ignored attributes
    |--------------------------------------------------------------------------
    |
    | Changes limited to these attributes do not count as a content change and
    | do not trigger a submission. The timestamp columns of each model are
    | added to this list automatically.
    |
    */

    'ignored_attributes' => [
        'remember_token',
        'views',
        'view_count',
        'last_seen_at',
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | null     discard the outcome of every submission
    | log      write it to the application log using the channel below
    | database store it in the indexnow_submissions table, which requires
    |          publishing the migration shipped with this package
    |
    */

    'log' => 'null',

    'log_channel' => null,

    'table' => 'indexnow_submissions',

];
