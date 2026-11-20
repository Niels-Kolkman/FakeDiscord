<?php

namespace Tests\Feature\Channels;

use App\Models\Channel;
use App\Models\ChannelPermissionOverride;
use App\Models\ChannelRead;
use App\Models\Invite;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\NotificationMute;
use App\Models\Reaction;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The data migration deletes old voice channels and every row that points
 * at them, with or without SQLite foreign key enforcement, and leaves the
 * text channels alone.
 *
 * Runs against a temp SQLite file (like EveryonePermissionsBackfillTest),
 * because it rolls back and re-runs a migration.
 */
class DeleteVoiceChannelsMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_11_20_000001_delete_voice_channels.php';

    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fakediscord-voice-'.uniqid('', true).'.sqlite';
        touch($this->databasePath);

        config()->set('database.connections.sqlite.database', $this->databasePath);
        DB::purge('sqlite');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        @unlink($this->databasePath);

        parent::tearDown();
    }

    public function test_voice_channels_and_their_rows_are_deleted(): void
    {
        $this->migrateWithVoiceChannels(foreignKeys: true);
    }

    public function test_no_orphans_are_left_without_foreign_key_enforcement(): void
    {
        $this->migrateWithVoiceChannels(foreignKeys: false);
    }

    public function test_a_database_without_voice_channels_migrates_unchanged(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true])->assertSuccessful();

        $text = Channel::factory()->create();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame([$text->id], Channel::pluck('id')->all());
    }

    private function migrateWithVoiceChannels(bool $foreignKeys): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true])->assertSuccessful();

        $server = Server::factory()->create();
        $user = User::factory()->create();
        $text = Channel::factory()->create(['server_id' => $server->id, 'name' => 'general']);
        $voice = Channel::factory()->create(['server_id' => $server->id, 'name' => 'Voice Lounge', 'type' => 'voice', 'topic' => null]);

        foreach ([$text, $voice] as $channel) {
            ChannelPermissionOverride::factory()->create(['channel_id' => $channel->id]);
            ChannelRead::factory()->create(['user_id' => $user->id, 'channel_id' => $channel->id]);
            NotificationMute::factory()->forChannel($channel)->create(['user_id' => $user->id]);
        }
        $voiceInvite = Invite::factory()->create(['server_id' => $server->id, 'channel_id' => $voice->id]);
        $textInvite = Invite::factory()->create(['server_id' => $server->id, 'channel_id' => $text->id]);

        // Voice channels refused messages, but an old database may still have one.
        $stray = Message::factory()->inChannel($voice)->create();
        $attachment = MessageAttachment::factory()->create(['message_id' => $stray->id]);
        Storage::disk('public')->put($attachment->path, 'png');
        Reaction::factory()->create(['message_id' => $stray->id, 'user_id' => $user->id]);
        $reply = Message::factory()->inChannel($text)->create(['reply_to_id' => $stray->id]);
        $kept = Message::factory()->inChannel($text)->create();

        config()->set('database.connections.sqlite.foreign_key_constraints', $foreignKeys);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame([$text->id], Channel::pluck('id')->all());
        foreach (['channel_permission_overrides', 'channel_reads', 'notification_mutes'] as $table) {
            $this->assertSame([$text->id], DB::table($table)->pluck('channel_id')->map(fn ($id) => (int) $id)->all(), $table);
        }
        $this->assertNull($voiceInvite->fresh()?->channel_id);
        $this->assertSame($text->id, $textInvite->fresh()?->channel_id);

        $this->assertNull(Message::withTrashed()->find($stray->id));
        $this->assertSame(0, DB::table('message_attachments')->count());
        $this->assertSame(0, DB::table('reactions')->count());
        Storage::disk('public')->assertMissing($attachment->path);
        $this->assertNull($reply->fresh()?->reply_to_id);
        $this->assertNotNull($kept->fresh());
    }
}
