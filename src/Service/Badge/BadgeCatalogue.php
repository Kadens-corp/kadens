<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;

/**
 * Les deux catalogues de badges sur disque (#145), et où trouver leurs dessins.
 *
 * - `data/badges/` : les badges publics, dans le dépôt ;
 * - `var/badges/` : les secrets, hors du dépôt (il est public sur GitHub),
 *   déposés à la main en prod et **sauvegardés** avec les photos.
 *
 * Chaque dossier porte un `catalogue.json` et un sous-dossier `art/`. Un badge
 * du dossier secret est secret, quoi que dise sa ligne : on ne laisse pas un
 * oubli de drapeau faire fuiter un nom dans le HTML.
 *
 * @phpstan-type BadgeDefinition array{key: string, family: BadgeFamily, rule: BadgeRule, name: string, description: string, params: array<string, mixed>, tiers: list<float>|null, unit: string|null, unitScale: int, secret: bool, active: bool, position: int}
 */
final class BadgeCatalogue
{
    public function __construct(
        private readonly string $publicDir,
        private readonly string $secretDir,
    ) {
    }

    /**
     * Toutes les définitions lisibles, les publiques d'abord. Une clé présente
     * deux fois est une erreur : on refuse plutôt que de deviner laquelle gagne.
     *
     * @return list<BadgeDefinition>
     */
    public function definitions(): array
    {
        $all = [
            ...$this->read($this->publicDir, false),
            ...$this->read($this->secretDir, true),
        ];

        $seen = [];
        foreach ($all as $definition) {
            if (isset($seen[$definition['key']])) {
                throw new \InvalidArgumentException(sprintf('La clé de badge « %s » est déclarée deux fois.', $definition['key']));
            }
            $seen[$definition['key']] = true;
        }

        return $all;
    }

    /**
     * Pose une définition sur son badge, neuf ou déjà en base.
     *
     * @param BadgeDefinition $definition
     */
    public static function fill(Badge $badge, array $definition): Badge
    {
        return $badge
            ->setFamily($definition['family'])
            ->setRule($definition['rule'])
            ->setName($definition['name'])
            ->setDescription($definition['description'])
            ->setParams($definition['params'])
            ->setTiers($definition['tiers'])
            ->setUnit($definition['unit'])
            ->setUnitScale($definition['unitScale'])
            ->setSecret($definition['secret'])
            ->setActive($definition['active'])
            ->setPosition($definition['position']);
    }

    /** Le fichier du dessin d'un badge (d'un niveau pour un palier), null s'il manque. */
    public function artPath(Badge $badge, int $level = 1): ?string
    {
        $dir = ($badge->isSecret() ? $this->secretDir : $this->publicDir).'/art/';
        $candidates = $badge->isTiered()
            ? [$badge->getBadgeKey().'-'.$level.'.svg']
            : [$badge->getBadgeKey().'.svg'];

        foreach ($candidates as $file) {
            if (is_file($dir.$file)) {
                return $dir.$file;
            }
        }

        return null;
    }

    public function sealPath(): ?string
    {
        $path = $this->publicDir.'/art/_seal.svg';

        return is_file($path) ? $path : null;
    }

    /** @return list<BadgeDefinition> */
    private function read(string $dir, bool $secret): array
    {
        $file = $dir.'/catalogue.json';

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);

        if (!\is_array($data) || !\is_array($data['badges'] ?? null)) {
            throw new \InvalidArgumentException(sprintf('%s : une liste « badges » est attendue.', $file));
        }

        $definitions = [];
        foreach ($data['badges'] as $index => $raw) {
            if (!\is_array($raw)) {
                throw new \InvalidArgumentException(sprintf('%s : le badge n° %d n\'est pas un objet.', $file, $index));
            }
            $definitions[] = $this->definition($raw, $secret, sprintf('%s, badge n° %d', $file, $index));
        }

        return $definitions;
    }

    /**
     * @param array<mixed> $raw
     *
     * @return BadgeDefinition
     */
    private function definition(array $raw, bool $secret, string $where): array
    {
        $key = $raw['key'] ?? null;
        if (!\is_string($key) || 1 !== preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key)) {
            throw new \InvalidArgumentException(sprintf('%s : clé absente ou invalide (minuscules, chiffres et tirets).', $where));
        }

        $family = \is_string($raw['family'] ?? null) ? BadgeFamily::tryFrom($raw['family']) : null;
        $rule = \is_string($raw['rule'] ?? null) ? BadgeRule::tryFrom($raw['rule']) : null;
        if (null === $family || null === $rule) {
            throw new \InvalidArgumentException(sprintf('%s (%s) : famille ou type de règle inconnu.', $where, $key));
        }

        if ((BadgeFamily::TITLE === $family) !== (BadgeRule::TITLE === $rule)) {
            throw new \InvalidArgumentException(sprintf('%s (%s) : un titre, et lui seul, a la règle « title ».', $where, $key));
        }

        $tiers = null;
        if (isset($raw['tiers'])) {
            if (!\is_array($raw['tiers']) || [] === $raw['tiers']) {
                throw new \InvalidArgumentException(sprintf('%s (%s) : « tiers » doit être une liste de seuils.', $where, $key));
            }
            $tiers = array_values(array_map(static fn (mixed $t): float => is_numeric($t) ? (float) $t : throw new \InvalidArgumentException(sprintf('%s (%s) : seuil non numérique.', $where, $key)), $raw['tiers']));
            $sorted = $tiers;
            sort($sorted);
            if ($sorted !== $tiers) {
                throw new \InvalidArgumentException(sprintf('%s (%s) : les seuils doivent monter.', $where, $key));
            }
        }

        if (BadgeFamily::TIER === $family && null === $tiers) {
            throw new \InvalidArgumentException(sprintf('%s (%s) : un palier a des seuils.', $where, $key));
        }

        if (\in_array($rule, [BadgeRule::MEASURE, BadgeRule::PEAK], true) && null === $tiers) {
            throw new \InvalidArgumentException(sprintf('%s (%s) : une mesure a au moins un seuil.', $where, $key));
        }

        $params = $raw['params'] ?? [];
        if (!\is_array($params)) {
            throw new \InvalidArgumentException(sprintf('%s (%s) : « params » doit être un objet.', $where, $key));
        }

        return [
            'key' => $key,
            'family' => $family,
            'rule' => $rule,
            'name' => self::text($raw, 'name', $where),
            'description' => self::text($raw, 'description', $where),
            /** @var array<string, mixed> $params */
            'params' => $params,
            'tiers' => $tiers,
            'unit' => \is_string($raw['unit'] ?? null) ? $raw['unit'] : null,
            'unitScale' => \is_int($raw['unitScale'] ?? null) ? $raw['unitScale'] : 1,
            'secret' => $secret || true === ($raw['secret'] ?? false),
            'active' => false !== ($raw['active'] ?? true),
            'position' => \is_int($raw['position'] ?? null) ? $raw['position'] : 0,
        ];
    }

    /** @param array<mixed> $raw */
    private static function text(array $raw, string $field, string $where): string
    {
        $value = $raw[$field] ?? null;

        if (!\is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException(sprintf('%s : « %s » manque.', $where, $field));
        }

        return trim($value);
    }
}
