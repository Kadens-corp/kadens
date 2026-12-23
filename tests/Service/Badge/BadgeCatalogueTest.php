<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeFamily;
use App\Service\Badge\BadgeCatalogue;
use PHPUnit\Framework\TestCase;

final class BadgeCatalogueTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/kadens-badges-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/public', recursive: true);
        mkdir($this->dir.'/secret', recursive: true);
    }

    protected function tearDown(): void
    {
        foreach (['public', 'secret'] as $side) {
            @unlink($this->dir.'/'.$side.'/catalogue.json');
            @rmdir($this->dir.'/'.$side);
        }
        @rmdir($this->dir);
    }

    public function testTheRealPublicCatalogueIsValidAndHoldsNoSecret(): void
    {
        $catalogue = new BadgeCatalogue(\dirname(__DIR__, 3).'/data/badges', $this->dir.'/secret');

        $definitions = $catalogue->definitions();

        self::assertNotEmpty($definitions);
        foreach ($definitions as $definition) {
            self::assertFalse($definition['secret'], $definition['key'].' est secret : il n\'a rien à faire dans le dépôt.');
        }
    }

    public function testEveryPublicBadgeHasItsDrawingForEveryLevel(): void
    {
        $catalogue = new BadgeCatalogue(\dirname(__DIR__, 3).'/data/badges', $this->dir.'/secret');

        foreach ($catalogue->definitions() as $definition) {
            $badge = (new Badge($definition['key'], $definition['family'], $definition['rule'], $definition['name'], $definition['description']))->setTiers($definition['tiers']);
            $levels = $badge->isTiered() ? range(1, \count($definition['tiers'] ?? [])) : [1];
            foreach ($levels as $level) {
                self::assertNotNull($catalogue->artPath($badge, $level), sprintf('Dessin manquant : %s, niveau %d.', $definition['key'], $level));
            }
        }
    }

    public function testABadgeOfTheSecretFolderIsSecretWhateverItsLineSays(): void
    {
        $this->write('secret', [['key' => 'cache', 'family' => 'event', 'rule' => 'moment', 'name' => 'Caché', 'description' => 'Chut', 'secret' => false]]);

        $definitions = (new BadgeCatalogue($this->dir.'/public', $this->dir.'/secret'))->definitions();

        self::assertTrue($definitions[0]['secret']);
    }

    public function testAKeyDeclaredTwiceIsRefused(): void
    {
        $badge = ['key' => 'double', 'family' => 'event', 'rule' => 'moment', 'name' => 'Double', 'description' => 'Deux fois'];
        $this->write('public', [$badge]);
        $this->write('secret', [$badge]);

        $this->expectException(\InvalidArgumentException::class);

        (new BadgeCatalogue($this->dir.'/public', $this->dir.'/secret'))->definitions();
    }

    public function testATierWithoutThresholdsIsRefused(): void
    {
        $this->write('public', [['key' => 'palier', 'family' => BadgeFamily::TIER->value, 'rule' => 'measure', 'name' => 'Palier', 'description' => 'Sans seuils', 'params' => ['measure' => 'sessions']]]);

        $this->expectException(\InvalidArgumentException::class);

        (new BadgeCatalogue($this->dir.'/public', $this->dir.'/secret'))->definitions();
    }

    /** @param list<array<string, mixed>> $badges */
    private function write(string $side, array $badges): void
    {
        file_put_contents($this->dir.'/'.$side.'/catalogue.json', json_encode(['badges' => $badges]));
    }
}
