<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;

/**
 * Le dessin SVG d'un badge, prêt à poser en ligne dans une page (#145).
 *
 * En ligne et pas en `<img>` : les dessins lisent les polices de l'app par
 * `var(--font-*)`, qu'une image isolée ne voit pas. Corollaire : leurs `id`
 * (dégradés, masques, filtres) sont préfixés à chaque pose, sinon deux fois le
 * même badge sur une page partageraient un `clipPath` et le second
 * dessinerait avec celui du premier.
 *
 * Ce service ne décide pas qui a le droit de voir un dessin : le dessin d'un
 * secret ne doit être demandé que pour un badge débloqué (`BadgeShelf`).
 */
final class BadgeArtwork
{
    /** @var array<string, string|null> */
    private array $cache = [];

    private int $counter = 0;

    public function __construct(private readonly BadgeCatalogue $catalogue)
    {
    }

    /**
     * Le SVG, ses `id` rendus uniques, ou null si le fichier manque.
     *
     * @param string|null $label le nom lu par un lecteur d'écran, à la place de celui du fichier
     */
    public function svg(Badge $badge, int $level = 1, ?string $label = null, ?\DateTimeImmutable $awardedAt = null): ?string
    {
        $raw = $this->raw($badge, $level, $awardedAt);

        if (null === $raw) {
            return null;
        }

        $prefix = 'b'.(++$this->counter).'-';
        $svg = self::prefixIds($raw, $prefix);

        if (null !== $label) {
            $svg = (string) preg_replace('/\saria-label="[^"]*"/', '', $svg, 1);
            $svg = (string) preg_replace('/^<svg\b/', '<svg aria-label="'.htmlspecialchars($label, \ENT_QUOTES).'"', $svg, 1);
        }

        return $svg;
    }

    /**
     * Le SVG du fichier, ses deux champs remplis : `{{date}}`, la date du gain
     * frappée sur un tampon d'exploit (vide tant qu'il n'est pas gagné), et
     * `{{level}}`, le chiffre d'un badge qui compte (les années sur Kadens).
     */
    public function raw(Badge $badge, int $level = 1, ?\DateTimeImmutable $awardedAt = null): ?string
    {
        $cacheKey = $badge->getBadgeKey().'#'.$level;

        if (!\array_key_exists($cacheKey, $this->cache)) {
            $path = $this->catalogue->artPath($badge, $level);
            $this->cache[$cacheKey] = null === $path ? null : trim((string) file_get_contents($path));
        }

        $svg = $this->cache[$cacheKey];

        return null === $svg ? null : strtr($svg, [
            '{{date}}' => null === $awardedAt ? '' : $awardedAt->setTimezone(new \DateTimeZone(BadgeClock::TIMEZONE))->format('d · m · Y'),
            '{{level}}' => (string) $level,
        ]);
    }

    /**
     * Le cachet de cire « ? » d'un secret pas encore trouvé. Générique, il ne
     * dit rien du badge qu'il cache : il est dans le dépôt public.
     */
    public function seal(): ?string
    {
        $path = $this->catalogue->sealPath();

        if (null === $path) {
            return null;
        }

        $this->cache['_seal'] ??= trim((string) file_get_contents($path));

        return self::prefixIds((string) $this->cache['_seal'], 'b'.(++$this->counter).'-');
    }

    /**
     * Ce que l'écran de déblocage montre **avant** le badge : la médaille du
     * niveau d'avant, qui se retourne dans le nouveau métal, ou le cachet d'un
     * secret, qui se fend. Null : le badge arrive seul.
     *
     * @return array{kind: 'upgrade'|'seal', svg: string}|null
     */
    public function before(Badge $badge, int $level): ?array
    {
        if ($badge->isTiered() && $level > 1) {
            $previous = $this->svg($badge, $level - 1);

            return null === $previous ? null : ['kind' => 'upgrade', 'svg' => $previous];
        }

        $seal = $badge->isSecret() ? $this->seal() : null;

        return null === $seal ? null : ['kind' => 'seal', 'svg' => $seal];
    }

    public static function prefixIds(string $svg, string $prefix): string
    {
        preg_match_all('/\sid="([^"]+)"/', $svg, $matches);
        $ids = array_unique($matches[1]);

        if ([] === $ids) {
            return $svg;
        }

        // Les plus longs d'abord : « n1g » ne doit pas être touché en remplaçant « n1 ».
        usort($ids, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $quoted = array_map(static fn (string $id): string => preg_quote($id, '/'), $ids);
        $pattern = '/(\sid="|url\(#|href="#)('.implode('|', $quoted).')(?=["\)])/';

        return (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1].$prefix.$m[2], $svg);
    }
}
