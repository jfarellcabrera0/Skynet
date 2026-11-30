<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the model lab's direct tool endpoints, which run tools without the
 * brain:
 *
 * - A POST must carry a JSON body. A web page can't send cross-site JSON
 *   without a CORS preflight, and the app answers none for these paths, so
 *   a malicious page can't fire a form at localhost to write notes.
 * - The Host must be a known local name, which stops DNS rebinding.
 */
class LabRequestsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array(strtolower($request->getHost()), self::allowedHosts(), true)) {
            return response()->json(['error' => 'forbidden_host'], 403);
        }

        if ($request->isMethod('POST') && ! $request->isJson()) {
            return response()->json(['error' => 'json_required'], 415);
        }

        return $next($request);
    }

    /** @return list<string> */
    private static function allowedHosts(): array
    {
        $hosts = ['localhost', '127.0.0.1', 'host.docker.internal'];
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($appHost) && $appHost !== '') {
            $hosts[] = strtolower($appHost);
        }

        return $hosts;
    }
}
