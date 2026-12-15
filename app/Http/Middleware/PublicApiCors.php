<?php

namespace App\Http\Middleware;

use App\Services\PublicApiOrigins;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for the public tenant API (`/api/v1/*`), decided per agency rather than from a global list.
 * A browser request from an origin the agency hasn't allowed is refused outright (so a form on an
 * unknown site can't submit), and allowed origins get an exact-match `Access-Control-Allow-Origin`.
 * Requests with no Origin header (servers, Postman, a site's own backend) are not browser-origin
 * traffic and pass through to the usual throttling and validation.
 */
class PublicApiCors
{
    public function __construct(private PublicApiOrigins $origins) {}

    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        if ($origin === null || ! $request->is('api/v1/*')) {
            return $next($request);
        }

        if (! $this->origins->allows($request, $origin)) {
            return response()->json(['message' => 'This website is not allowed to use the API.'], Response::HTTP_FORBIDDEN)
                ->header('Vary', 'Origin');
        }

        if ($request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method')) {
            return $this->withOrigin(response()->noContent(), $origin)
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Requested-With')
                ->header('Access-Control-Max-Age', '600');
        }

        return $this->withOrigin($next($request), $origin);
    }

    private function withOrigin(Response $response, string $origin): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Vary', 'Origin', false);

        return $response;
    }
}
