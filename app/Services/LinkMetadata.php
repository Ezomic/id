<?php

declare(strict_types=1);

namespace App\Services;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

class LinkMetadata
{
    private const MAX_REDIRECTS = 3;

    private const MAX_BYTES = 2 * 1024 * 1024;

    private const TIMEOUT_SECONDS = 5.0;

    private const PORTS = [80, 443];

    public function __construct(private readonly PublicAddressResolver $resolver) {}

    /**
     * Read the title and preview image off a page. Never throws: a link that
     * cannot be reached is still worth saving, just without its metadata.
     *
     * @return array{title: string|null, image: string|null, favicon: string|null}
     */
    public function fetch(string $url): array
    {
        try {
            $response = $this->get($url);

            if ($response === null || ! $response->successful()) {
                return ['title' => null, 'image' => null, 'favicon' => null];
            }

            $html = $response->body();

            return [
                'title' => $this->title($html),
                'image' => $this->absolute($this->image($html), $url),
                'favicon' => $this->favicon($html, $url),
            ];
        } catch (Throwable) {
            return ['title' => null, 'image' => null, 'favicon' => null];
        }
    }

    /**
     * The URL is whatever a signed-in user typed, and the title comes back to
     * them, so this must never reach the box's own loopback services or the
     * private network. Each hop is resolved, checked and pinned to the checked
     * address (so a second DNS answer cannot swap in another), and redirects
     * are followed by hand so every hop gets the same check. The time limit
     * covers all hops together.
     */
    private function get(string $url): ?Response
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $uri = new Uri($url);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $uri = $this->asciiHost($uri);
            $address = $this->address($uri);
            $remaining = $deadline - microtime(true);

            if ($address === null || $remaining <= 0) {
                return null;
            }

            $response = $this->send($uri, $address, $remaining);
            $location = $response->header('Location');

            if (! $response->redirect() || $location === '') {
                return $response;
            }

            $uri = UriResolver::resolve($uri, new Uri($location));
        }

        return null;
    }

    private function asciiHost(UriInterface $uri): UriInterface
    {
        $host = rawurldecode($uri->getHost());

        if (preg_match('/[^\x00-\x7F]/', $host) !== 1) {
            return $uri;
        }

        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false ? $uri : $uri->withHost($ascii);
    }

    /**
     * Ports are limited to the web's own, because the server's public address
     * passes the address check and other services may listen on it.
     */
    private function address(UriInterface $uri): ?string
    {
        if (! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getHost() === ''
            || ! in_array($this->port($uri), self::PORTS, true)) {
            return null;
        }

        return $this->resolver->resolve($uri->getHost());
    }

    private function port(UriInterface $uri): int
    {
        return $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
    }

    /**
     * Keeps at most MAX_BYTES of the body, counted after decompression, and
     * aborts the transfer there. What did arrive is still returned: large pages
     * carry their title near the top.
     */
    private function send(UriInterface $uri, string $address, float $timeout): Response
    {
        $buffer = Utils::streamFor('');
        $truncated = false;
        $head = null;
        $address = str_contains($address, ':') ? "[{$address}]" : $address;

        $sink = FnStream::decorate($buffer, [
            'write' => function (string $chunk) use ($buffer, &$truncated): int {
                $room = max(0, self::MAX_BYTES - (int) $buffer->getSize());
                $truncated = $truncated || strlen($chunk) > $room;

                return $buffer->write(substr($chunk, 0, $room));
            },
        ]);

        try {
            return Http::timeout($timeout)
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'ThijssensoftwareID/1.0 (+bookmarks)'])
                ->withOptions([
                    'curl' => [CURLOPT_RESOLVE => ["{$uri->getHost()}:{$this->port($uri)}:{$address}"]],
                    'protocols' => ['http', 'https'],
                    // A proxy from the environment would resolve the name itself.
                    'proxy' => '',
                    'sink' => $sink,
                    'on_headers' => function (ResponseInterface $response) use (&$head): void {
                        $head = $response;
                    },
                ])
                ->get((string) $uri);
        } catch (Throwable $e) {
            if (! $truncated || ! $head instanceof ResponseInterface) {
                throw $e;
            }

            // The decorator, not the buffer: it closes the buffer when it is destroyed.
            return new Response($head->withBody($sink));
        }
    }

    /**
     * Resolve a favicon from the page's <link rel="...icon...">, falling back
     * to the well-known /favicon.ico on the same origin (the page responded,
     * so the origin is reachable). Returns null only when the origin can't be
     * parsed.
     */
    private function favicon(string $html, string $base): ?string
    {
        $patterns = [
            '/<link[^>]+rel=["\'][^"\']*icon[^"\']*["\'][^>]+href=["\']([^"\']+)["\']/i',
            '/<link[^>]+href=["\']([^"\']+)["\'][^>]+rel=["\'][^"\']*icon[^"\']*["\']/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $matches) === 1) {
                $resolved = $this->absolute($this->clean($matches[1]), $base);

                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        $parts = parse_url($base);

        if (isset($parts['scheme'], $parts['host'])) {
            return $parts['scheme'].'://'.$parts['host'].'/favicon.ico';
        }

        return null;
    }

    private function title(string $html): ?string
    {
        $og = $this->meta($html, 'og:title');

        if ($og !== null) {
            return $og;
        }

        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches) === 1) {
            return $this->clean($matches[1]);
        }

        return null;
    }

    private function image(string $html): ?string
    {
        return $this->meta($html, 'og:image') ?? $this->meta($html, 'twitter:image');
    }

    private function meta(string $html, string $property): ?string
    {
        $quoted = preg_quote($property, '/');

        // property="og:image" content="..." and the reversed attribute order.
        $patterns = [
            '/<meta[^>]+(?:property|name)=["\']'.$quoted.'["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']'.$quoted.'["\']/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $matches) === 1) {
                return $this->clean($matches[1]);
            }
        }

        return null;
    }

    private function absolute(?string $candidate, string $base): ?string
    {
        if ($candidate === null || str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://')) {
            return $candidate;
        }

        $parts = parse_url($base);

        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'];

        return $origin.'/'.ltrim($candidate, '/');
    }

    private function clean(string $value): ?string
    {
        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5));

        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
