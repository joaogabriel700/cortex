<?php

namespace App\Modules\Attachments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Daily task: removes the files of accounts that no longer exist in users (their rows went with
 * the account) and files no live attachment points at, such as an interrupted upload. Recent
 * files and folders are left alone, and nothing is removed when the list of users is not trusted.
 */
class AttachmentSweep
{
    private const GRACE_SECONDS = 3600;

    public function __invoke(): void
    {
        // Only the scheduler holds the maintenance credentials, which see every user.
        if (config('database.connections.pgsql_maintenance.password') === null) {
            return;
        }

        try {
            $db = DB::connection('pgsql_maintenance');
            // Every row of users, also accounts marked for deletion: their files stay until the row is gone.
            $userIds = $db->table('users')->pluck('id')->all();
            $liveKeys = $db->table('attachments')->whereNull('deleted_at')->pluck('storage_key')->all();
        } catch (\Throwable $error) {
            // A failed read could look like "no users": stop without removing anything.
            Log::warning('attachment sweep skipped', ['reason' => $error::class]);

            return;
        }

        $this->sweep($userIds, $liveKeys);
    }

    /** @return int files removed */
    public function sweep(array $userIds, array $liveKeys, ?int $now = null): int
    {
        // No users, or anything that is not an id, means the read went wrong: remove nothing.
        if ($userIds === [] || array_filter($userIds, fn (mixed $id) => ! is_string($id) || ! Str::isUuid($id)) !== []) {
            return 0;
        }

        $disk = Storage::disk('attachments');
        $users = array_flip(array_map('strtolower', $userIds));
        $live = array_flip($liveKeys);
        $now ??= time();
        $old = fn (int $time) => $time < $now - self::GRACE_SECONDS;
        $removed = 0;

        foreach ($disk->directories() as $directory) {
            if (! isset($users[strtolower($directory)])) {
                // Only an id-named folder, quiet for the grace period (the folder and every file in it).
                $files = $disk->allFiles($directory);

                if (Str::isUuid($directory) && $old(filemtime($disk->path($directory)) ?: $now)
                    && array_filter($files, fn (string $file) => ! $old($disk->lastModified($file))) === []) {
                    $removed += count($files);
                    $disk->deleteDirectory($directory);
                }

                continue;
            }

            foreach ($disk->files($directory) as $file) {
                if (! isset($live[$file]) && $old($disk->lastModified($file))) {
                    $disk->delete($file);
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
