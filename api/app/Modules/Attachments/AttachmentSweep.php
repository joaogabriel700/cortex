<?php

namespace App\Modules\Attachments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Daily task: removes the files of deleted accounts (their rows went with the account) and files
 * no live attachment points at, such as an interrupted upload. Recent files are left alone.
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

        $db = DB::connection('pgsql_maintenance');
        $this->sweep($db->table('users')->pluck('id')->all(), $db->table('attachments')->whereNull('deleted_at')->pluck('storage_key')->all());
    }

    /** @return int files removed */
    public function sweep(array $userIds, array $liveKeys, ?int $now = null): int
    {
        $disk = Storage::disk('attachments');
        $users = array_flip(array_map('strtolower', $userIds));
        $live = array_flip($liveKeys);
        $now ??= time();
        $removed = 0;

        foreach ($disk->directories() as $directory) {
            if (! isset($users[strtolower($directory)])) {
                $removed += count($disk->allFiles($directory));
                $disk->deleteDirectory($directory);

                continue;
            }

            foreach ($disk->files($directory) as $file) {
                if (! isset($live[$file]) && $disk->lastModified($file) < $now - self::GRACE_SECONDS) {
                    $disk->delete($file);
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
