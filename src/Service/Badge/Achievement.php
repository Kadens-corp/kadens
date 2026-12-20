<?php

declare(strict_types=1);

namespace App\Service\Badge;

/** Un niveau de badge mérité, daté et prouvé, tel qu'une règle le rend (#145). */
final readonly class Achievement
{
    /** @param list<string> $proof */
    public function __construct(
        public int $level,
        public \DateTimeImmutable $at,
        public array $proof,
    ) {
    }
}
