<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * 把正式資料從 MySQL 逐表複製到已經建好表、還是空的 PostgreSQL,再逐表核對筆數(決策 15vsz-2e、2f)。
 * 步驟見 deployment/README.md 第 7 節。
 *
 * - 登入狀態(sessions)照搬;背景工作(jobs)還有就拒絕動手;暫存(cache、cache_locks)不搬(15vsz-2f)。
 * - migrations 不搬:目標的那一張由這一版自己的 migrate 寫好。
 * - 兩邊的表或欄位對不上、目標已經有資料,都在寫入任何一筆之前停手。
 */
class MoveFromMysql extends Command
{
    protected $signature = 'db:move-from-mysql
        {--from= : 來源連線(預設是這個環境的預設連線,也就是舊設定檔裡的 MySQL)}
        {--to=move_to : 目標連線(config/database.php 的 move_to,讀 MOVE_TO_* 環境變數)}';

    protected $description = '把 MySQL 的資料逐表複製到 PostgreSQL 並逐表核對筆數';

    private const NOT_COPIED = ['migrations', 'cache', 'cache_locks'];

    private const CHUNK = 500;

    public function handle(): int
    {
        $from = DB::connection($this->option('from') ?: config('database.default'));
        $to = DB::connection($this->option('to'));

        $tables = $this->tablesToCopy($from, $to);
        if ($tables === null) {
            return self::FAILURE;
        }

        $queued = $from->table('jobs')->count();
        if ($queued > 0) {
            $this->error("背景工作還有 {$queued} 筆沒做完(jobs 表)。等它清空再搬,才不會重發或漏發;什麼都沒有寫。");

            return self::FAILURE;
        }

        $filled = array_values(array_filter($tables, fn (string $table) => $to->table($table)->exists()));
        if ($filled !== []) {
            $this->error('目標資料庫已經有資料('.implode('、', $filled).')。要搬進一個剛建好表、還是空的資料庫;什麼都沒有寫。');

            return self::FAILURE;
        }

        // 來源在同一個交易裡讀完:複製與逐表核對看到的是同一個時間點的資料(決策 15vsz-2e)
        $from->beginTransaction();
        try {
            $to->transaction(function () use ($from, $to, $tables) {
                $to->statement('SET LOCAL session_replication_role = replica');
                foreach ($tables as $table) {
                    $this->copy($from, $to, $table);
                }
            });
            $mismatched = $this->verify($from, $to, $tables);
        } finally {
            $from->rollBack();
        }

        if ($mismatched !== []) {
            $this->error('筆數對不上:'.implode('、', $mismatched).'。不要開站,照部署手冊出錯那一段處理。');

            return self::FAILURE;
        }

        $this->info('全部對上了。');

        return self::SUCCESS;
    }

    /** @return list<string>|null 要搬的表;兩邊對不上就印出哪裡不同、回 null */
    private function tablesToCopy(Connection $from, Connection $to): ?array
    {
        $names = fn (Connection $c) => array_values(array_diff(
            array_map(fn (array $t) => $t['name'], $c->getSchemaBuilder()->getTables()), self::NOT_COPIED
        ));
        $source = $names($from);
        $target = $names($to);
        $problems = [];
        foreach (array_diff($source, $target) as $table) {
            $problems[] = "{$table}:只有來源有";
        }
        foreach (array_diff($target, $source) as $table) {
            $problems[] = "{$table}:只有目標有";
        }
        foreach (array_intersect($source, $target) as $table) {
            $a = $from->getSchemaBuilder()->getColumnListing($table);
            $b = $to->getSchemaBuilder()->getColumnListing($table);
            $diff = array_merge(array_diff($a, $b), array_diff($b, $a));
            if ($diff !== []) {
                $problems[] = "{$table}:欄位對不上(".implode('、', $diff).')';
            }
        }
        if ($problems !== []) {
            $this->error('兩邊的表對不上,什麼都沒有寫:');
            foreach ($problems as $problem) {
                $this->line("  {$problem}");
            }

            return null;
        }
        sort($target);

        return $target;
    }

    private function copy(Connection $from, Connection $to, string $table): void
    {
        $batch = [];
        foreach ($from->table($table)->cursor() as $row) {
            $batch[] = (array) $row;
            if (count($batch) === self::CHUNK) {
                $to->table($table)->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $to->table($table)->insert($batch);
        }

        // 流水號照抄、識別碼不變,序號要接在最大的那一個後面(決策 15vsz-2e)
        $sequence = ! $to->getSchemaBuilder()->hasColumn($table, 'id') ? null : $to->scalar('select pg_get_serial_sequence(?, ?)', [$table, 'id']);
        if ($sequence !== null) {
            $to->select('select setval(?::regclass, coalesce((select max(id) from '.$to->getQueryGrammar()->wrapTable($table).'), 0) + 1, false)', [$sequence]);
        }
    }

    /** @param list<string> $tables @return list<string> 筆數對不上的表 */
    private function verify(Connection $from, Connection $to, array $tables): array
    {
        $rows = [];
        $mismatched = [];
        foreach ($tables as $table) {
            $a = $from->table($table)->count();
            $b = $to->table($table)->count();
            $rows[] = [$table, $a, $b, $a === $b ? '對' : '不對'];
            if ($a !== $b) {
                $mismatched[] = $table;
            }
        }
        $this->table(['表', 'MySQL', 'PostgreSQL', ''], $rows);

        return $mismatched;
    }
}
