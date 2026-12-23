<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Entity\User;
use App\Enum\BodySide;
use App\Enum\KondencCard;
use App\Service\Badge\BadgeArtwork;
use App\Service\BodyPlates;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Les dessins qui ne se déduisent pas des chiffres d'une carte : les planches du
 * corps, la carte de France, les badges. Chacun n'est lu que si sa
 * carte est là, les planches et les badges pèsent leur poids.
 *
 * @phpstan-import-type Card from KondencCards
 * @phpstan-import-type BadgeFact from KondencFacts
 * @phpstan-import-type Drawing from KondencMap
 * @phpstan-import-type BodyPlate from BodyPlates
 */
final readonly class KondencVisuals
{
    /**
     * Neuf badges PUBLICS, un peu de chaque famille, montrés en silhouette sur la
     * carte qui les annonce. Jamais un secret : son dessin n'est pas dans le dépôt.
     */
    private const array TEASED_BADGES = [
        'assidu-4', 'noel', 'squatteur',
        'premier-pr', 'bornes-3', 'halloween',
        'popeye', 'marathon', 'tractions-4',
    ];

    public function __construct(
        private KondencMap $map,
        private BodyPlates $plates,
        private BadgeArtwork $artwork,
        #[Autowire('%kernel.project_dir%/data/badges/art')]
        private string $badgeArt,
    ) {
    }

    /**
     * @param list<Card> $cards
     *
     * @return array{plates: list<BodyPlate>, map: Drawing|null, badges: list<string>}
     */
    public function for(User $user, array $cards): array
    {
        $data = [];
        foreach ($cards as $card) {
            $data[$card['card']->value] = $card['data'];
        }

        $endurance = $data[KondencCard::ENDURANCE->value] ?? null;

        return [
            'plates' => isset($data[KondencCard::BODY->value]) ? [
                $this->plates->plate($user->getBodySilhouette(), BodySide::FRONT),
                $this->plates->plate($user->getBodySilhouette(), BodySide::BACK),
            ] : [],
            'map' => null !== ($endurance['route'] ?? null) ? $this->map->draw($endurance['route'], $endurance['sports']) : null,
            'badges' => match (true) {
                isset($data[KondencCard::BADGES->value]['launch']) => $this->teased(),
                isset($data[KondencCard::BADGES->value]) => $this->won($data[KondencCard::BADGES->value]['shown']),
                default => [],
            },
        ];
    }

    /**
     * Les vrais dessins, secrets compris : ils sont à qui les a trouvés.
     *
     * @param list<BadgeFact> $facts
     *
     * @return list<string>
     */
    private function won(array $facts): array
    {
        return array_values(array_filter(array_map(
            fn (array $fact): ?string => $this->artwork->svg($fact['badge'], $fact['level'], $fact['badge']->getName(), $fact['wonAt']),
            $facts,
        )));
    }

    /** @return list<string> */
    private function teased(): array
    {
        $drawings = [];
        foreach (self::TEASED_BADGES as $i => $key) {
            $svg = trim((string) file_get_contents($this->badgeArt.'/'.$key.'.svg'));
            // Une silhouette n'a ni date frappée ni niveau.
            $drawings[] = BadgeArtwork::prefixIds(strtr($svg, ['{{date}}' => '', '{{level}}' => '']), 'kc'.$i.'-');
        }

        return $drawings;
    }
}
