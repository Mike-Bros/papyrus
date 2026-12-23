<?php

namespace App\Http\Controllers;

use App\Profiling\Exposition;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The profiling metrics in Prometheus text format.
 *
 * Answers 404 unless PAPYRUS_PROFILING is true and PAPYRUS_PROFILING_TOKEN is set, so a default
 * install has no endpoint at all. With both set it needs that token as a bearer token. Registered
 * outside every middleware group, like `/ready`, so a scrape writes no session row.
 */
final class MetricsController extends Controller
{
    public function __invoke(Request $request, Exposition $exposition): Response
    {
        $token = (string) config('papyrus.profiling.token', '');

        if (! (bool) config('papyrus.profiling.enabled', false) || $token === '') {
            abort(404);
        }

        $offered = $request->bearerToken();

        if (! is_string($offered) || ! hash_equals($token, $offered)) {
            return response('Unauthorized.', 401, [
                'WWW-Authenticate' => 'Bearer',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response($exposition->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
