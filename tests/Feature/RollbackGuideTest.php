<?php

namespace Tests\Feature;

use App\Models\JoinedRoom;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 退回舊版的步驟(deployment/README.md 第 6 節〈退回舊版〉):SQL 直接從手冊抽出來跑,
 * 手冊寫的就是這裡驗的(決策 13vsz-8a)。
 */
class RollbackGuideTest extends TestCase
{
    use RefreshDatabase;

    private function guide(): string
    {
        return Str::after(file_get_contents(base_path('deployment/README.md')), '### 退回舊版');
    }

    /** @return list<string> 手冊裡第幾段 SQL(0 = 寫回舊欄位,1 = 核對)的每一句 */
    private function sql(int $block): array
    {
        preg_match_all('/```sql\n(.*?)```/s', $this->guide(), $blocks);

        return array_values(array_filter(array_map('trim', explode(';', $blocks[1][$block] ?? ''))));
    }

    private function writeBack(): void
    {
        foreach ($this->sql(0) as $statement) {
            DB::update($statement);
        }
    }

    /** @return int 核對查到幾列 */
    private function mismatches(): int
    {
        $this->assertCount(2, $this->sql(1), '帳號與人數各核對一句');

        return array_sum(array_map(fn (string $query) => count(DB::select($query)), $this->sql(1)));
    }

    public function test_the_write_back_gives_each_account_its_most_recent_room_and_the_check_passes(): void
    {
        $older = MessageRoom::factory()->create(['last_message_at' => now()->subHour()]);
        $newer = MessageRoom::factory()->create(['last_message_at' => now()]);
        $both = User::factory()->joined($older, $newer)->create();
        $one = User::factory()->joined($older)->create();
        $none = User::factory()->create(['current_room_id' => $older->id]);

        $this->writeBack();

        $this->assertSame(0, $this->mismatches());
        $this->assertSame([$newer->id, $older->id, null], array_map(
            fn (User $user) => $user->fresh()->current_room_id, [$both, $one, $none]
        ));
        $this->assertSame([1, 1], [$older->fresh()->user_count, $newer->fresh()->user_count]);
    }

    /** 寫回之後新版還在跑的話,離開與第一次進房都會讓舊欄位過時:核對要查得出來,重做一次要能修好 */
    public function test_the_check_notices_anyone_who_left_or_joined_after_the_write_back(): void
    {
        $a = MessageRoom::factory()->create(['last_message_at' => now()]);
        $b = MessageRoom::factory()->create(['last_message_at' => now()->subHour()]);
        $leaver = User::factory()->joined($a, $b)->create();
        $this->writeBack();
        $this->assertSame(0, $this->mismatches());

        $this->actingAs($leaver->fresh())->deleteJson(route('joined-rooms.destroy', $a))->assertNoContent();
        $this->assertNull($leaver->fresh()->current_room_id, '新版只會清掉,不會改指剩下那間');
        $this->assertGreaterThan(0, $this->mismatches());

        $this->writeBack();
        $this->assertSame(0, $this->mismatches());
        $this->assertSame($b->id, $leaver->fresh()->current_room_id);
        $this->assertSame([0, 1], [$a->fresh()->user_count, $b->fresh()->user_count]);

        $newcomer = User::factory()->create();
        JoinedRoom::join($newcomer->id, $a->id);
        $this->assertGreaterThan(0, $this->mismatches());
    }

    /**
     * 寫回之前要先停掉會寫資料庫的兩個容器:收請求的,與跑排程(到期清房)的;到部署舊版之前都不再啟動。
     */
    public function test_the_new_version_is_stopped_before_the_write_back_and_until_the_old_one_is_deployed(): void
    {
        $guide = $this->guide();
        $steps = array_map(fn (string $text) => strpos($guide, $text), [
            'docker stop pgcs-backend pgcs-queue', 'UPDATE users', 'WHERE j.id IS NULL', '`deployment/deploy.sh`',
        ]);

        $this->assertNotContains(false, $steps, '四個步驟手冊都要有');
        $sorted = $steps;
        sort($sorted);
        $this->assertSame($sorted, $steps, '停掉 → 寫回 → 核對 → 部署');

        $compose = file_get_contents(base_path('deployment/docker/docker-compose.yml'));
        $this->assertStringContainsString('container_name: pgcs-backend', $compose);
        $this->assertStringContainsString('container_name: pgcs-queue', $compose);
    }
}
