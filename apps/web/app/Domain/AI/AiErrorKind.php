<?php

declare(strict_types=1);


namespace App\Domain\AI;

enum AiErrorKind: string
{
    case Auth = 'auth';                    // 401 / 403
    case ModelNotFound = 'model_not_found';// 404
    case RateLimited = 'rate_limited';     // 429
    case Upstream = 'upstream';            // 5xx
    case Unavailable = 'unavailable';      // connection / timeout
    case BadRequest = 'bad_request';       // other 4xx
    case SchemaInvalid = 'schema_invalid'; // output failed JSON/schema validation
    case PolicyDenied = 'policy_denied';   // data classification forbids this provider
    case NotConfigured = 'not_configured';

    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 401, $status === 403 => self::Auth,
            $status === 404 => self::ModelNotFound,
            $status === 429 => self::RateLimited,
            $status >= 500 => self::Upstream,
            default => self::BadRequest,
        };
    }

    /** Whether trying the fallback model makes sense (spec 11.3, 18.2). */
    public function fallbackWorthTrying(): bool
    {
        return $this !== self::BadRequest;
    }
}
