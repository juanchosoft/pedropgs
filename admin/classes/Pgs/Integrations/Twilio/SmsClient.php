<?php

declare(strict_types=1);

namespace Pgs\Integrations\Twilio;

use Composer\CaBundle\CaBundle;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Pgs\Core\Config;

final class SmsClient
{
    private ClientInterface $http;
    private string $accountSid;
    private string $authToken;
    private string $apiKeySid;
    private string $apiKeySecret;
    private string $from;
    private string $messagingServiceSid;

    public function __construct(?ClientInterface $client = null)
    {
        $this->accountSid = (string) Config::get('twilio', 'account_sid', '');
        $this->authToken = (string) Config::get('twilio', 'auth_token', '');
        $this->apiKeySid = (string) Config::get('twilio', 'api_key_sid', '');
        $this->apiKeySecret = (string) Config::get('twilio', 'api_key_secret', '');
        $this->from = (string) Config::get('twilio', 'from_number', '');
        $this->messagingServiceSid = (string) Config::get('twilio', 'messaging_service_sid', '');

        $this->http = $client ?? new Client([
            'timeout' => 10.0,
            'connect_timeout' => 5.0,
            'verify' => CaBundle::getSystemCaRootBundlePath(),
        ]);
    }

    /**
     * Sends one SMS and returns the Twilio message SID.
     */
    public function send(string $toE164, string $body): string
    {
        $useKey = $this->apiKeySid !== '' && $this->apiKeySecret !== '';
        if ($this->accountSid === '' || (!$useKey && $this->authToken === '') || ($this->from === '' && $this->messagingServiceSid === '')) {
            throw new SmsAuthException('Twilio credentials not configured');
        }
        if (!preg_match('/^\+[1-9]\d{7,14}$/', $toE164)) {
            throw new SmsRecipientException('Invalid recipient phone: ' . $toE164);
        }

        $form = ['To' => $toE164, 'Body' => $body];
        if ($this->messagingServiceSid !== '') {
            $form['MessagingServiceSid'] = $this->messagingServiceSid;
        } else {
            $form['From'] = $this->from;
        }

        try {
            $response = $this->http->request(
                'POST',
                'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($this->accountSid) . '/Messages.json',
                ['auth' => $useKey ? [$this->apiKeySid, $this->apiKeySecret] : [$this->accountSid, $this->authToken], 'form_params' => $form, 'headers' => ['Accept' => 'application/json']]
            );
            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data) || empty($data['sid'])) {
                throw new SmsException('Missing message sid in Twilio response', $response->getStatusCode());
            }

            return (string) $data['sid'];
        } catch (ConnectException $e) {
            throw new SmsRetryableException('Connection error to Twilio: ' . $e->getMessage(), 0, $e);
        } catch (RequestException $e) {
            $this->raise($e);
        }
    }

    private function raise(RequestException $e): never
    {
        $status = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
        $data = $e->hasResponse() ? json_decode((string) $e->getResponse()->getBody(), true) : null;
        $code = is_array($data) && isset($data['code']) ? (int) $data['code'] : 0;
        $msg = is_array($data) && isset($data['message']) ? (string) $data['message'] : $e->getMessage();
        $label = "Twilio error {$status}" . ($code > 0 ? " ({$code})" : '') . ': ' . $msg;

        if ($status === 401 || $status === 403) {
            throw new SmsAuthException($label, $status, $e);
        }
        if ($status === 429 || $status >= 500 || $status === 0) {
            throw new SmsRetryableException($label, $status, $e);
        }
        if (in_array($code, [21211, 21214, 21614, 21408, 21610], true)) {
            throw new SmsRecipientException($label, $status, $e);
        }

        throw new SmsException($label, $status, $e);
    }
}
