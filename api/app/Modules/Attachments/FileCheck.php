<?php

namespace App\Modules\Attachments;

use App\Support\Http\ProblemException;

/**
 * What a file is comes from its bytes, never from its name: PDF, PNG, JPEG, WebP, GIF or an HTML
 * page. Anything else (SVG, executables, archives, scripts) is refused. The name only keeps
 * safe characters and an extension that matches the content.
 */
class FileCheck
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const EXTENSIONS = [
        'application/pdf' => ['pdf'], 'image/png' => ['png'], 'image/jpeg' => ['jpg', 'jpeg'],
        'image/webp' => ['webp'], 'image/gif' => ['gif'], 'text/html' => ['html', 'htm'],
    ];

    public static function mediaType(string $bytes): string
    {
        $start = substr($bytes, 0, 16);
        $text = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', substr($bytes, 0, 512)) ?? '');

        return match (true) {
            str_starts_with($start, '%PDF-') => 'application/pdf',
            str_starts_with($start, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($start, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($start, 'RIFF') && substr($start, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($start, 'GIF87a') || str_starts_with($start, 'GIF89a') => 'image/gif',
            preg_match('/^<(!doctype\s+html|html)[\s>]/i', $text) === 1 && ! str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8') => 'text/html',
            default => throw new ProblemException('unsupported_file', 422),
        };
    }

    /** "../../Meu CV<script>.PDF" becomes "Meu CVscript.pdf"; the extension must fit the content. */
    public static function name(string $name, string $mediaType): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[\x00-\x1F\x7F"<>:\/\\\\|?*;%`$]/u', '', mb_scrub($base, 'UTF-8')) ?? '';
        $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '', " .\t");
        $dot = strrpos($base, '.');
        [$stem, $extension] = $dot === false ? [$base, ''] : [substr($base, 0, $dot), strtolower(substr($base, $dot + 1))];
        $allowed = self::EXTENSIONS[$mediaType];

        if ($extension !== '' && ! in_array($extension, $allowed, true)) {
            throw new ProblemException('file_type_mismatch', 422);
        }

        $stem = mb_substr(trim($stem, " .\t"), 0, 120);

        return ($stem === '' ? 'arquivo' : $stem).'.'.($extension === '' ? $allowed[0] : $extension);
    }
}
