<?php

namespace App\Support;

/**
 * Production sits behind Cloudflare: PHP sees a Cloudflare edge address, and the visitor's
 * address arrives in X-Forwarded-For. Trusting only Cloudflare's ranges (and the local
 * nginx hop) makes request()->ip() the visitor's, so login/registration throttles are
 * per visitor and audit logs record real addresses, while a request that reaches the
 * origin directly cannot fake its address with that header.
 *
 * Ranges from https://www.cloudflare.com/ips-v4 and /ips-v6 (checked 2026-12-12).
 */
class TrustedProxies
{
    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public const LOCAL = ['127.0.0.1', '::1'];

    /** @return list<string> */
    public static function all(): array
    {
        return [...self::LOCAL, ...self::CLOUDFLARE];
    }
}
