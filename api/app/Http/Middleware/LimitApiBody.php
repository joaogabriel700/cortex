<?php

namespace App\Http\Middleware;

use App\Support\Http\ProblemException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bodies of /api/v1: JSON only and at most 64 KB. The routes of the contract that accept more
 * (sync, imports, restore) must declare their own limit when they are built.
 */
class LimitApiBody
{
    public const MAX_BYTES = 65536;

    /** A concept with its note and flashcards at their limits; the web server has the same limit. */
    public const MAX_CONCEPT_BYTES = 1024 * 1024;

    /** The two routes that receive a statement file; the web server has the same limit. */
    public const MAX_IMPORT_BYTES = 6 * 1024 * 1024;

    /** An attachment of 5 MiB in base64, with its JSON; the web server has the same limit. */
    public const MAX_ATTACHMENT_BYTES = 7 * 1024 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*') || $request->isMethodSafe()) {
            return $next($request);
        }

        $max = match (true) {
            $request->is('api/v1/imports', 'api/v1/imports/inspect', 'api/v1/imports/sheet', 'api/v1/imports/sheet/inspect') => self::MAX_IMPORT_BYTES,
            $request->is('api/v1/attachments') => self::MAX_ATTACHMENT_BYTES,
            $request->is('api/v1/concepts', 'api/v1/concepts/*') => self::MAX_CONCEPT_BYTES,
            default => self::MAX_BYTES,
        };
        $declared = (int) $request->headers->get('Content-Length', '0');

        if ($declared > $max) {
            throw new ProblemException('payload_too_large', 413);
        }

        $length = strlen((string) $request->getContent());

        if ($length > $max) {
            throw new ProblemException('payload_too_large', 413);
        }

        // PHP does not expose multipart bodies as content, hence the declared length too.
        if ($declared > 0 || $length > 0) {
            $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

            if ($type !== 'application/json') {
                throw new ProblemException('unsupported_media_type', 415);
            }
        }

        return $next($request);
    }
}
