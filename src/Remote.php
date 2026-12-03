<?php

declare(strict_types=1);

namespace Crel;

/** Read-only view of refs in a git remote. */
interface Remote
{
    /**
     * @param list<string> $refs Full ref names, e.g. refs/tags/6.20.4
     * @return array<string, string> ref => commit; an annotated tag maps to its peeled commit
     */
    public function refs(string $url, array $refs): array;
}
