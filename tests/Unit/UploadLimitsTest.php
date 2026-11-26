<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 單檔 50MB 要一路過得了後端的 nginx 與 PHP(決策 2vsz-2i)。
 * 前端代轉那一層的上限在前端 repo 的 next.config.ts。
 */
class UploadLimitsTest extends TestCase
{
    private const FIFTY_MB = 50 * 1024 * 1024;

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function bytes(string $size): int
    {
        $size = trim($size);
        $unit = strtoupper(substr($size, -1));
        $n = (int) $size;

        return match ($unit) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }

    public function test_nginx_accepts_request_bodies_of_at_least_50mb(): void
    {
        $conf = file_get_contents($this->root().'/deployment/docker/nginx/default.conf');

        $this->assertMatchesRegularExpression('/^\s*client_max_body_size\s+(\S+);/m', $conf);
        preg_match('/^\s*client_max_body_size\s+(\S+);/m', $conf, $m);
        $this->assertGreaterThan(self::FIFTY_MB, self::bytes($m[1]), '要放得下 50MB 加上表單的其他部分');
    }

    public function test_the_app_image_raises_php_upload_limits_above_50mb(): void
    {
        $dockerfile = file_get_contents($this->root().'/deployment/docker/Dockerfile');

        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $this->assertMatchesRegularExpression("/{$key}\s*=\s*(\d+[KMG]?)/", $dockerfile, $key);
            preg_match("/{$key}\s*=\s*(\d+[KMG]?)/", $dockerfile, $m);
            $this->assertGreaterThan(self::FIFTY_MB, self::bytes($m[1]), $key);
        }
    }

    public function test_the_queue_container_runs_the_scheduler_so_expiry_actually_happens(): void
    {
        $conf = file_get_contents($this->root().'/deployment/docker/supervisor/supervisord.conf');

        $this->assertMatchesRegularExpression('/^command=php \/var\/www\/html\/artisan schedule:work/m', $conf);
    }
}
