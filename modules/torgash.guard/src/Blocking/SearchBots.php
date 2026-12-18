<?php

namespace Torgash\Guard\Blocking;

use Illuminate\Support\Facades\Cache;

/**
 * Is this address really a search engine's?
 *
 * By DNS and never by the browser line, which anybody can write: the address
 * names a host, the host is the search engine's, and that host names the
 * address back — the check the search engines themselves publish. Two lookups,
 * so it is asked only when a block is about to be written, and kept for a day.
 */
class SearchBots
{
    protected const HOSTS = [
        '.googlebot.com', '.google.com', '.yandex.ru', '.yandex.net', '.yandex.com',
        '.search.msn.com', '.applebot.apple.com', '.go.mail.ru', '.petalsearch.com',
    ];

    public function verified(string $ip): bool
    {
        return (bool) Cache::remember('guard:bot:'.$ip, 86400, function () use ($ip) {
            $host = strtolower(rtrim($this->host($ip), '.'));

            foreach (self::HOSTS as $suffix) {
                if (str_ends_with($host, $suffix)) {
                    return in_array(inet_pton($ip), array_map(fn (string $address) => @inet_pton($address), $this->addresses($host)), true);
                }
            }

            return false;
        });
    }

    protected function host(string $ip): string
    {
        return (string) (@gethostbyaddr($ip) ?: '');
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
