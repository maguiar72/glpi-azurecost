<?php

namespace GlpiPlugin\Azurecost;

use RuntimeException;

/**
 * HTTP transport of the plugin, always through the client of GLPI (proxy, exclusions and the rules for
 * private networks of the instance apply): the Symfony one of GLPI 12, the Guzzle one of GLPI 11.
 * A redirection is never followed, and a 4xx/5xx answer is returned, not thrown.
 */
final class Http
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function request(string $method, string $url, array $headers, ?string $body, int $timeout = 120, int $connect = 20): array
    {
        try {
            return class_exists(\Glpi\Toolbox\HttpClient::class)
                ? self::viaGlpi($method, $url, $headers, $body, $timeout, $connect)
                : self::viaGuzzle($method, $url, $headers, $body, $timeout, $connect);
        } catch (\Throwable $e) {
            // messages of the clients can carry the URL but never the request body or the Authorization header
            throw new RuntimeException('Connection error: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    private static function viaGlpi(string $method, string $url, array $headers, ?string $body, int $timeout, int $connect): array
    {
        // The context lets an administrator list this class in GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS.
        // Shortcut: this client has one idle timeout that also covers name resolution and connection (it cannot be
        // set apart), so it is capped at 60 s: an unreachable network waits 60 s, not 120. Raise it if Azure ever
        // takes longer than that to start answering a cost query (the steps of a collection take about 7 s).
        $client = new \Glpi\Toolbox\HttpClient(Cost::class, ['max_redirects' => 0, 'timeout' => min($timeout, 60), 'max_connect_duration' => $connect]);
        try {
            $response = $client->request($method, $url, ['headers' => $headers] + ($body === null ? [] : ['body' => $body]));
        } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
            $response = $e->getResponse();
        }
        $out = [];
        foreach ($response->getHeaders(false) as $name => $values) {
            $out[$name] = implode(', ', $values);
        }
        return ['status' => $response->getStatusCode(), 'headers' => $out, 'body' => $response->getContent(false)];
    }

    private static function viaGuzzle(string $method, string $url, array $headers, ?string $body, int $timeout, int $connect): array
    {
        $response = \Toolbox::getGuzzleClient(['http_errors' => false, 'allow_redirects' => false, 'timeout' => $timeout, 'connect_timeout' => $connect])
            ->request($method, $url, ['headers' => $headers] + ($body === null ? [] : ['body' => $body]));
        $out = [];
        foreach ($response->getHeaders() as $name => $values) {
            $out[$name] = implode(', ', $values);
        }
        return ['status' => $response->getStatusCode(), 'headers' => $out, 'body' => (string) $response->getBody()];
    }
}
