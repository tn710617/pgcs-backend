<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * 產生擁有者密碼的雜湊,貼進環境設定的 OWNER_PASSWORD_HASH(決策 2vsz-2c)。
 */
class OwnerHashPassword extends Command
{
    protected $signature = 'owner:hash-password {--password= : 直接給密碼(會留在 shell 歷史裡,平常不要用)}';

    protected $description = '產生擁有者密碼雜湊,貼進環境設定的 OWNER_PASSWORD_HASH';

    public function handle(): int
    {
        $password = $this->option('password');

        if ($password === null) {
            $password = (string) $this->secret('擁有者密碼');

            if ($password !== (string) $this->secret('再輸入一次')) {
                $this->error('兩次輸入不一樣。');

                return self::FAILURE;
            }
        }

        if ($password === '') {
            $this->error('密碼不能是空的。');

            return self::FAILURE;
        }

        $this->line('把下面這一行貼進環境設定(單引號要留著,雜湊裡的 $ 才不會被當成變數):');
        $this->line("OWNER_PASSWORD_HASH='".Hash::make($password)."'");

        return self::SUCCESS;
    }
}
