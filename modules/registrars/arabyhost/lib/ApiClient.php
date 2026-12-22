<?php

namespace WHMCS\Module\Registrar\Arabyhost;

/**
 * Talks to the ArabyHost Domain Reseller API (https://arabyhost.com/en/domain-reseller/docs/).
 *
 * Every answer is {"data": ...} when the call worked and {"error": {"code", "message", ...}} when it did not.
 */
class ApiClient
{
    const BASE = 'https://panel.arabyhost.com/api/partner/v1';

    const VERSION = '0.9.0';

    /** @var callable|null Replaces the network in tests: function (string $method, string $path, ?array $body, string $key): array{0: int, 1: string} */
    public static $transport = null;

    /** @var string */
    private $key;

    /** @var string */
    private $action;

    public function __construct($key, $action = '')
    {
        $this->key = trim((string) $key);
        $this->action = (string) $action;
        if ($this->key === '') {
            throw new ApiException('invalid_key', 'Enter your ArabyHost API key in the module settings.');
        }
    }

    public function get($path, $timeout = 30)
    {
        return $this->call('GET', $path, null, $timeout);
    }

    public function put($path, array $body)
    {
        return $this->call('PUT', $path, $body, 45);
    }

    /** Purchases wait for the registry, which can take up to a minute. */
    public function post($path, array $body = [], $timeout = 90)
    {
        return $this->call('POST', $path, $body, $timeout);
    }

    private function call($method, $path, $body, $timeout)
    {
        list($status, $raw) = self::$transport !== null
            ? call_user_func(self::$transport, $method, $path, $body, $this->key)
            : $this->send($method, $path, $body, $timeout);

        $answer = json_decode($raw, true);
        $this->log($method.' '.$path, $body, $raw, $answer);

        if ($status >= 200 && $status < 300 && is_array($answer) && array_key_exists('data', $answer)) {
            return $answer['data'];
        }
        $error = is_array($answer) && isset($answer['error']) && is_array($answer['error']) ? $answer['error'] : [];
        $code = isset($error['code']) ? (string) $error['code'] : 'http_'.$status;
        $message = isset($error['message']) ? (string) $error['message'] : 'The domain service gave an answer that could not be read (HTTP '.$status.').';

        throw new ApiException($code, $message, $error);
    }

    private function send($method, $path, $body, $timeout)
    {
        $headers = [
            'Authorization: Bearer '.$this->key,
            'Accept: application/json',
            'Accept-Language: en',
        ];
        $ch = curl_init(self::BASE.$path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'ArabyHost-WHMCS/'.self::VERSION,
        ]);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            // An empty body must still be an object, not a list.
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $problem = curl_error($ch);
        unset($ch);

        if ($raw === false) {
            $this->log($method.' '.$path, $body, $problem, null);

            throw new ApiException('no_answer', 'No answer from the domain service: '.$problem);
        }

        return [$status, (string) $raw];
    }

    /** Kept in WHMCS's own module log (Configuration > System Logs), with the key and transfer codes hidden. */
    private function log($call, $body, $raw, $answer)
    {
        if (! function_exists('logModuleCall')) {
            return;
        }
        $hide = [$this->key];
        if (isset($body['auth_code'])) {
            $hide[] = $body['auth_code'];
        }
        if (isset($answer['data']['auth_code'])) {
            $hide[] = $answer['data']['auth_code'];
        }
        logModuleCall('arabyhost', $this->action !== '' ? $this->action : $call, ['call' => $call, 'body' => $body], $raw, $answer, $hide);
    }
}
