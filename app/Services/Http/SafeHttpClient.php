<?php

namespace App\Services\Http;

use App\Support\Url;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * The only way the app fetches user-supplied URLs (feeds, pages, images).
 *
 * Guards against SSRF: only http(s), every hop's host must resolve to public
 * addresses, the resolved IP is pinned for the connection (no DNS rebinding),
 * redirects are followed manually and re-checked, and bodies are size-capped.
 */
class SafeHttpClient
{
    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @param  array<string, string>  $headers
     * @param  int|null  $timeout  seconds per request (each redirect hop), default from config
     *
     * @throws HttpFetchException
     */
    public function get(string $url, array $headers = [], ?int $maxBytes = null, ?int $timeout = null): HttpResult
    {
        $maxBytes ??= (int) config('thenews.http.max_bytes');
        $maxRedirects = (int) config('thenews.http.max_redirects');
        $allPermanent = true;
        $redirected = false;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $response = $this->send($url, $headers, $maxBytes, timeout: $timeout);
            $status = $response->status();
            $location = $response->header('Location');

            if ($status >= 300 && $status < 400 && $location !== '') {
                $redirected = true;
                $allPermanent = $allPermanent && in_array($status, [301, 308], true);
                $url = Url::resolve($location, $url);

                continue;
            }

            return new HttpResult(
                status: $status,
                headers: $this->flattenHeaders($response),
                body: $response->body(),
                url: $url,
                permanentUrl: $redirected && $allPermanent ? $url : null,
            );
        }

        throw new HttpFetchException("Too many redirects for {$url}");
    }

    /**
     * Status of a HEAD request, without following redirects (e.g. "does this
     * URL redirect?"). Same SSRF checks and IP pinning as get().
     *
     * @param  array<string, string>  $headers
     *
     * @throws HttpFetchException
     */
    public function status(string $url, array $headers = []): int
    {
        return $this->send($url, $headers, 1024 * 1024, 'HEAD')->status();
    }

    /**
     * Form POST (e.g. WebSub subscription requests), without following
     * redirects. Same SSRF checks and IP pinning as get().
     *
     * @param  array<string, string>  $form
     *
     * @throws HttpFetchException
     */
    public function post(string $url, array $form): HttpResult
    {
        $response = $this->send($url, [], 1024 * 1024, 'POST', form: $form);

        return new HttpResult(
            status: $response->status(),
            headers: $this->flattenHeaders($response),
            body: $response->body(),
            url: $url,
        );
    }

    /**
     * Throws when the URL may not be fetched (scheme, private host, unresolvable).
     *
     * @return array{host: string, port: int, ip: string}
     *
     * @throws HttpFetchException
     */
    public function assertAllowed(string $url): array
    {
        if (! Url::isHttp($url)) {
            throw HttpFetchException::blocked($url, 'only http and https are allowed');
        }

        $host = (string) parse_url($url, PHP_URL_HOST);

        // parse_url keeps percent-escapes ("exa%6dple.com") that cURL decodes, which would
        // defeat the IP pinning below; only plain host names and IP literals are accepted.
        if (preg_match('/^([a-z0-9.-]+|\[[0-9a-f:.]+\])$/i', $host) !== 1) {
            throw HttpFetchException::blocked($url, 'invalid host name');
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $explicitPort = parse_url($url, PHP_URL_PORT);
        $port = is_int($explicitPort) ? $explicitPort : ($scheme === 'https' ? 443 : 80);

        $ips = $this->resolver->resolve($host);

        if ($ips === []) {
            throw new HttpFetchException("Could not resolve host {$host}");
        }

        if (! config('thenews.http.allow_private_hosts')) {
            foreach ($ips as $ip) {
                if (! self::isPublicIp($ip)) {
                    // The address itself is not reported: other users would learn internal IPs.
                    throw HttpFetchException::blocked($url, "{$host} resolves to a non-public address");
                }
            }
        }

        return ['host' => trim($host, '[]'), 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false && ! self::isSpecialPurpose($ip);
    }

    /**
     * Ranges PHP's flags miss: CGNAT, IPv4-mapped/NAT64 IPv6, unique-local/link-local IPv6.
     */
    private static function isSpecialPurpose(string $ip): bool
    {
        if (str_contains($ip, ':')) {
            $ip = strtolower($ip);

            if (str_starts_with($ip, '::ffff:') || str_starts_with($ip, '64:ff9b:')) {
                $mapped = substr($ip, strrpos($ip, ':') + 1);

                return ! filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! self::isPublicIp($mapped);
            }

            return preg_match('/^(fc|fd|fe[89ab])/', $ip) === 1;
        }

        $long = ip2long($ip);

        // 100.64.0.0/10 (carrier-grade NAT)
        return $long !== false && ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>|null  $form  sent as application/x-www-form-urlencoded
     */
    private function send(string $url, array $headers, int $maxBytes, string $method = 'GET', ?int $timeout = null, ?array $form = null): Response
    {
        $target = $this->assertAllowed($url);
        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];

        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('thenews.http.user_agent'),
                'Accept-Encoding' => 'gzip, deflate',
                ...$headers,
            ])
                ->connectTimeout((int) config('thenews.http.connect_timeout'))
                ->timeout($timeout ?? (int) config('thenews.http.timeout'))
                ->withOptions([
                    'allow_redirects' => false,
                    'decode_content' => true,
                    // Counts decoded bytes: the checks below only see compressed ones.
                    'sink' => LimitedStream::temp($maxBytes, $url),
                    // Pin the vetted IP so a second DNS lookup cannot point elsewhere.
                    // Requires the cURL handler; never combine with the 'stream' option.
                    'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]],
                    'on_headers' => function (ResponseInterface $response) use ($url, $maxBytes): void {
                        if ((int) $response->getHeaderLine('Content-Length') > $maxBytes) {
                            throw self::tooLarge($url, $maxBytes);
                        }
                    },
                    'progress' => function (int $total, int $downloaded) use ($url, $maxBytes): void {
                        if ($downloaded > $maxBytes) {
                            throw self::tooLarge($url, $maxBytes);
                        }
                    },
                ])
                ->send($method, $url, $form !== null ? ['form_params' => $form] : []);
        } catch (ConnectionException|TransferException $e) {
            // Our own size-limit exception arrives wrapped by Guzzle.
            for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof HttpFetchException) {
                    throw $cause;
                }
            }

            throw new HttpFetchException($e->getMessage(), previous: $e);
        }

        // Fakes and servers without Content-Length bypass the callbacks above.
        if (strlen($response->body()) > $maxBytes) {
            throw self::tooLarge($url, $maxBytes);
        }

        return $response;
    }

    private static function tooLarge(string $url, int $maxBytes): HttpFetchException
    {
        return new HttpFetchException("Response from {$url} exceeds {$maxBytes} bytes");
    }

    /**
     * @return array<string, string>
     */
    private function flattenHeaders(Response $response): array
    {
        $headers = [];

        foreach ($response->headers() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        return $headers;
    }
}
