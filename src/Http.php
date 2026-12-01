<?php

namespace GlpiPlugin\Azurecost;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use RuntimeException;

/** HTTP transport of the collector (Guzzle, bundled with GLPI), using the proxy configured in GLPI. */
final class Http
{
    private static ?Client $client = null;

    private static function client(): Client
    {
        global $CFG_GLPI;

        if (self::$client === null) {
            $options = ['http_errors' => false, 'timeout' => 120, 'connect_timeout' => 20, 'allow_redirects' => false];
            if (!empty($CFG_GLPI['proxy_name'])) {
                $auth = '';
                if (!empty($CFG_GLPI['proxy_user'])) {
                    $password = (new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd'] ?? '') ?: '';
                    $auth = rawurlencode((string) $CFG_GLPI['proxy_user']) . ':' . rawurlencode((string) $password) . '@';
                }
                $options['proxy'] = sprintf('http://%s%s:%d', $auth, $CFG_GLPI['proxy_name'], (int) $CFG_GLPI['proxy_port']);
            }
            self::$client = new Client($options);
        }
        return self::$client;
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function request(string $method, string $url, array $headers, ?string $body): array
    {
        try {
            $response = self::client()->request($method, $url, ['headers' => $headers] + ($body === null ? [] : ['body' => $body]));
        } catch (TransferException $e) {
            // Guzzle messages can carry the URL but never the request body or the Authorization header
            throw new RuntimeException('Connection error: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $out = [];
        foreach ($response->getHeaders() as $name => $values) {
            $out[$name] = implode(', ', $values);
        }
        return ['status' => $response->getStatusCode(), 'headers' => $out, 'body' => (string) $response->getBody()];
    }
}
