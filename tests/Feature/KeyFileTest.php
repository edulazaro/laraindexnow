<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\KeyRepository;
use EduLazaro\IndexNow\Tests\TestCase;

class KeyFileTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (glob(public_path('*.txt')) ?: [] as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    protected function keyFiles(): array
    {
        return array_map('basename', glob(public_path('*.txt')) ?: []);
    }

    public function test_it_writes_the_key_into_the_published_config(): void
    {
        $path = config_path('indexnow.php');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, "<?php\n\nreturn [\n    'key' => env('INDEXNOW_KEY'),\n\n    'buffer' => [\n        'key' => 'indexnow:buffer',\n    ],\n];\n");

        $this->artisan('indexnow:key')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->expectsOutputToContain('written to config/indexnow.php')
            ->assertSuccessful();

        $written = file_get_contents($path);

        // The buffer cache entry uses the same 'key' => spelling further down
        // and must come out untouched.
        $this->assertStringContainsString("'key' => 'indexnow:buffer'", $written);
        $this->assertStringNotContainsString("env('INDEXNOW_KEY')", $written);

        preg_match("/'key' => '([^']+)',\n/", $written, $m);
        $this->assertTrue(KeyRepository::isValid($m[1]));

        @unlink($path);
    }

    public function test_it_leaves_the_config_alone_when_it_is_not_published(): void
    {
        @unlink(config_path('indexnow.php'));

        $this->artisan('indexnow:key')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->expectsOutputToContain('vendor:publish --tag=indexnow-config')
            ->assertSuccessful();
    }

    public function test_it_writes_the_key_to_the_env_when_there_is_one(): void
    {
        $env = $this->app->environmentFilePath();
        file_put_contents($env, "APP_ENV=testing\nINDEXNOW_KEY=old-one\nAPP_DEBUG=true\n");

        $this->artisan('indexnow:key')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->expectsOutputToContain('written to your .env')
            ->assertSuccessful();

        $written = file_get_contents($env);

        preg_match('/^INDEXNOW_KEY=(.+)$/m', $written, $m);
        $this->assertTrue(KeyRepository::isValid(trim($m[1])));
        $this->assertStringNotContainsString('INDEXNOW_KEY=old-one', $written);

        // The rest of the file has to come out as it went in.
        $this->assertStringContainsString('APP_ENV=testing', $written);
        $this->assertStringContainsString('APP_DEBUG=true', $written);

        @unlink($env);
    }

    public function test_it_appends_the_key_when_the_env_has_no_line_for_it(): void
    {
        $env = $this->app->environmentFilePath();
        file_put_contents($env, "APP_ENV=testing\n");

        $this->artisan('indexnow:key')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->assertSuccessful();

        $this->assertMatchesRegularExpression('/^INDEXNOW_KEY=.+$/m', file_get_contents($env));

        @unlink($env);
    }

    public function test_without_a_terminal_it_keeps_the_configured_key_and_writes_its_file(): void
    {
        $this->artisan('indexnow:key', ['--file' => true, '--no-interaction' => true])
            ->expectsOutputToContain('There is no terminal to confirm a new one, so the configured key stays.')
            ->doesntExpectOutputToContain('Key generated')
            ->assertSuccessful();

        $this->assertSame(['testkey0123456789abcdef.txt'], $this->keyFiles());
        $this->assertSame('testkey0123456789abcdef', file_get_contents(public_path('testkey0123456789abcdef.txt')));
    }

    public function test_keeping_the_key_says_how_to_write_its_file(): void
    {
        $this->artisan('indexnow:key', ['--no-interaction' => true])
            ->expectsOutputToContain('to write the configured key to public/.')
            ->assertSuccessful();

        $this->assertSame([], $this->keyFiles());
    }

    public function test_it_writes_nothing_without_the_option(): void
    {
        $this->artisan('indexnow:key')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->assertSuccessful();

        $this->assertSame([], $this->keyFiles());
    }

    public function test_it_writes_the_key_file(): void
    {
        $this->artisan('indexnow:key --file')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->assertSuccessful();

        $files = $this->keyFiles();
        $this->assertCount(1, $files);

        $key = basename($files[0], '.txt');
        $this->assertTrue(KeyRepository::isValid($key));

        // The file holds the key and nothing else, which is what the protocol
        // asks for and what a search engine compares against.
        $this->assertSame($key, file_get_contents(public_path($files[0])));
    }

    public function test_it_warns_about_a_key_file_left_from_a_previous_key(): void
    {
        $old = KeyRepository::generate();
        file_put_contents(public_path($old . '.txt'), $old);

        $this->artisan('indexnow:key --file')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->expectsOutputToContain('There is already a key file at public/' . $old . '.txt')
            ->assertSuccessful();
    }

    public function test_it_leaves_other_text_files_alone(): void
    {
        // Real files a site keeps at the root: the name of one of them even
        // passes the key format, so only the contents tell them apart.
        file_put_contents(public_path('robots.txt'), "User-agent: *\n");
        file_put_contents(public_path('BingSiteAuth.txt'), '<?xml version="1.0"?>');

        $this->artisan('indexnow:key --file')
            ->expectsConfirmation('Generate a new one anyway?', 'yes')
            ->doesntExpectOutputToContain('There is already a key file')
            ->assertSuccessful();

        $this->assertFileExists(public_path('robots.txt'));
        $this->assertFileExists(public_path('BingSiteAuth.txt'));
    }
}
