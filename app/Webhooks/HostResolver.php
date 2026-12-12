<?php

namespace App\Webhooks;

/** Looks up a hostname's IPv4 and IPv6 addresses. Replaced by a fake in tests. */
class HostResolver
{
    /** @return list<string> */
    public function resolve(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            foreach (@dns_get_record($host, $type) ?: [] as $record) {
                if (isset($record[$field])) {
                    $addresses[] = $record[$field];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
