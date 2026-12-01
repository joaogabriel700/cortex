<?php

namespace App\Http\Controllers;

use App\Modules\Backup\Export;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Runs inside the tenant transaction. Nothing is stored on the server and nothing is logged. */
class BackupController extends Controller
{
    public function export(Request $request): Response
    {
        $userId = $request->user()->getAuthIdentifier();

        // A read, but it carries everything: it also names the account of the screen that asked.
        $header = (string) $request->headers->get('X-Cortex-User', '');

        if ($header === '') {
            throw Fields::failure([['X-Cortex-User', 'required']]);
        }

        if (strtolower($header) !== $userId) {
            throw new ProblemException('user_mismatch', 409);
        }

        $format = $request->query('format');

        if (! in_array($format, ['json', 'csv'], true)) {
            throw Fields::failure([['format', 'invalid']]);
        }

        [$body, $type, $name] = $format === 'json'
            ? [Export::json($userId), 'application/json', 'cortex-backup']
            : [Export::transactionsCsv($userId), 'text/csv; charset=UTF-8', 'cortex-lancamentos'];

        return new Response($body, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="'.$name.'-'.now()->format('Y-m-d').".{$format}\"",
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
