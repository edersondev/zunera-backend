<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Data\Access\AccessContext;
use Illuminate\Http\Request;

final readonly class AccessOriginResolver
{
    public function __construct(private ActiveTunnelOriginStore $store) {}

    public function resolve(Request $request): ?AccessContext
    {
        $context = $this->resolveHost($request);
        if ($context === null) {
            return null;
        }

        if ($request->is('api/*') || $request->is('sanctum/csrf-cookie')) {
            foreach (['Origin', 'Referer'] as $header) {
                $value = trim((string) $request->headers->get($header));
                if ($value === '') {
                    continue;
                }

                $parts = parse_url($value);
                if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
                    return null;
                }

                $headerOrigin = strtolower($parts['scheme']).'://'.strtolower($parts['host']);
                if (isset($parts['port'])) {
                    $headerOrigin .= ':'.$parts['port'];
                }

                if ($headerOrigin !== $context->origin
                    || isset($parts['user'])
                    || isset($parts['pass'])
                    || ($header === 'Origin' && (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])))) {
                    return null;
                }
            }
        }

        return $context;
    }

    public function resolveHost(Request $request): ?AccessContext
    {
        $listener = (string) $request->server('ACCESS_LISTENER', 'local');
        $origin = $request->getSchemeAndHttpHost();
        $host = $request->httpHost();
        $localOrigins = config('access.local_origins', []);
        $appUrl = rtrim((string) config('app.url', ''), '/');

        if (str_starts_with($appUrl, 'http://')) {
            $localOrigins[] = $appUrl;
        }

        if ($listener === 'local' && in_array($origin, $localOrigins, true)) {
            $context = new AccessContext('local', $origin, $host, false);
        } elseif ($listener === 'tunnel' && $origin === $this->store->current()) {
            $context = new AccessContext('external', $origin, $host, true);
        } else {
            return null;
        }

        return $context;
    }
}
