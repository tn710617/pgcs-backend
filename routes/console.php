<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/**
 * Commands
 */
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/**
 * Schedules
 */
// 文字與檔案留兩天、房間 30 天沒新內容就刪(決策 2vsz-2b、2vsz-2j);每小時清一次,到期後最多多留一小時
Schedule::command('model:prune')->hourly();
