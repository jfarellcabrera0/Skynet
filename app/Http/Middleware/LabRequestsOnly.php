<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the model lab's direct tool endpoints, which run tools without the
 * brain:
 *
 * - A POST must be exactly `application/json`. A web page can't send that
 *   cross-site without a CORS preflight, and the app answers none for these
 *   paths, so a malicious page can't fire a form at localhost to write
 *   notes. The MIME type is compared exactly: isJson() would also accept a
 *   "simple" `text/plain; x=/json`, which needs no preflight.
 * - Browsers that mark the request cross-site (Sec-Fetch-Site) are refused.
 * - The Host must be a known local name, which stops DNS rebinding.
 */
class LabRequestsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array(strtolower($request->getHost()), self::allowedHosts(), true)) {
            return response()->json(['error' => 'forbidden_host'], 403);
        }

        if ($request->headers->get('Sec-Fetch-Site') === 'cross-site') {
            return response()->json(['error' => 'cross_site'], 403);
        }

        if ($request->isMethod('POST') && self::mimeType($request) !== 'application/json') {
            return response()->json(['error' => 'json_required'], 415);
        }

        return $next($request);
    }

    private static function mimeType(Request $request): string
    {
        return strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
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
