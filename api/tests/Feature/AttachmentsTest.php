<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// owner(), as_() and applicationBody() come from the other tests.

beforeEach(function () {
    Cache::flush();
    Storage::fake('attachments');
});

function upload($browser, $user, string $owner, string $bytes, string $name, array $extra = [])
{
    return $browser->post('/api/v1/attachments', $extra + ['id' => (string) Str::uuid7(), 'application_id' => $owner, 'concept_id' => null,
        'file_name' => $name, 'content' => base64_encode($bytes)], as_($user));
}

it('keeps a resume privately and gives it back only to its owner, as a download', function () {
    [$user, $browser] = owner($this);
    $job = applicationBody();
    $browser->post('/api/v1/job-applications', $job, as_($user))->assertCreated();
    $pdf = "%PDF-1.7\n1 0 obj << >> endobj\n%%EOF";
    $body = ['id' => (string) Str::uuid7()];
    $stored = upload($browser, $user, $job['id'], $pdf, '../../Meu CV<script>.PDF', $body)->assertCreated()->json('data');
    upload($browser, $user, $job['id'], $pdf, 'cv.pdf', $body)->assertOk();
    expect($stored)->toMatchArray(['file_name' => 'Meu CVscript.pdf', 'media_type' => 'application/pdf', 'size_bytes' => strlen($pdf), 'sha256' => hash('sha256', $pdf)])
        ->and($stored)->not->toHaveKey('storage_key');
    Storage::disk('attachments')->assertExists("{$user->id}/{$stored['id']}");

    $file = $browser->get("/api/v1/attachments/{$stored['id']}/file")->assertOk();
    expect($file->getContent())->toBe($pdf)
        ->and($file->headers->get('Content-Disposition'))->toStartWith('attachment; filename="Meu CVscript.pdf"')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect(array_column($browser->get("/api/v1/attachments?application_id={$job['id']}")->json('data'), 'id'))->toBe([$stored['id']]);
    $export = json_decode($browser->get('/api/v1/backup/export?format=json', as_($user))->baseResponse->getContent(), true);
    expect($export['data']['attachments'][0])->toMatchArray(['file_name' => 'Meu CVscript.pdf'])->not->toHaveKey('storage_key')->not->toHaveKey('content');

    [$intruder, $other] = owner($this);
    $other->get("/api/v1/attachments/{$stored['id']}/file")->assertNotFound();
    expect($other->get("/api/v1/attachments?application_id={$job['id']}")->json('data'))->toBe([]);
    upload($other, $intruder, $job['id'], $pdf, 'x.pdf')->assertUnprocessable()->assertJsonPath('code', 'invalid_reference');
    $other->delete("/api/v1/attachments/{$stored['id']}", as_($intruder, ['If-Match' => '"'.$stored['sync_version'].'"']))->assertNotFound();

    $browser->delete("/api/v1/attachments/{$stored['id']}", as_($user, ['If-Match' => '"'.$stored['sync_version'].'"']))->assertNoContent();
    Storage::disk('attachments')->assertMissing("{$user->id}/{$stored['id']}");
    $browser->get("/api/v1/attachments/{$stored['id']}/file")->assertNotFound();
});

it('refuses what is not really a PDF, an image or a page, and never shows a page', function () {
    [$user, $browser] = owner($this);
    $job = applicationBody();
    $browser->post('/api/v1/job-applications', $job, as_($user))->assertCreated();

    upload($browser, $user, $job['id'], "MZ\x90\x00 executable", 'cv.pdf')->assertUnprocessable()->assertJsonPath('code', 'unsupported_file');
    upload($browser, $user, $job['id'], '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.svg')->assertUnprocessable()->assertJsonPath('code', 'unsupported_file');
    upload($browser, $user, $job['id'], "%PDF-1.4\n", 'cv.html')->assertUnprocessable()->assertJsonPath('code', 'file_type_mismatch');
    upload($browser, $user, $job['id'], "%PDF-1.4\n", 'cv.exe')->assertUnprocessable()->assertJsonPath('code', 'file_type_mismatch');
    upload($browser, $user, $job['id'], str_repeat('a', 10), 'big.pdf', ['content' => '%%%'])->assertUnprocessable();
    upload($browser, $user, $job['id'], '%PDF-'.str_repeat('a', 5 * 1024 * 1024), 'big.pdf')->assertUnprocessable();
    expect(Storage::disk('attachments')->allFiles())->toBe([]);

    $page = upload($browser, $user, $job['id'], "<!DOCTYPE html><html><script>alert(document.cookie)</script></html>", 'aula.html')->assertCreated()->json('data');
    $file = $browser->get("/api/v1/attachments/{$page['id']}/file")->assertOk();
    expect($file->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($file->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and($file->headers->get('Content-Security-Policy'))->toContain('sandbox');
});
