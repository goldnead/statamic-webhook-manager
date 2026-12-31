<?php

namespace Goldnead\WebhookManager\Services\Http;

use Closure;
use Goldnead\WebhookManager\Exceptions\InternalTargetBlocked;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Guzzle handler that refuses to talk to loopback, private, link-local and
 * other non-public addresses (SSRF).
 *
 * It sits at the very bottom of the handler stack, below the redirect
 * middleware, so every hop passes through here and not only the first URL.
 * `Http::fake()` answers above it, so faked requests need no DNS.
 *
 * The connection is pinned to the addresses that were checked: without that, a
 * second DNS lookup inside curl could answer differently (DNS rebinding).
 */
class InternalTargetGuard
{
    /**
     * What `FILTER_FLAG_GLOBAL_RANGE` lets through although it is no public
     * host: multicast, Azure's wire server, and the IPv6 tunnel ranges that
     * carry an IPv4 address inside (Teredo, 6to4).
     */
    protected const ALSO_BLOCKED = [
        '224.0.0.0/4',
        '168.63.129.16/32',
        '2001::/32',
        '2002::/16',
    ];

    /** The only IPv6 range handed out for public hosts. */
    protected const PUBLIC_IPV6 = '2000::/3';

    /** DNS64 wraps public IPv4 hosts in this on IPv6-only networks. */
    protected const NAT64 = '64:ff9b::/96';

    /** @var callable */
    protected $next;

    /** @var Closure(string): list<string> */
    protected Closure $resolver;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public function __construct(?callable $next = null, ?Closure $resolver = null)
    {
        $this->next = $next ?? Utils::chooseHandler();
        $this->resolver = $resolver ?? $this->lookup(...);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): mixed
    {
        if (config('webhook-manager.http.allow_internal_targets', false)) {
            return ($this->next)($request, $options);
        }

        $uri = $request->getUri();
        $host = $this->normalise($uri->getHost());

        // Anything else has no business in a host name, and curl might read it
        // differently than the check does.
        if (preg_match('/^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])$/D', $host) !== 1) {
            throw new ConnectException("Could not resolve host: {$uri->getHost()}", $request);
        }

        if ($host !== $uri->getHost()) {
            $request = $request->withUri($uri->withHost($host));
        }

        $literal = trim($host, '[]');
        $isLiteral = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        $addresses = $isLiteral ? [$literal] : ($this->resolver)($host);

        if ($addresses === []) {
            throw new ConnectException("Could not resolve host: {$host}", $request);
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new InternalTargetBlocked($host);
            }
        }

        if (! $isLiteral) {
            $port = $uri->getPort() ?? ($uri->getScheme() === 'http' ? 80 : 443);
            $pinned = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses);
            $options['curl'][CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $pinned)];
        }

        return ($this->next)($request, $options);
    }

    protected function isPublic(string $ip): bool
    {
        if (str_contains($ip, ':')) {
            if (IpUtils::checkIp($ip, self::NAT64)) {
                return $this->isPublic((string) inet_ntop(substr((string) inet_pton($ip), 12)));
            }

            if (! IpUtils::checkIp($ip, self::PUBLIC_IPV6)) {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($ip, self::ALSO_BLOCKED);
    }

    /**
     * The decoded ASCII form curl would use, so the name that is checked and
     * pinned is the name that is called.
     */
    protected function normalise(string $host): string
    {
        $host = rawurldecode($host);

        if (preg_match('/[^\x00-\x7F]/', $host) !== 1) {
            return $host;
        }

        return (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
    }

    /**
     * @return list<string>
     */
    protected function lookup(string $host): array
    {
        // gethostbynamel() goes through the system resolver, so it also knows
        // /etc/hosts and spellings such as 2130706433 or 0x7f.1.
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }
}
