<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Data\Access\AccessContext;
use App\Services\Access\AccessOriginResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ValidateAccessOrigin
{
    public function __construct(private AccessOriginResolver $resolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = $this->resolver->resolve($request);
        if ($context === null) {
            return response()->json(
                ['message' => 'Invalid request origin.'],
                $this->resolver->resolveHost($request) === null ? Response::HTTP_BAD_REQUEST : Response::HTTP_FORBIDDEN,
            );
        }

        $request->attributes->set(AccessContext::class, $context);
        config()->set('session.domain', null);
        config()->set('session.secure', $context->secure);
        config()->set('sanctum.stateful', [$context->host]);

        return $next($request);
    }
}
