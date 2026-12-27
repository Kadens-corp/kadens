<?php

declare(strict_types=1);

namespace App\Service\Planning;

/**
 * L'empreinte de ce que quelqu'un a écrit dans un plan ou une séance.
 *
 * Un document reçu et le même document relu donnent la même empreinte : les
 * valeurs par défaut, absentes de l'un et présentes dans l'autre, n'y comptent
 * pas. C'est ce qui reconnaît un envoi rejoué après une réponse perdue.
 */
final class Revision
{
    /** Ni le calendrier, ni la provenance : on ne les écrit pas en éditant. */
    private const array IGNORED = ['server', 'calendar', 'changed', 'lineage', 'athlete'];

    private const array DEFAULTS = ['type' => ['sets_reps', 'normal'], 'role' => ['main'], 'rounds' => [1.0]];

    /**
     * @param array<string, mixed>|object $document un tableau, ou un objet d'entrée
     */
    public static function of(array|object $document): string
    {
        $plain = json_decode(json_encode($document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        return sha1(json_encode(self::normalize($plain), \JSON_THROW_ON_ERROR));
    }

    private static function normalize(mixed $value): mixed
    {
        if (\is_int($value)) {
            return (float) $value;
        }
        if (\is_string($value)) {
            return trim($value);
        }
        if (!\is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }

        $kept = [];
        foreach ($value as $key => $entry) {
            if (\in_array($key, self::IGNORED, true)) {
                continue;
            }
            // Un bloc et une ligne n'ont pas d'identité côté site.
            if ('id' === $key && (isset($value['exercise']) || isset($value['exercises']) || isset($value['rounds']))) {
                continue;
            }
            $entry = self::normalize($entry);
            if ('days' === $key && \is_array($entry) && [] === array_filter($entry)) {
                continue;
            }
            if (null === $entry || '' === $entry || [] === $entry || false === $entry || \in_array($entry, self::DEFAULTS[$key] ?? [], true)) {
                continue;
            }
            $kept[$key] = $entry;
        }
        ksort($kept);

        return $kept;
    }
}
