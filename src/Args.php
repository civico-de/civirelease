<?php

declare(strict_types=1);

namespace Crel;

/** Positional arguments plus --name value / --name=value options and --flag switches. */
final class Args
{
    /** @var list<string> */
    public array $positional = [];

    /** @var array<string, string|true> */
    private array $options = [];

    /**
     * @param list<string> $argv without the program name
     * @param list<string> $flags options that take no value
     * @param list<string> $valued options that take a value
     */
    public function __construct(array $argv, array $flags, array $valued)
    {
        for ($i = 0; $i < count($argv); $i++) {
            $a = $argv[$i];
            if (!str_starts_with($a, '--')) {
                $this->positional[] = $a;
                continue;
            }
            [$name, $value] = array_pad(explode('=', substr($a, 2), 2), 2, null);
            if (in_array($name, $flags, true) && $value === null) {
                $this->options[$name] = true;
            } elseif (in_array($name, $valued, true)) {
                $value ??= $argv[++$i] ?? throw new UsageError("--$name needs a value");
                $this->options[$name] = $value;
            } else {
                throw new UsageError("Unknown option --$name");
            }
        }
    }

    public function flag(string $name): bool
    {
        return ($this->options[$name] ?? false) === true;
    }

    public function value(string $name, ?string $default = null): ?string
    {
        $v = $this->options[$name] ?? $default;
        return $v === true ? $default : $v;
    }

    public function int(string $name, int $default): int
    {
        $v = $this->value($name);
        if ($v === null) {
            return $default;
        }
        if (!ctype_digit($v)) {
            throw new UsageError("--$name expects a number, got '$v'");
        }
        return (int) $v;
    }

    /** @return list<string> */
    public function need(int $count, string $usage): array
    {
        if (count($this->positional) !== $count) {
            throw new UsageError("usage: $usage");
        }
        return $this->positional;
    }
}
