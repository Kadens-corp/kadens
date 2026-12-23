<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La politique de confidentialité : le Connect IQ Store pointe dessus, elle doit
 * s'ouvrir sans compte et donner une vraie adresse où écrire.
 */
final class PrivacyPageTest extends WebTestCase
{
    public function testItOpensWithoutASessionAndGivesAContact(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/confidentialite');

        self::assertResponseIsSuccessful();

        $address = substr((string) $crawler->filter('a[href^="mailto:"]')->first()->attr('href'), \strlen('mailto:'));
        self::assertNotFalse(filter_var($address, \FILTER_VALIDATE_EMAIL), 'app.contact_email doit être renseigné avant de publier.');
    }
}
