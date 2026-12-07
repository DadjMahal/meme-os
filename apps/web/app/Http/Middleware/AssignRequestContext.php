<?php

declare(strict_types=1);


namespace App\Http\Middleware;

use App\Domain\Identity\Role;
use App\Domain\Shared\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Must run AFTER authentication so the actor is known. Propagates X-Correlation-Id end to end. */
final class AssignRequestContext
{
    public function __construct(private readonly RequestContext $ctx)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->headers->get('X-Correlation-Id', '');
        if (Str::isUuid($incoming)) {
            $this->ctx->correlationId = $incoming;
        }

        $user = $request->user();
        if ($user !== null) {
            $this->ctx->actorId = (string) $user->getAuthIdentifier();
            $this->ctx->actorRole = (Role::tryFrom((string) ($user->role ?? '')) ?? Role::Viewer)->value;
        }

        Log::withContext(['correlation_id' => $this->ctx->correlationId, 'actor_id' => $this->ctx->actorId]);

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $this->ctx->correlationId);

        return $response;
    }
}
