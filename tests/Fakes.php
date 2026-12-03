<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Fetcher;
use Crel\Remote;

/** Answers from a URL => body map; a URL not in the map is a 404. */
final class FakeFetcher implements Fetcher
{
    /** @param array<string, string> $bodies */
    public function __construct(public array $bodies)
    {
    }

    public function get(string $url): ?string
    {
        return $this->bodies[$url] ?? null;
    }

    public function exists(string $url): bool
    {
        return isset($this->bodies[$url]);
    }

    public function download(string $url, string $file): void
    {
        file_put_contents($file, $this->bodies[$url] ?? throw new \RuntimeException("404 $url"));
    }
}

/** Answers from a repo URL => [ref => commit] map. */
final class FakeRemote implements Remote
{
    /** @param array<string, array<string, string>> $refs */
    public function __construct(public array $refs)
    {
    }

    public function refs(string $url, array $refs): array
    {
        return array_intersect_key($this->refs[$url] ?? [], array_flip($refs));
    }
}
