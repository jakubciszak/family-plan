<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Adapter;

use App\Notifications\Domain\Port\NotificationPortInterface;
use App\Notifications\Domain\ValueObject\NotificationChannel;
use App\Notifications\Domain\ValueObject\NotificationMessage;
use App\Notifications\Domain\ValueObject\Recipient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SmsApiAdapter implements NotificationPortInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $apiUrl,
        #[\SensitiveParameter] private string $apiToken,
        private string $sender,
        private bool $enabled,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->enabled
            && trim($this->apiToken) !== ''
            && trim($this->sender) !== ''
            && in_array(rtrim($this->apiUrl, '/'), ['https://api.smsapi.pl', 'https://api2.smsapi.pl'], true);
    }

    public function send(Recipient $recipient, NotificationMessage $message, NotificationChannel $channel): void
    {
        if (!$this->supports($channel) || !$recipient->isPhoneNumber()) {
            throw new \InvalidArgumentException('SMS requires the SMS channel and a phone recipient.');
        }

        if (!$this->isConfigured()) {
            throw new \RuntimeException('SMS delivery is disabled or not configured.');
        }

        $phone = preg_replace('/[ ()-]/', '', trim($recipient->value()));
        if (preg_match('/^[1-9][0-9]{8}$/D', $phone)) {
            $phone = '48' . $phone;
        } elseif (str_starts_with($phone, '+')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '00')) {
            $phone = substr($phone, 2);
        }

        if (!preg_match('/^[1-9][0-9]{8,14}$/D', $phone)) {
            throw new \InvalidArgumentException('Invalid SMS phone number.');
        }

        try {
            $response = $this->httpClient->request('POST', rtrim($this->apiUrl, '/') . '/sms.do', [
                'auth_bearer' => $this->apiToken,
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
                'body' => ['to' => $phone, 'from' => $this->sender, 'message' => $message->content(), 'format' => 'json', 'encoding' => 'utf-8'],
                'timeout' => 5,
                'max_duration' => 10,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                // Consume neither response body nor exception details, which may contain personal data.
                $response->cancel();
                throw new \RuntimeException(sprintf('SMSAPI returned HTTP %d.', $status));
            }
            $data = $response->toArray(false);
        } catch (ExceptionInterface) {
            // The provider may already have accepted the request. Do not retry here or chain the raw error.
            throw new \RuntimeException('SMSAPI did not confirm acceptance.');
        }

        $entry = $data['list'][0] ?? null;
        if (isset($data['error']) || !is_array($entry) || isset($entry['error'])
            || !is_string($entry['id'] ?? null) || trim($entry['id']) === ''
        ) {
            $code = $data['error'] ?? (is_array($entry) ? ($entry['error'] ?? null) : null);
            throw new \RuntimeException(is_int($code)
                ? sprintf('SMSAPI rejected the request (code %d).', $code)
                : 'SMSAPI did not confirm acceptance.');
        }
    }

    public function supports(NotificationChannel $channel): bool
    {
        return $channel->isSms();
    }
}
