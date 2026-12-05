<?php

namespace Tests\Feature;

use App\Models\JoinedRoom;
use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 搬家工具 `db:move-from-mysql`(決策 15vsz-2e、2f):逐表複製、逐表核對筆數;登入狀態照搬、背景工作清空才搬、暫存不搬。
 *
 * 這裡的來源是測試資料庫本身(也是 PostgreSQL),目標是另一個從零建好表的資料庫:測試做法裡不起 MySQL(15vsz-2j)。
 * 從真的 MySQL 8 搬到 PostgreSQL 16 那一段,在需求方在場的預演(deployment/README.md 第 7 節)量。
 */
class MoveDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private const TARGET = 'move_to';

    protected function setUp(): void
    {
        parent::setUp();

        $base = config('database.connections.pgsql');
        $name = $base['database'].'_move_to';
        config(['database.connections.move_admin' => $base, 'database.connections.'.self::TARGET => ['database' => $name] + $base]);
        // CREATE DATABASE 不能在交易裡跑,而預設連線正包在 RefreshDatabase 的交易裡:另開一條連線建
        if (DB::connection('move_admin')->scalar('select count(*) from pg_database where datname = ?', [$name]) === 0) {
            DB::connection('move_admin')->statement("CREATE DATABASE \"{$name}\"");
        }
        DB::purge(self::TARGET);
        $this->artisan('migrate:fresh', ['--database' => self::TARGET, '--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge(self::TARGET);
        DB::purge('move_admin');
        parent::tearDown();
    }

    private function target(): Connection
    {
        return DB::connection(self::TARGET);
    }

    private function move()
    {
        return $this->artisan('db:move-from-mysql', ['--from' => 'pgsql', '--to' => self::TARGET]);
    }

    /** 帳號、passkey、房間、訊息、推播訂閱、登入狀態、已加入的房間(流水號)都有 */
    private function seedProduction(): void
    {
        $owner = User::factory()->owner()->create();
        $rooms = MessageRoom::factory()->count(2)->create();
        $mates = User::factory()->count(2)->joined(...$rooms)->create();
        JoinedRoom::join($owner->id, $rooms[0]->id);
        Message::factory()->count(3)->create(['user_id' => $mates[0]->id, 'message_room_id' => $rooms[0]->id]);
        DB::table('passkeys')->insert([
            'id' => (string) Str::ulid(), 'user_id' => $owner->id, 'name' => 'Mac', 'credential_id' => 'cred',
            'credential_hash' => hash('sha256', 'cred'), 'public_key' => 'PEM', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('push_subscriptions')->insert([
            'id' => (string) Str::ulid(), 'user_id' => $mates[1]->id, 'endpoint' => 'https://push.example/1',
            'endpoint_hash' => hash('sha256', 'https://push.example/1'), 'p256dh' => 'k', 'auth' => 'a',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $owner->id, 'payload' => base64_encode('登入中'), 'last_activity' => time(),
        ]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'boom']);
        DB::table('cache')->insert(['key' => '暫存', 'value' => 'x', 'expiration' => time() + 60]);
    }

    public function test_every_table_is_copied_with_the_same_rows_and_ids_and_new_rows_do_not_collide(): void
    {
        $this->seedProduction();

        $this->move()->assertSuccessful();

        foreach (['users', 'passkeys', 'message_rooms', 'messages', 'push_subscriptions', 'sessions', 'joined_rooms',
            'message_room_members', 'account_links', 'room_views', 'failed_jobs', 'job_batches', 'personal_access_tokens'] as $table) {
            $key = $table === 'room_views' || $table === 'message_room_members' ? null : 'id';
            $this->assertSame(DB::table($table)->count(), $this->target()->table($table)->count(), $table);
            if ($key !== null) {
                $this->assertSame(
                    DB::table($table)->orderBy($key)->pluck($key)->all(),
                    $this->target()->table($table)->orderBy($key)->pluck($key)->all(),
                    "{$table} 的識別碼",
                );
            }
        }
        $this->assertGreaterThan(0, $this->target()->table('sessions')->count(), '登入狀態照搬');

        $user = User::query()->where('role', User::ROLE_OWNER)->value('id');
        $room = MessageRoom::query()->whereNotIn('id', JoinedRoom::query()->where('user_id', $user)->pluck('message_room_id'))->value('id');
        $newId = $this->target()->table('joined_rooms')->insertGetId([
            'user_id' => $user, 'message_room_id' => $room, 'joined_at' => now(),
        ]);
        $this->assertGreaterThan(DB::table('joined_rooms')->max('id'), $newId, '流水號接在搬過去的後面');
        $failed = $this->target()->table('failed_jobs')->insertGetId(['uuid' => (string) Str::uuid(),
            'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'boom']);
        $this->assertGreaterThan(DB::table('failed_jobs')->max('id'), $failed);
    }

    public function test_the_cache_is_not_copied(): void
    {
        $this->seedProduction();
        $this->assertGreaterThan(0, DB::table('cache')->count());

        $this->move()->assertSuccessful();

        $this->assertSame(0, $this->target()->table('cache')->count());
        $this->assertSame(0, $this->target()->table('cache_locks')->count());
    }

    public function test_it_refuses_while_background_work_is_still_queued_and_copies_nothing(): void
    {
        $this->seedProduction();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'available_at' => time(), 'created_at' => time()]);

        $this->move()->expectsOutputToContain('背景工作還有 1 筆')->assertFailed();

        $this->assertSame(0, $this->target()->table('users')->count());
    }

    public function test_it_refuses_a_target_that_already_has_data(): void
    {
        $this->seedProduction();
        $this->move()->assertSuccessful();

        $this->move()->expectsOutputToContain('目標資料庫已經有資料')->assertFailed();

        $this->assertSame(DB::table('users')->count(), $this->target()->table('users')->count());
    }

    public function test_it_refuses_when_a_table_or_column_exists_on_only_one_side(): void
    {
        $this->seedProduction();
        $this->target()->statement('ALTER TABLE users ADD COLUMN extra text');

        $this->move()->expectsOutputToContain('users')->assertFailed();

        $this->assertSame(0, $this->target()->table('users')->count());
    }
}
