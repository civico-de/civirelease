<?php

declare(strict_types=1);

namespace Crel;

/** Read-only access to published release data over HTTP. */
interface Fetcher
{
    /** The body, or null when the server answers 404. Any other failure throws. */
    public function get(string $url): ?string;

    /** Whether a HEAD request answers 2xx after redirects. */
    public function exists(string $url): bool;

    /** Streams the body to a file; throws unless the server answers 2xx. */
    public function download(string $url, string $file): void;
}
