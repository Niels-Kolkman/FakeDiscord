<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Data only. Voice channels are gone: delete every channel of type
 * "voice" and everything that points at it.
 *
 * They are deleted rather than turned into text channels: the app never
 * let anyone post in them, so they hold nothing worth keeping, and their
 * names ("Voice Lounge") are not valid text channel names.
 *
 * Every dependent row is removed (or unlinked) by hand instead of relying
 * on ON DELETE CASCADE, so no orphans are left even where foreign keys are
 * not enforced (SQLite with DB_FOREIGN_KEYS=false). Messages are not
 * expected (sending to a voice channel was refused), but are cleaned up
 * the same way deleting a channel from its settings does. Ids are
 * collected first and handled in chunks: portable (MySQL cannot update a
 * table from a subquery on itself) and within SQLite's bound-variable limit.
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        $channelIds = DB::table('channels')->where('type', 'voice')->pluck('id')->all();

        if ($channelIds === []) {
            return;
        }

        $messageIds = [];
        foreach (array_chunk($channelIds, self::CHUNK) as $chunk) {
            array_push($messageIds, ...DB::table('messages')->whereIn('channel_id', $chunk)->pluck('id')->all());
        }

        $files = [];
        foreach (array_chunk($messageIds, self::CHUNK) as $chunk) {
            array_push($files, ...DB::table('message_attachments')->whereIn('message_id', $chunk)->get(['disk', 'path'])->all());
        }

        DB::transaction(function () use ($channelIds, $messageIds): void {
            foreach (array_chunk($messageIds, self::CHUNK) as $chunk) {
                DB::table('reactions')->whereIn('message_id', $chunk)->delete();
                DB::table('message_attachments')->whereIn('message_id', $chunk)->delete();
                DB::table('messages')->whereIn('reply_to_id', $chunk)->update(['reply_to_id' => null]);
                DB::table('messages')->whereIn('id', $chunk)->delete();
            }

            foreach (array_chunk($channelIds, self::CHUNK) as $chunk) {
                DB::table('channel_permission_overrides')->whereIn('channel_id', $chunk)->delete();
                DB::table('channel_reads')->whereIn('channel_id', $chunk)->delete();
                DB::table('notification_mutes')->whereIn('channel_id', $chunk)->delete();
                // Like deleting a channel: its invites keep working, for the server.
                DB::table('invites')->whereIn('channel_id', $chunk)->update(['channel_id' => null]);
                DB::table('channels')->whereIn('id', $chunk)->delete();
            }
        });

        // Files go once the rows are gone, like ChannelController::destroy().
        foreach ($files as $file) {
            Storage::disk($file->disk)->delete($file->path);
        }
    }

    /**
     * Nothing to undo: deleted channels cannot be brought back.
     */
    public function down(): void {}
};
