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
