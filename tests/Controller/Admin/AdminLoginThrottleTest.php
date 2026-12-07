<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminLoginThrottleTest extends WebTestCase
{
    private const ADMIN_HOST = 'admin.localhost';
    private const ADMIN_EMAIL = 'admin-login-throttle-test@example.com';
    private const PASSWORD = 'correct-horse-battery-staple';
    private const TOO_MANY = 'Te veel onjuiste inlogpogingen';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient(server: ['HTTP_HOST' => self::ADMIN_HOST]);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cleanUp();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User(self::ADMIN_EMAIL, '', ['ROLE_ADMIN']);
        $admin->password = $hasher->hashPassword($admin, self::PASSWORD);
        $admin->name = 'Throttle Admin';
        $this->em->persist($admin);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->resetLoginLimiterCache();
        parent::tearDown();
    }

    public function testRepeatedFailedLoginsAreThrottled(): void
    {
        $this->resetLoginLimiterCache();

        // Five wrong passwords are processed as ordinary login failures.
        for ($i = 1; $i <= 5; $i++) {
            $this->submitLogin('wrong-password');
            self::assertStringNotContainsString(self::TOO_MANY, $this->loginPageAfterAttempt(), 'attempt ' . $i);
        }

        // The sixth is refused by the throttler, even with the correct password.
        $this->submitLogin(self::PASSWORD);
        self::assertStringContainsString(self::TOO_MANY, $this->loginPageAfterAttempt());
    }

    private function submitLogin(string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $csrf = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            '_username' => self::ADMIN_EMAIL,
            '_password' => $password,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('http://' . self::ADMIN_HOST . '/login');
    }

    private function loginPageAfterAttempt(): string
    {
        $this->client->followRedirect();

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * login_throttling stores its counters in the cache pool; clear it so
     * repeated runs start from a clean window.
     */
    private function resetLoginLimiterCache(): void
    {
        static::getContainer()->get('cache.app')->clear();
    }

    private function cleanUp(): void
    {
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::ADMIN_EMAIL]);
        if ($user !== null) {
            $this->em->remove($user);
            $this->em->flush();
        }
    }
}
