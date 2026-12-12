<?php

namespace App\Webhooks;

/**
 * Stops a webhook URL from pointing the engine at a private network (SSRF).
 *
 * Whoever registers a webhook chooses where the engine sends requests. Without
 * this check, a URL such as https://10.43.0.1/ or one whose name resolves to
 * 192.168.1.1 would make the worker call machines inside the homelab. So a URL
 * must be https on port 443, use a hostname (not an IP), and every address the
 * hostname resolves to must be public. The check runs when the URL is saved
 * and again before every delivery, and the delivery then connects to exactly
 * the address that passed (a name can be re-pointed between check and use).
 */
class UrlGuard
{
    /** Ranges that are not the public internet, beyond PHP's private/reserved flags. */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001:db8::/32',
        'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    private const BLOCKED_SUFFIXES = ['localhost', '.localhost', '.local', '.internal', '.lan', '.home.arpa', '.svc', '.cluster.local'];

    public function __construct(private HostResolver $resolver) {}

    /** The reason a URL can't be registered, or null when it can. */
    public function problem(string $url): ?string
    {
        try {
            $this->safeAddress($url);

            return null;
        } catch (UnsafeWebhookUrl $e) {
            return $e->getMessage();
        }
    }

    /**
     * The public address to connect to for this URL.
     *
     * @return array{host: string, port: int, address: string}
     *
     * @throws UnsafeWebhookUrl
     */
    public function safeAddress(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        $privateAllowed = (bool) config('webhooks.allow_private_urls');

        if ($parts === false || $host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            throw new UnsafeWebhookUrl('The URL must be a full https:// address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeWebhookUrl('The URL may not contain a username or password.');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! $privateAllowed && ($scheme !== 'https' || $port !== 443)) {
            throw new UnsafeWebhookUrl('The URL must use https on the standard port (443).');
        }

        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            if (! $privateAllowed) {
                throw new UnsafeWebhookUrl('Use a hostname, not an IP address.');
            }

            return ['host' => $host, 'port' => $port, 'address' => $bare];
        }
        if (! $privateAllowed) {
            foreach (self::BLOCKED_SUFFIXES as $suffix) {
                if ($host === ltrim($suffix, '.') || str_ends_with($host, $suffix)) {
                    throw new UnsafeWebhookUrl('The URL points to a private network name.');
                }
            }
        }

        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new UnsafeWebhookUrl('The hostname does not resolve to an address.');
        }
        if (! $privateAllowed) {
            foreach ($addresses as $address) {
                if (! self::isPublic($address)) {
                    throw new UnsafeWebhookUrl('The hostname resolves to a private or reserved address.');
                }
            }
        }

        return ['host' => $host, 'port' => $port, 'address' => $addresses[0]];
    }

    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($address);
        foreach (self::BLOCKED as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $net = inet_pton($network);
            if (strlen($net) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return false;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
