<?php

/*
| 文字與檔案的上限與保留期(決策 2vsz-2b、2vsz-2i、2vsz-2j)。數字之後可調。
*/
return [
    // 上傳檔放在哪個磁碟(config/filesystems.php);正式站那個目錄是主機掛進來的(deployment/docker/docker-compose.yml)
    'disk' => 'uploads',

    // 單檔上限,KB(Laravel 的 max 規則對檔案用 KB)
    'max_file_kilobytes' => 50 * 1024,

    // 全站上傳總量,位元組;滿了暫停上傳,直到舊檔到期清出空間
    'total_bytes' => (int) env('UPLOADS_TOTAL_BYTES', 5 * 1024 * 1024 * 1024),

    // 一則文字最多幾個字元
    'max_text_characters' => 50_000,

    // 文字與檔案留幾天
    'content_retention_days' => 2,

    // 房間幾天沒有新內容就刪
    'room_idle_days' => 30,
];
