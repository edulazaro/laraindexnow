<?php

namespace EduLazaro\IndexNow\Tests\Unit;

use EduLazaro\IndexNow\KeyRepository;
use PHPUnit\Framework\TestCase;

class KeyRepositoryTest extends TestCase
{
    public function test_it_resolves_a_key_per_host(): void
    {
        $keys = new KeyRepository(
            keys: ['example.com' => 'one', 'Example.ORG' => 'two'],
            appUrl: 'https://example.com',
        );

        $this->assertSame('one', $keys->forHost('example.com'));
        $this->assertSame('two', $keys->forHost('example.org'));
        $this->assertNull($keys->forHost('unknown.test'));
    }

    public function test_the_application_host_keeps_its_scheme_and_port(): void
    {
        $keys = new KeyRepository(fallback: 'abc123def456', appUrl: 'http://localhost:8000');

        $this->assertSame('http://localhost:8000', $keys->baseUrlFor('localhost'));
        $this->assertSame('http://localhost:8000/abc123def456.txt', $keys->locationFor('localhost'));
        $this->assertSame('https://other.test/abc123def456.txt', $keys->locationFor('other.test'));
    }

    public function test_it_falls_back_to_the_single_key(): void
    {
        $keys = new KeyRepository(fallback: 'shared', appUrl: 'https://example.com');

        $this->assertSame('shared', $keys->forHost('anything.test'));
    }

    public function test_allowed_hosts_come_from_the_keys_then_the_app_url(): void
    {
        $withKeys = new KeyRepository(keys: ['a.test' => 'x', 'b.test' => 'y'], appUrl: 'https://c.test');
        $this->assertSame(['a.test', 'b.test'], $withKeys->allowedHosts());

        $withoutKeys = new KeyRepository(fallback: 'x', appUrl: 'https://c.test');
        $this->assertSame(['c.test'], $withoutKeys->allowedHosts());

        $explicit = new KeyRepository(keys: ['a.test' => 'x'], hosts: ['d.test'], appUrl: 'https://c.test');
        $this->assertSame(['d.test'], $explicit->allowedHosts());
    }

    public function test_it_builds_the_key_file_location(): void
    {
        $keys = new KeyRepository(keys: ['example.com' => 'abc123def456'], appUrl: 'https://example.com');

        $this->assertSame('https://example.com/abc123def456.txt', $keys->locationFor('example.com'));
        $this->assertNull($keys->locationFor('unknown.test'));
    }

    public function test_an_explicit_location_wins(): void
    {
        $keys = new KeyRepository(
            keys: ['example.com' => 'abc123def456'],
            keyLocation: 'https://example.com/keys/abc123def456.txt',
            appUrl: 'https://example.com',
        );

        $this->assertSame('https://example.com/keys/abc123def456.txt', $keys->locationFor('example.com'));
    }

    public function test_it_validates_key_shape(): void
    {
        $this->assertTrue(KeyRepository::isValid('abcd1234'));
        $this->assertTrue(KeyRepository::isValid(str_repeat('a', 128)));
        $this->assertFalse(KeyRepository::isValid('short'));
        $this->assertFalse(KeyRepository::isValid(str_repeat('a', 129)));
        $this->assertFalse(KeyRepository::isValid('has spaces'));
        $this->assertFalse(KeyRepository::isValid('has_underscore'));
    }

    public function test_generated_keys_are_valid(): void
    {
        $this->assertTrue(KeyRepository::isValid(KeyRepository::generate()));
        $this->assertSame(8, strlen(KeyRepository::generate(8)));
    }
}
