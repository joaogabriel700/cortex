<?php

namespace App\Http\Controllers;

use App\Modules\Attachments\AttachmentWriter;
use App\Modules\Attachments\FileCheck;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Files of a job application or a concept. They live in the private "attachments" disk (inside
 * the app_files volume), are sent only to their owner and always as a download: an HTML page
 * is never shown by the app.
 */
class AttachmentController extends Controller
{
    public function __construct(private readonly AttachmentWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $owner = AttachmentWriter::owner(array_map(fn ($v) => is_string($v) && Str::isUuid($v) ? $v : null, $request->only(['application_id', 'concept_id'])))
            ?? throw Fields::failure([['application_id', 'required']]);

        return response()->json(['data' => DB::table('attachments')->where('user_id', $request->user()->id)->where($owner[1], $owner[2])
            ->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->get()->map($this->writer->toArray(...))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $input = Fields::check($request->json()->all(), [
            'id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v, 7) ? null : 'uuid',
            'application_id' => Values::nullableUuid(),
            'concept_id' => Values::nullableUuid(),
            'file_name' => fn (mixed $v): ?string => is_string($v) && $v !== '' && mb_strlen($v) <= 255 ? null : 'invalid',
            'content' => fn (mixed $v): ?string => is_string($v) && $v !== '' && strlen($v) <= intdiv(FileCheck::MAX_BYTES + 2, 3) * 4 ? null : 'invalid',
        ]);
        $id = strtolower($input['id']);

        // A repeat of the same id answers what was stored.
        if ($row = DB::table('attachments')->where('user_id', $userId)->where('id', $id)->first()) {
            return $row->deleted_at === null ? $this->record($row, 200) : throw new ProblemException('write_rejected', 409);
        }

        $bytes = base64_decode($input['content'], true);

        if ($bytes === false || $bytes === '' || strlen($bytes) > FileCheck::MAX_BYTES) {
            throw Fields::failure([['content', $bytes === false || $bytes === '' ? 'invalid' : 'max']]);
        }

        $type = FileCheck::mediaType($bytes);
        // A new key for every try: two requests with the same id never write or remove each other's file.
        $key = "{$userId}/".Str::uuid7();
        $disk = Storage::disk('attachments');
        $disk->put($key, $bytes);

        try {
            [$row, $created] = $this->writer->create($userId, [
                'id' => $id, 'application_id' => $input['application_id'], 'concept_id' => $input['concept_id'],
                'file_name' => FileCheck::name($input['file_name'], $type), 'media_type' => $type, 'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes), 'storage_key' => $key,
            ]);
        } catch (\Throwable $error) {
            $disk->delete($key);
            throw $error;
        }

        if (! $created) {
            // The same id was stored meanwhile: keep that one, drop this copy.
            $disk->delete($key);
        }

        return $this->record($row, $created ? 201 : 200);
    }

    public function download(Request $request, string $id): Response
    {
        $row = DB::table('attachments')->where('user_id', $request->user()->id)->where('id', strtolower($id))->whereNull('deleted_at')->first()
            ?? throw new ProblemException('not_found', 404);
        $bytes = Storage::disk('attachments')->get($row->storage_key) ?? throw new ProblemException('not_found', 404);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $row->file_name);

        return response($bytes, 200, [
            // An HTML page goes as plain bytes: no browser may render it from here.
            'Content-Type' => $row->media_type === 'text/html' ? 'application/octet-stream' : $row->media_type,
            'Content-Disposition' => "attachment; filename=\"{$ascii}\"; filename*=UTF-8''".rawurlencode($row->file_name),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $userId = $request->user()->id;
        $row = Str::isUuid($id) ? DB::table('attachments')->where('user_id', $userId)->where('id', strtolower($id))->whereNull('deleted_at')->first() : null;
        $row ?? throw new ProblemException('not_found', 404);
        $this->writer->delete($userId, $row->id, $request->headers->get('If-Match'));
        Storage::disk('attachments')->delete($row->storage_key);

        return response()->noContent();
    }

    private function record(object $row, int $status): JsonResponse
    {
        return response()->json(['data' => $this->writer->toArray($row)], $status, ['ETag' => $this->writer->etag($row)]);
    }
}
