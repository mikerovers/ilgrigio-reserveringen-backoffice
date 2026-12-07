<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Event;
use App\Entity\SharedStock;
use App\Entity\TicketType;
use App\Payment\PaymentInitiatorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Money\Money;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class CheckoutRateLimitTest extends WebTestCase
{
    private const EVENT_NAME = 'Checkout Rate Limit Event';
    private const POOL_NAME = 'Checkout Rate Limit Pool';
    private const INITIAL_STOCK = 50;
    private const CUSTOMER_EMAIL = 'checkout-rate-limit@example.com';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $eventSlug;
    private string $ticketTypeId;
    private string $poolId;

    protected function setUp(): void
    {
        parent::setUp();

        $initiator = $this->createMock(PaymentInitiatorInterface::class);
        $initiator->method('initiate')->willReturn('https://pay.example.test/payment');
        $this->client = static::createClient();
        // Keep the payment initiator stub (and the limiter store) across requests.
        $this->client->disableReboot();
        static::getContainer()->set(PaymentInitiatorInterface::class, $initiator);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cleanUp();

        $pool = new SharedStock(self::POOL_NAME);
        $pool->stockQuantity = self::INITIAL_STOCK;
        $event = new Event(self::EVENT_NAME, new \DateTimeImmutable('+30 days'));
        $event->slug = 'checkout-rate-limit-event';
        $ticketType = new TicketType($event, 'Regulier', Money::EUR(1000));
        $ticketType->sharedStock = $pool;
        $event->ticketTypes->add($ticketType);
        $this->em->persist($pool);
        $this->em->persist($event);
        $this->em->persist($ticketType);
        $this->em->flush();

        $this->eventSlug = (string) $event->slug;
        $this->ticketTypeId = (string) $ticketType->id;
        $this->poolId = (string) $pool->id;
        $this->em->clear();

        // Keep limiter state out of other tests; each test starts with a clean window.
        $this->resetLimiter('limiter.checkout_email');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->resetLimiter('limiter.checkout_email');
        parent::tearDown();
    }

    public function testRepeatedCheckoutsFromOneEmailAreRateLimitedAndDoNotHoldStock(): void
    {
        // checkout_email allows 3 per window; every attempt gets its own client + session.
        for ($i = 0; $i < 3; $i++) {
            $this->assertCheckoutAccepted();
        }

        $stockBefore = $this->remainingStock();
        self::assertSame(self::INITIAL_STOCK - 3, $stockBefore);

        $this->assertCheckoutRefused(expectFlash: true);

        self::assertSame($stockBefore, $this->remainingStock(), 'A refused checkout must not hold stock.');
    }

    public function testRateLimitedCheckoutKeepsTheCheckoutTokenSoTheCustomerCanRetry(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertCheckoutAccepted();
        }

        $this->startFreshSession();
        $this->seedCartInSession($this->client);

        // Mint a checkout token via the checkout page, then submit it while limited.
        $crawler = $this->client->request('GET', '/afrekenen');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="checkoutToken"]')->attr('value');
        self::assertNotSame('', $token);

        $this->postCheckout($this->client, $token);
        self::assertResponseRedirects('/afrekenen');
        $this->assertFlashError($this->client);

        // The token is still valid: the customer was not made to start over.
        self::assertSame($token, $this->client->getRequest()->getSession()->get('checkout_token'));
    }

    private function assertCheckoutAccepted(): void
    {
        $this->startFreshSession();
        $this->seedCartInSession($this->client);

        $crawler = $this->client->request('GET', '/afrekenen');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="checkoutToken"]')->attr('value');

        $this->postCheckout($this->client, $token);

        self::assertResponseRedirects('https://pay.example.test/payment');
    }

    private function assertCheckoutRefused(bool $expectFlash): void
    {
        $this->startFreshSession();
        $this->seedCartInSession($this->client);

        $crawler = $this->client->request('GET', '/afrekenen');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="checkoutToken"]')->attr('value');

        $this->postCheckout($this->client, $token);

        self::assertResponseRedirects('/afrekenen');
        if ($expectFlash) {
            $this->assertFlashError($this->client);
        }
    }

    /**
     * A new session cookie, so each attempt looks like a new visitor to the app
     * (the attacker's escape hatch: a fresh session per checkout).
     */
    private function startFreshSession(): void
    {
        $this->client->getCookieJar()->clear();
    }

    private function postCheckout(KernelBrowser $client, string $token): void
    {
        $client->request('POST', '/afrekenen/verwerken', [
            'firstName' => 'Rate',
            'lastName' => 'Limited',
            'city' => 'Amsterdam',
            'email' => self::CUSTOMER_EMAIL,
            'emailConfirm' => self::CUSTOMER_EMAIL,
            'terms' => '1',
            'checkoutToken' => $token,
        ]);
    }

    private function assertFlashError(KernelBrowser $client): void
    {
        $session = $client->getRequest()->getSession();
        $flashes = array_map(
            static fn ($flash): string => is_array($flash) ? (string) $flash['value'] : (string) $flash,
            (array) $session->getFlashBag()->peek('error'),
        );

        self::assertContains(
            'Te veel reserveringen in korte tijd. Probeer het over een half uur opnieuw.',
            $flashes,
        );
    }

    private function seedCartInSession(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/show/' . $this->eventSlug . '/tickets');
        self::assertResponseIsSuccessful();
        $csrf = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $client->request('POST', '/show/' . $this->eventSlug . '/bestelling', [
            '_csrf_token' => $csrf,
            'tickets' => [$this->ticketTypeId => ['quantity' => '1']],
        ]);
        self::assertResponseRedirects('/afrekenen');
    }

    private function remainingStock(): int
    {
        $this->em->clear();
        $pool = $this->em->getRepository(SharedStock::class)->find($this->poolId);
        self::assertNotNull($pool);

        return (int) $pool->stockQuantity;
    }

    private function resetLimiter(string $id): void
    {
        $factory = static::getContainer()->get($id);
        self::assertInstanceOf(RateLimiterFactory::class, $factory);
        $factory->create(self::CUSTOMER_EMAIL)->reset();
    }

    private function cleanUp(): void
    {
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->clear();
        $connection = $this->em->getConnection();
        $params = ['email' => self::CUSTOMER_EMAIL];

        $orders = '(SELECT o.id FROM customer_order o JOIN customer c ON c.id = o.customer_id WHERE c.email = :email)';
        foreach (['ticket', 'stock_reservation', 'payment', 'order_note', 'order_line_item'] as $table) {
            $connection->executeStatement("DELETE FROM {$table} WHERE order_id IN {$orders}", $params);
        }
        $connection->executeStatement("DELETE FROM customer_order WHERE id IN {$orders}", $params);
        $connection->executeStatement('DELETE FROM customer WHERE email = :email', $params);
        $connection->executeStatement('DELETE FROM event WHERE name = :name', ['name' => self::EVENT_NAME]);
        $connection->executeStatement('DELETE FROM shared_stock WHERE name = :name', ['name' => self::POOL_NAME]);
    }
}
