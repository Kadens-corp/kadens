<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiToken;
use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\User;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Le contrat mobile des badges (#145) : la réponse du `PUT` porte ce que la
 * séance vient de faire gagner, une fois, et jamais un secret encore caché.
 */
final class ApiScheduleBadgesTest extends WebTestCase
{
    use PurgesDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private string $token;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);

        $this->user = (new User())->setEmail('mobile@example.com')->setPassword('x');
        $this->token = ApiToken::generateSecret();
        $this->em->persist($this->user);
        $this->em->persist(new ApiToken($this->user, 'Pixel de test', $this->token));
        $this->em->persist((new Badge('assidu', BadgeFamily::TIER, BadgeRule::MEASURE, 'Assidu', 'Séances'))
            ->setParams(['measure' => 'sessions'])->setTiers([1, 2])->setUnit('séances'));
        $this->em->persist((new Badge('cache', BadgeFamily::EVENT, BadgeRule::MOMENT, 'Caché', 'Chut'))
            ->setParams(['date' => '02-29'])->setSecret(true));
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->purgeDatabase(static::getContainer()->get('doctrine.orm.entity_manager'));

        parent::tearDown();
    }

    public function testTheResponseCarriesTheBadgesTheSessionJustWonAndOnlyOnce(): void
    {
        $uuid = Uuid::v7();

        $first = $this->put($uuid);

        self::assertCount(1, $first['badges']);
        self::assertSame('assidu', $first['badges'][0]['key']);
        self::assertSame(1, $first['badges'][0]['level']);
        self::assertSame(2, $first['badges'][0]['next']['level']);
        self::assertArrayHasKey('svg', $first['badges'][0]);

        $again = $this->put($uuid);

        self::assertSame([], $again['badges'], 'Rejouer le même PUT ne refait rien gagner.');

        $award = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(BadgeAward::class)->findOneBy([]);
        self::assertNotNull($award?->getCelebratedAt(), 'Remis au mobile = célébré : le web ne le rejouera pas.');
    }

    public function testALockedSecretNeverLeavesTheServer(): void
    {
        $this->put(Uuid::v7());

        $body = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString('Caché', $body);
        self::assertStringNotContainsString('cache', $body);
    }

    public function testTheShelfIsServedWithAnEtagAndAnsweredNotModifiedWhenNothingChanged(): void
    {
        $this->put(Uuid::v7());

        $this->client->request('GET', '/api/badges', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseIsSuccessful();
        $etag = (string) $this->client->getResponse()->getEtag();
        $shelf = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('assidu', $shelf['earned'][0]['key']);
        self::assertSame(1, $shelf['secretsLeft'], 'Le secret se compte...');
        self::assertStringNotContainsString('Caché', (string) $this->client->getResponse()->getContent(), '... mais ne se nomme pas.');

        $this->client->request('GET', '/api/badges', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
    }

    /** @return array<string, mixed> */
    private function put(Uuid $uuid): array
    {
        $this->client->request('PUT', '/api/schedule/'.$uuid, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'date' => '2026-05-04',
            'status' => 'done',
            'startedAt' => '2026-05-04T16:00:00Z',
            'endedAt' => '2026-05-04T16:45:00Z',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
