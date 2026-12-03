<?php

declare(strict_types=1);

namespace Crel;

final class Http implements Fetcher
{
    private const USER_AGENT = 'crel (CiviCRM release tooling)';

    /** @param list<string> $headers sent with every request, e.g. a GitLab token */
    public function __construct(private readonly array $headers = [])
    {
    }

    public function get(string $url): ?string
    {
        [$status, $body] = $this->request('GET', $url);
        return self::found($status, "GET $url") ? $body : null;
    }

    public function exists(string $url): bool
    {
        [$status] = $this->request('HEAD', $url);
        return self::found($status, "HEAD $url");
    }

    /** Only 2xx and 404/410 are answers; any other status means the check could not be made. */
    public static function found(int $status, string $what): bool
    {
        return match (true) {
            $status >= 200 && $status < 300 => true,
            $status === 404 || $status === 410 => false,
            default => throw new Failure("$what answered HTTP $status; cannot tell whether it exists"),
        };
    }

    public function download(string $url, string $file): void
    {
        $in = @fopen($url, 'rb', false, $this->context('GET'));
        if ($in === false) {
            throw new Failure("Cannot download $url");
        }
        $out = fopen($file . '.partial', 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        rename($file . '.partial', $file);
    }

    /** @return array{int, string} */
    private function request(string $method, string $url): array
    {
        $body = @file_get_contents($url, false, $this->context($method));
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        $status = 0;
        foreach ($headers as $h) {
            // After redirects the last status line wins.
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status === 0) {
            throw new Failure("$method $url: no response");
        }
        return [$status, $body === false ? '' : $body];
    }

    /** @return resource */
    private function context(string $method)
    {
        return stream_context_create(['http' => [
            'method' => $method,
            'header' => ['User-Agent: ' . self::USER_AGENT, ...$this->headers],
            'ignore_errors' => true,
            'follow_location' => 1,
            'timeout' => 60,
        ]]);
    }
}
