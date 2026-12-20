<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

/**
 * Lecture typée des paramètres d'un badge (`Badge.params`). Un paramètre mal
 * typé se lit comme absent : une coquille dans le catalogue ne fait gagner
 * aucun badge, elle ne fait pas tomber l'évaluation de tous les autres.
 */
final readonly class Params
{
    /** @param array<string, mixed> $params */
    public function __construct(private array $params)
    {
    }

    public function string(string $key): ?string
    {
        $value = $this->params[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }

    public function int(string $key): ?int
    {
        $value = $this->params[$key] ?? null;

        return \is_int($value) ? $value : null;
    }

    public function float(string $key): ?float
    {
        $value = $this->params[$key] ?? null;

        return \is_int($value) || \is_float($value) ? (float) $value : null;
    }

    public function bool(string $key): bool
    {
        return true === ($this->params[$key] ?? false);
    }

    /** @return list<string> */
    public function strings(string $key): array
    {
        $value = $this->params[$key] ?? [];

        return \is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /** @return list<list<string>> */
    public function groups(string $key): array
    {
        $value = $this->params[$key] ?? [];

        if (!\is_array($value)) {
            return [];
        }

        $groups = [];
        foreach ($value as $group) {
            if (\is_array($group)) {
                $groups[] = array_values(array_filter($group, 'is_string'));
            }
        }

        return $groups;
    }
}
