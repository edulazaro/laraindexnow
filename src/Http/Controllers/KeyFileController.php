<?php

namespace EduLazaro\IndexNow\Http\Controllers;

use EduLazaro\IndexNow\KeyRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves https://{host}/{key}.txt so the key does not have to be dropped into
 * the public directory by hand, and so multi domain applications can answer
 * with a different key per host.
 */
class KeyFileController
{
    /**
     * Serve the key file belonging to the host being requested.
     *
     * @param Request $request
     * @param string $key
     * @param KeyRepository $keys
     * @return Response
     */
    public function __invoke(Request $request, string $key, KeyRepository $keys): Response
    {
        $expected = $keys->forHost($request->getHost());

        abort_if(! $expected || ! hash_equals($expected, $key), 404);

        // Built directly rather than through the response() helper: that helper
        // resolves the ResponseFactory, which drags in the Redirector and the
        // session store. A static text file has no business booting any of it.
        return new Response($expected, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
