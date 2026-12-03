<?php

declare(strict_types=1);

namespace Crel;

/** A CiviCRM release number X.Y.Z; X.Y names its branch. */
final readonly class Version
{
    private function __construct(
        public int $major,
        public int $minor,
        public int $patch,
    ) {
    }

    public static function parse(string $v): self
    {
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $v, $m)) {
            throw new UsageError("'$v' is not a release number like 6.20.4");
        }
        return new self((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    public function branch(): string
    {
        return "{$this->major}.{$this->minor}";
    }

    public function __toString(): string
    {
        return "{$this->major}.{$this->minor}.{$this->patch}";
    }

    /** The release before this one on the same branch, or null for X.Y.0. */
    public function previousPatch(): ?self
    {
        return $this->patch === 0 ? null : new self($this->major, $this->minor, $this->patch - 1);
    }
}
