<?php

declare(strict_types=1);

namespace App\Tests\Notifications\Infrastructure;

use App\Notifications\Domain\ValueObject\NotificationChannel;
use App\Notifications\Domain\ValueObject\NotificationMessage;
use App\Notifications\Domain\ValueObject\Recipient;
use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SmsApiAdapterTest extends TestCase
{
    public function testPostsOneSmsWithApprovedSender(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.smsapi.pl/sms.do', $url);
            self::assertContains('Authorization: Bearer fake-token', $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            parse_str($options['body'], $body);
            self::assertSame([
                'to' => '48500000000', 'from' => 'FamilyPlan', 'message' => 'Czas na obowiązki',
                'format' => 'json', 'encoding' => 'utf-8',
            ], $body);

            return new MockResponse('{"count":1,"list":[{"id":"1234","status":"QUEUE","error":null}]}');
        });

        $this->send($this->adapter($client));
        self::assertSame(1, $client->getRequestsCount());
    }

    #[DataProvider('failedResponses')]
    public function testDoesNotRetryOrExposeProviderText(int $status, string $body, string $expected): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        try {
            $this->send($this->adapter($client));
            self::fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
        self::assertSame(1, $client->getRequestsCount());
    }

    public static function failedResponses(): iterable
    {
        yield [200, '{"error":13,"message":"private response"}', 'SMSAPI rejected the request (code 13).'];
        yield [200, '{"list":[{"id":"12","error":13}]}', 'SMSAPI rejected the request (code 13).'];
        yield [200, '{}', 'SMSAPI did not confirm acceptance.'];
        yield [200, 'not json', 'SMSAPI did not confirm acceptance.'];
        yield [302, 'private response', 'SMSAPI returned HTTP 302.'];
        yield [500, 'private response', 'SMSAPI returned HTTP 500.'];
    }

    public function testDisabledAndMissingCredentialsFailBeforeMakingAnHttpRequest(): void
    {
        $client = new MockHttpClient();
        foreach ([
            $this->adapter($client, enabled: false),
            $this->adapter($client, token: ''),
            $this->adapter($client, sender: ''),
        ] as $adapter) {
            self::assertFalse($adapter->isConfigured());
            try {
                $this->send($adapter);
                self::fail('Expected failure.');
            } catch (\RuntimeException $exception) {
                self::assertSame('SMS delivery is disabled or not configured.', $exception->getMessage());
            }
        }
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testTransportFailureDoesNotExposeRawException(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls): never {
            ++$calls;
            throw new TransportException('potentially private data');
        });

        try {
            $this->send($this->adapter($client));
            self::fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('SMSAPI did not confirm acceptance.', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
        self::assertSame(1, $calls);
    }

    public function testRejectsMultipleNumbers(): void
    {
        $client = new MockHttpClient();
        $this->expectException(\InvalidArgumentException::class);
        $this->adapter($client)->send(
            Recipient::phoneNumber('+48500000000,+48500000001'),
            NotificationMessage::create('Message'),
            NotificationChannel::sms(),
        );
    }

    private function adapter(MockHttpClient $client, bool $enabled = true, string $token = 'fake-token', string $sender = 'FamilyPlan'): SmsApiAdapter
    {
        return new SmsApiAdapter($client, 'https://api.smsapi.pl', $token, $sender, $enabled);
    }

    private function send(SmsApiAdapter $adapter): void
    {
        $adapter->send(Recipient::phoneNumber('500 000 000'), NotificationMessage::create('Czas na obowiązki'), NotificationChannel::sms());
    }
}
