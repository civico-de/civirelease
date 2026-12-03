<?php

declare(strict_types=1);

namespace Crel;

final readonly class Check
{
    public const OK = 'ok';
    public const FAIL = 'FAIL';
    public const INFO = 'info';

    public function __construct(
        public string $level,
        public string $name,
        public string $detail,
    ) {
    }
}
