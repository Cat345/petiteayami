<?php

namespace YOOtheme;

use YOOtheme\Http\Request;
use YOOtheme\Http\Response;

class BodyMiddleware
{
    /**
     * Handles JSON requests.
     *
     * @param Request $request
     */
    public static function parseJson($request, callable $next): Response
    {
        if (stripos($request->getHeaderLine('Content-Type'), 'application/json') === 0) {
            $body = json_decode((string) $request->getBody(), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $request->abort(400, 'Invalid JSON body.');
            }

            $request = $request->withParsedBody($body);
        }

        return $next($request);
    }
}
