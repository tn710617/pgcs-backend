<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 用假的 docker / ssh 跑真正的部署腳本(決策 1vsz-2g、1vsz-2j、1vsz-2k、1vsz-2l,票 02vsz):
 * deployment/docker/post-receive.hook(主機上的 hook)、deployment/deploy.sh(本機那一道指令)、
 * deployment/image-tags.sh(兩邊都用它算這一版要哪幾個映像)。
 *
 * 每個測試建一個拋棄式 git repo,放進本 repo 的 deployment/ 副本,PATH 最前面是假的 docker 與 ssh;
 * 假的那兩支把每一次呼叫記下來,測試照紀錄斷言哪些 docker 指令跑了、哪些沒跑。
 * 這裡碰不到的:真的 docker daemon、真的正式主機與它的解密鑰匙 —— 那些在需求方在場的正式部署那一次驗。
 */
class DeploymentScriptsTest extends TestCase
{
    private string $repoRoot;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__.'/../..');
        $this->tmp = sys_get_temp_dir().'/deploy-test-'.bin2hex(random_bytes(6));
        mkdir($this->tmp.'/bin', 0777, true);
        mkdir($this->tmp.'/home', 0777, true);
        mkdir($this->tmp.'/uploads', 0777, true);
        mkdir($this->tmp.'/pgsql', 0777, true);
        $this->writeFakes();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp));
        parent::tearDown();
    }

    // ---------------------------------------------------------------- 兩條規矩(決策 1vsz-2l)

    public function test_hook_stops_before_touching_the_working_tree_or_containers_when_this_versions_image_is_missing(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->line($tags, 'PGCS_NGINX_IMAGE'), // app 映像不在主機上
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($this->line($tags, 'PGCS_APP_IMAGE'), $result['output']);
        $this->assertStringContainsString('deployment/deploy.sh', $result['output']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"), '工作目錄要停在舊版');
        $this->assertNotSame([], $this->dockerCalls());
        foreach ($this->dockerCalls() as $call) {
            $this->assertMatchesRegularExpression('/^image inspect /', $call, '映像不在時只准查映像');
        }
    }

    public function test_hook_neither_builds_images_nor_installs_packages(): void
    {
        $hook = file_get_contents($this->repoRoot.'/deployment/docker/post-receive.hook');
        $this->assertDoesNotMatchRegularExpression('/composer\s+install|compose .*build|docker\s+build/', $hook);
        $this->assertDoesNotMatchRegularExpression('/(route|view|event):cache/', $hook, '這三種快取在本機組映像時做');

        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');
        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
        ]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $calls = implode("\n", $this->dockerCalls());
        $this->assertDoesNotMatchRegularExpression('/\bbuild\b/', $calls);
        $this->assertDoesNotMatchRegularExpression('/composer/', $calls);
        $this->assertStringNotContainsString('pull', $calls);
    }

    // ---------------------------------------------------------------- post-receive.hook 其餘行為

    public function test_hook_stops_when_it_cannot_work_out_which_images_the_new_version_needs(): void
    {
        $app = $this->makeAppRepo();
        $old = $this->git($app, 'rev-parse HEAD');
        $this->git($app, 'rm -q deployment/image-tags.sh');
        $this->commitFile($app, 'marker.txt', "new\n");
        $this->git($app, "read-tree -u --reset {$old}");

        $result = $this->runHook($app, []);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertSame([], $this->dockerCalls());
    }

    public function test_hook_stops_before_touching_anything_when_the_uploads_folder_is_missing(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
            'PGCS_UPLOADS_DIR' => $this->tmp.'/no-such-dir',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($this->tmp.'/no-such-dir', $result['output']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertDirectoryDoesNotExist($this->tmp.'/no-such-dir', '不能讓 docker 以 root 身分替它建出來');
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'compose'));
    }

    public function test_hook_stops_before_touching_anything_while_the_key_is_still_the_placeholder(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
            'PGCS_ENV_KEY' => '',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'compose'));
    }

    public function test_hook_switches_to_the_new_images_decrypts_in_the_new_container_and_then_prunes_old_images(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');
        $newApp = $this->line($tags, 'PGCS_APP_IMAGE');
        $newNginx = $this->line($tags, 'PGCS_NGINX_IMAGE');
        file_put_contents($this->tmp.'/uploads/keep.txt', "upload\n");

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
            'FAKE_IMAGE_LS' => implode(' ', [
                $newApp, 'pgcs-backend-app:aaaaaaaaaaaa', 'pgcs-backend-app:latest',
                $newNginx, 'pgcs-backend-nginx:cfg-bbbbbbbbbbbb', 'pgcs-backend-nginx:latest',
                $this->line($tags, 'PGCS_POSTGRES_IMAGE'), 'pgcs-backend-postgres:cfg-dddddddddddd',
                'blog-backend-app:cfg-cccccccccccc',
            ]),
        ]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringEndsWith("Deployment completed successfully\n", $result['output']);
        $this->assertSame("new\n", file_get_contents("{$app}/marker.txt"));
        $this->assertSame("upload\n", file_get_contents($this->tmp.'/uploads/keep.txt'));
        $this->assertFileExists("{$app}/.env", '單檔掛載前 .env 要先在,不然 docker 會建成資料夾');
        $this->assertStringContainsString(
            "PGCS_APP_IMAGE={$newApp} PGCS_NGINX_IMAGE={$newNginx} PGCS_POSTGRES_IMAGE={$this->line($tags, 'PGCS_POSTGRES_IMAGE')}",
            file_get_contents($this->tmp.'/compose-env.log'),
        );

        $calls = $this->dockerCalls();
        $this->assertStringNotContainsString('cli-alpine', implode("\n", $calls));
        $up = $this->indexOfCall($calls, 'up -d');
        $decrypt = $this->indexOfCall($calls, 'exec -i pgcs-backend php artisan env:decrypt --env=production');
        $restart = $this->indexOfCall($calls, 'restart pgcs-backend pgcs-reverb pgcs-queue');
        $migrate = $this->indexOfCall($calls, 'migrate --force');
        $seed = $this->indexOfCall($calls, 'db:seed --force');
        $firstRm = $this->indexOfCall($calls, 'image rm');
        foreach (['pgcs-backend', 'pgcs-reverb', 'pgcs-queue'] as $container) {
            $cache = $this->indexOfCall($calls, "exec -i {$container} php artisan config:cache");
            $this->assertNotNull($cache, $container);
            $this->assertLessThan($cache, $decrypt);
            $this->assertLessThan($restart, $cache);
        }
        $this->assertLessThan($decrypt, $up);
        $this->assertLessThan($migrate, $restart);
        $this->assertLessThan($seed, $migrate);
        $this->assertLessThan($firstRm, $seed, '舊映像在部署成功之後才刪');
        $this->assertNotNull($this->indexOfCall($calls, 'exec pgcs-nginx nginx -s reload'));

        // 只刪這一套自己標過的舊版;:latest 與別的專案的不動(那些列給需求方,點頭才刪)
        $removed = array_values(array_filter($calls, fn ($c) => str_starts_with($c, 'image rm ')));
        sort($removed);
        $this->assertSame([
            'image rm pgcs-backend-app:aaaaaaaaaaaa', 'image rm pgcs-backend-nginx:cfg-bbbbbbbbbbbb', 'image rm pgcs-backend-postgres:cfg-dddddddddddd',
        ], $removed);
    }

    public function test_hook_keeps_old_images_when_a_step_after_the_switch_fails(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
            'FAKE_IMAGE_LS' => 'pgcs-backend-app:aaaaaaaaaaaa',
            'FAKE_EXEC_FAILS' => 'migrate',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'image rm'));
    }

    // ---------------------------------------------------------------- compose 與 hook 對得上

    public function test_compose_runs_only_images_from_the_hook_and_mounts_the_three_host_things(): void
    {
        $compose = file_get_contents($this->repoRoot.'/deployment/docker/docker-compose.yml');
        $hook = file_get_contents($this->repoRoot.'/deployment/docker/post-receive.hook');

        $this->assertStringNotContainsString('build:', $compose);
        $this->assertDoesNotMatchRegularExpression('#\.\./\.\.:/var/www/html\b#', $compose, '不再把整個專案根掛進容器當程式目錄');
        preg_match('/^UPLOADS_DIR="\$\{PGCS_UPLOADS_DIR:-([^}]+)\}"/m', $hook, $m);
        $this->assertNotEmpty($m, 'hook 要寫明上傳檔資料夾的主機路徑');
        $uploads = $m[1];
        $this->assertStringStartsNotWith('/var/www/html/PGCS-backend', $uploads, '上傳檔資料夾不能在 hook 會清的程式目錄裡');

        foreach (['app', 'queue'] as $service) {
            $block = $this->serviceBlock($compose, $service);
            $this->assertStringContainsString("{$uploads}:/var/www/html/storage/app/uploads", $block, $service);
            $this->assertStringContainsString('../../.env:/var/www/html/.env', $block, $service);
            $this->assertStringContainsString('../../storage/logs:/var/www/html/storage/logs', $block, $service);
        }
        foreach (['app', 'reverb', 'queue', 'nginx', 'postgres'] as $service) {
            $this->assertStringContainsString('pull_policy: never', $this->serviceBlock($compose, $service), $service);
        }
    }

    /** PGCS 自己一台 PostgreSQL:同一份 compose、自己的網路、不對主機開埠、資料在程式目錄外(決策 15vsz-2b、2c) */
    public function test_compose_runs_its_own_postgres_on_its_own_network_with_data_outside_the_app_folder(): void
    {
        $compose = file_get_contents($this->repoRoot.'/deployment/docker/docker-compose.yml');
        $hook = file_get_contents($this->repoRoot.'/deployment/docker/post-receive.hook');
        $postgres = $this->serviceBlock($compose, 'postgres');

        $this->assertStringContainsString('image: ${PGCS_POSTGRES_IMAGE:?', $postgres);
        $this->assertStringNotContainsString('ports:', $postgres, '不對主機開埠');
        $this->assertMatchesRegularExpression('/networks:\n\s+- pgcs_net\n/', $postgres);
        preg_match('/^PGSQL_DIR="\$\{PGCS_PGSQL_DIR:-([^}]+)\}"/m', $hook, $m);
        $this->assertSame('/var/lib/pgcs-backend/pgsql', $m[1] ?? null, 'hook 要寫明資料庫資料夾');
        $this->assertStringContainsString("{$m[1]}:/var/lib/postgresql/data", $postgres);
        foreach (['app', 'reverb', 'queue'] as $service) {
            $this->assertMatchesRegularExpression('/depends_on:\n(\s+\S.*\n)*?\s+postgres:\n\s+condition: service_healthy/', $this->serviceBlock($compose, $service), $service);
        }
        $this->assertDoesNotMatchRegularExpression('/redis/i', $compose);
        $this->assertDoesNotMatchRegularExpression('/mysql/i', $compose);

        $dockerfile = file_get_contents($this->repoRoot.'/deployment/docker/postgres/Dockerfile');
        $this->assertMatchesRegularExpression('/^FROM postgres:16(\.\d+)?(-[a-z0-9]+)?$/m', $dockerfile, '官方映像、16 版');
    }

    /** 映像裝連 PostgreSQL 的元件,沒有 MySQL 的(決策 15vsz-2j) */
    public function test_app_image_connects_to_postgres_and_has_nothing_for_mysql(): void
    {
        $dockerfile = file_get_contents($this->repoRoot.'/deployment/docker/Dockerfile');

        $this->assertMatchesRegularExpression('/install-php-extensions [^\n]*\bpdo_pgsql\b/', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/mysql|mariadb/i', $dockerfile);
    }

    public function test_hook_stops_before_touching_anything_when_the_postgres_image_is_missing(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->line($tags, 'PGCS_APP_IMAGE').' '.$this->line($tags, 'PGCS_NGINX_IMAGE'),
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($this->line($tags, 'PGCS_POSTGRES_IMAGE'), $result['output']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'compose'));
    }

    /** 切回還沒有資料庫映像的舊版時,這一支 hook 在動任何東西之前停手:要換回舊的 hook(deployment/README.md 7-4) */
    public function test_hook_stops_before_touching_anything_for_a_version_without_a_postgres_image(): void
    {
        $app = $this->makeAppRepo();
        $old = $this->git($app, 'rev-parse HEAD');
        file_put_contents("{$app}/deployment/image-tags.sh", "#!/usr/bin/env bash\necho PGCS_APP_IMAGE=pgcs-backend-app:aaaaaaaaaaaa\necho PGCS_NGINX_IMAGE=pgcs-backend-nginx:cfg-bbbbbbbbbbbb\n");
        $this->commitFile($app, 'marker.txt', "new\n");
        $this->git($app, "read-tree -u --reset {$old}");

        $result = $this->runHook($app, ['FAKE_PRESENT_IMAGES' => 'pgcs-backend-app:aaaaaaaaaaaa pgcs-backend-nginx:cfg-bbbbbbbbbbbb']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertSame([], $this->dockerCalls());
    }

    /** 資料庫資料夾不在,compose 會在別處起一個空的資料庫、migrate 建出一個空網站(決策 15vsz-2c) */
    public function test_hook_stops_before_touching_anything_when_the_database_folder_is_missing(): void
    {
        $app = $this->makePushedAppRepo();
        $tags = $this->imageTags($app, 'main');

        $result = $this->runHook($app, [
            'FAKE_PRESENT_IMAGES' => $this->allImages($tags),
            'PGCS_PGSQL_DIR' => $this->tmp.'/no-such-pgsql',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($this->tmp.'/no-such-pgsql', $result['output']);
        $this->assertSame("old\n", file_get_contents("{$app}/marker.txt"));
        $this->assertDirectoryDoesNotExist($this->tmp.'/no-such-pgsql');
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'compose'));
    }

    // ---------------------------------------------------------------- image-tags.sh

    public function test_app_image_tag_follows_the_commit_and_nginx_tag_follows_only_its_build_files(): void
    {
        $app = $this->makeAppRepo();
        $first = $this->imageTags($app);

        $this->assertMatchesRegularExpression('/^PGCS_APP_IMAGE=pgcs-backend-app:[0-9a-f]{12}$/m', $first);
        $this->assertMatchesRegularExpression('/^PGCS_NGINX_IMAGE=pgcs-backend-nginx:cfg-[0-9a-f]{12}$/m', $first);
        $this->assertMatchesRegularExpression('/^PGCS_POSTGRES_IMAGE=pgcs-backend-postgres:cfg-[0-9a-f]{12}$/m', $first);
        $this->assertSame(substr($this->git($app, 'rev-parse HEAD'), 0, 12), explode(':', $this->line($first, 'PGCS_APP_IMAGE'))[1]);

        // 只改程式:app 換標記,nginx 不換
        $this->commitFile($app, 'app/Foo.php', "<?php // changed\n");
        $second = $this->imageTags($app);
        $this->assertNotSame($this->line($first, 'PGCS_APP_IMAGE'), $this->line($second, 'PGCS_APP_IMAGE'));
        $this->assertSame($this->line($first, 'PGCS_NGINX_IMAGE'), $this->line($second, 'PGCS_NGINX_IMAGE'));
        $this->assertSame($this->line($first, 'PGCS_POSTGRES_IMAGE'), $this->line($second, 'PGCS_POSTGRES_IMAGE'));

        // 公開檔案與 nginx 設定都組進 nginx 映像
        $this->commitFile($app, 'public/robots.txt', "User-agent: *\n");
        $third = $this->imageTags($app);
        $this->assertNotSame($this->line($second, 'PGCS_NGINX_IMAGE'), $this->line($third, 'PGCS_NGINX_IMAGE'));
        $this->commitFile($app, 'deployment/docker/nginx/default.conf', "server { listen 8080; }\n");
        $this->assertNotSame($this->line($third, 'PGCS_NGINX_IMAGE'), $this->line($this->imageTags($app), 'PGCS_NGINX_IMAGE'));
        $this->assertSame($this->line($first, 'PGCS_POSTGRES_IMAGE'), $this->line($this->imageTags($app), 'PGCS_POSTGRES_IMAGE'));

        // 資料庫映像只跟著它自己的 Dockerfile
        $this->commitFile($app, 'deployment/docker/postgres/Dockerfile', "FROM postgres:16.9\n");
        $this->assertNotSame($this->line($first, 'PGCS_POSTGRES_IMAGE'), $this->line($this->imageTags($app), 'PGCS_POSTGRES_IMAGE'));
    }

    public function test_image_tags_are_computed_from_the_given_commit_not_the_working_tree(): void
    {
        $app = $this->makeAppRepo();
        $committed = $this->imageTags($app);
        file_put_contents("{$app}/deployment/docker/nginx/Dockerfile", "FROM something-else\n");

        $this->assertSame($committed, $this->imageTags($app));
    }

    // ---------------------------------------------------------------- deploy.sh

    public function test_deploy_builds_and_sends_the_app_image_skips_an_unchanged_nginx_image_then_pushes(): void
    {
        [$app, $remote] = $this->makeLocalRepoWithRemote();
        $tags = $this->imageTags($app, 'main');
        $newApp = $this->line($tags, 'PGCS_APP_IMAGE');
        $newNginx = $this->line($tags, 'PGCS_NGINX_IMAGE');

        $result = $this->runDeploy($app, ['FAKE_REMOTE_IMAGES' => $newNginx]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $calls = $this->dockerCalls();
        $build = $this->indexOfCall($calls, "build --platform linux/amd64 -f deployment/docker/Dockerfile -t {$newApp}");
        $save = $this->indexOfCall($calls, "save {$newApp}");
        $this->assertNotNull($build);
        $this->assertLessThan($save, $build);
        $this->assertStringContainsString('--build-arg PROJECT_USER_ID=', $calls[$build]);
        $this->assertNull($this->indexOfCall($calls, "save {$newNginx}"));
        $this->assertNull($this->indexOfCall($calls, 'nginx/Dockerfile'));
        $this->assertStringContainsString("{$newNginx}:主機上已經有了,映像沒變、跳過", $result['output']);
        $ssh = file_get_contents($this->tmp.'/ssh.log');
        $this->assertStringContainsString('docker load', $ssh);
        $this->assertSame($this->git($app, 'rev-parse main'), $this->git($remote, 'rev-parse main'));
        $this->assertLessThan(strpos($result['output'], '推程式'), strpos($result['output'], "{$newApp}:送上"), '映像先送、程式後推');
    }

    public function test_deploy_builds_and_sends_nginx_when_the_host_does_not_have_it(): void
    {
        [$app] = $this->makeLocalRepoWithRemote();
        $tags = $this->imageTags($app, 'main');
        $newNginx = $this->line($tags, 'PGCS_NGINX_IMAGE');

        $result = $this->runDeploy($app, ['FAKE_REMOTE_IMAGES' => '']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertNotNull($this->indexOfCall($this->dockerCalls(), "-f deployment/docker/nginx/Dockerfile -t {$newNginx}"));
        $this->assertNotNull($this->indexOfCall($this->dockerCalls(), "save {$newNginx}"));
    }

    public function test_deploy_builds_and_sends_the_postgres_image_only_when_the_host_does_not_have_it(): void
    {
        [$app] = $this->makeLocalRepoWithRemote();
        $tags = $this->imageTags($app, 'main');
        $postgres = $this->line($tags, 'PGCS_POSTGRES_IMAGE');

        $result = $this->runDeploy($app, ['FAKE_REMOTE_IMAGES' => $this->line($tags, 'PGCS_NGINX_IMAGE')]);
        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertNotNull($this->indexOfCall($this->dockerCalls(), "build --platform linux/amd64 -f deployment/docker/postgres/Dockerfile -t {$postgres}"));
        $this->assertNotNull($this->indexOfCall($this->dockerCalls(), "save {$postgres}"));

        unlink($this->tmp.'/docker.log');
        $this->commitFile($app, 'app/Bar.php', "<?php // again\n");
        $result = $this->runDeploy($app, ['FAKE_REMOTE_IMAGES' => $this->allImages($tags)]);
        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'postgres/Dockerfile'));
        $this->assertStringContainsString("{$postgres}:主機上已經有了", $result['output']);
    }

    /** 搬家要先把映像送上去、還不換版(決策 15vsz-2e):多送一個連得上兩種資料庫的搬家映像,不推程式 */
    public function test_deploy_for_the_move_sends_the_images_and_the_move_image_without_pushing(): void
    {
        [$app, $remote] = $this->makeLocalRepoWithRemote();
        $before = $this->git($remote, 'rev-parse main');
        $tags = $this->imageTags($app, 'main');
        $move = 'pgcs-backend-move:'.explode(':', $this->line($tags, 'PGCS_APP_IMAGE'))[1];

        $result = $this->runCommand(['bash', $this->repoRoot.'/deployment/deploy.sh', '--for-move'], $app, ['FAKE_REMOTE_IMAGES' => '']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $calls = $this->dockerCalls();
        foreach ([$this->line($tags, 'PGCS_APP_IMAGE'), $this->line($tags, 'PGCS_NGINX_IMAGE'), $this->line($tags, 'PGCS_POSTGRES_IMAGE'), $move] as $image) {
            $this->assertNotNull($this->indexOfCall($calls, "save {$image}"), $image);
        }
        $this->assertNotNull($this->indexOfCall($calls, "-f deployment/docker/move/Dockerfile -t {$move}"));
        $this->assertSame($before, $this->git($remote, 'rev-parse main'), '還不換版');
        $this->assertStringContainsString($move, $result['output']);
    }

    public function test_the_move_image_reads_mysql_and_writes_postgres(): void
    {
        $dockerfile = file_get_contents($this->repoRoot.'/deployment/docker/move/Dockerfile');

        $this->assertMatchesRegularExpression('/install-php-extensions [^\n]*\bpdo_mysql\b/', $dockerfile);
        $this->assertMatchesRegularExpression('/install-php-extensions [^\n]*\bpdo_pgsql\b/', $dockerfile);
    }

    public function test_deploy_stops_without_pushing_when_ssh_cannot_reach_the_server(): void
    {
        [$app, $remote] = $this->makeLocalRepoWithRemote();
        $before = $this->git($remote, 'rev-parse main');

        $result = $this->runDeploy($app, ['FAKE_SSH_DOWN' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNull($this->indexOfCall($this->dockerCalls(), 'build'));
        $this->assertSame($before, $this->git($remote, 'rev-parse main'));
    }

    public function test_deploy_stops_without_pushing_when_the_image_is_still_missing_after_sending(): void
    {
        [$app, $remote] = $this->makeLocalRepoWithRemote();
        $before = $this->git($remote, 'rev-parse main');

        $result = $this->runDeploy($app, ['FAKE_REMOTE_IMAGES' => '', 'FAKE_LOAD_DROPS' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('沒有推程式', $result['output']);
        $this->assertSame($before, $this->git($remote, 'rev-parse main'));
    }

    // ---------------------------------------------------------------- helpers

    private function writeFakes(): void
    {
        $log = $this->tmp.'/docker.log';
        $composeEnv = $this->tmp.'/compose-env.log';
        $fakeDocker = <<<BASH
#!/bin/bash
echo "\$*" >> '{$log}'
case "\$1 \$2" in
  "image inspect")
    shift 2
    if [ "\$1" = "-f" ]; then exit 1; fi
    for present in \$FAKE_PRESENT_IMAGES; do [ "\$present" = "\$1" ] && exit 0; done
    exit 1 ;;
  "image ls")
    for image in \$FAKE_IMAGE_LS; do case "\$image" in "\$3":*) echo "\$image";; esac; done
    exit 0 ;;
  "image rm") exit 0 ;;
esac
case "\$1" in
  ps) printf 'pgcs-backend\npgcs-reverb\npgcs-queue\npgcs-nginx\n'; exit 0 ;;
  exec)
    if [ -n "\$FAKE_EXEC_FAILS" ]; then case "\$*" in *"\$FAKE_EXEC_FAILS"*) exit 1 ;; esac; fi
    exit 0 ;;
  compose) echo "PGCS_APP_IMAGE=\$PGCS_APP_IMAGE PGCS_NGINX_IMAGE=\$PGCS_NGINX_IMAGE PGCS_POSTGRES_IMAGE=\$PGCS_POSTGRES_IMAGE" >> '{$composeEnv}'; exit 0 ;;
  build) cat > /dev/null; exit 0 ;;
  save) echo "\$2"; exit 0 ;;
esac
exit 0
BASH;
        $sshLog = $this->tmp.'/ssh.log';
        $loaded = $this->tmp.'/remote-loaded.log';
        $fakeSsh = <<<BASH
#!/bin/bash
[ -n "\$FAKE_SSH_DOWN" ] && { echo "ssh: connect to host linode-blog: Operation timed out" >&2; exit 255; }
shift
echo "\$*" >> '{$sshLog}'
case "\$*" in
  "docker image inspect "*)
    for present in \$FAKE_REMOTE_IMAGES \$(cat '{$loaded}' 2>/dev/null); do [ "\$present" = "\$4" ] && exit 0; done
    exit 1 ;;
  "docker load")
    if [ -n "\$FAKE_LOAD_DROPS" ]; then cat > /dev/null; else gunzip >> '{$loaded}'; fi
    exit 0 ;;
esac
exit 0
BASH;
        file_put_contents($this->tmp.'/bin/docker', $fakeDocker);
        file_put_contents($this->tmp.'/bin/ssh', $fakeSsh);
        chmod($this->tmp.'/bin/docker', 0755);
        chmod($this->tmp.'/bin/ssh', 0755);
    }

    /** 一個 main 上放著本 repo deployment/ 與 public/ 副本的 git repo。 */
    private function makeAppRepo(): string
    {
        $app = $this->tmp.'/app';
        mkdir($app);
        exec('cp -R '.escapeshellarg($this->repoRoot.'/deployment').' '.escapeshellarg($app.'/deployment'));
        exec('cp -R '.escapeshellarg($this->repoRoot.'/public').' '.escapeshellarg($app.'/public'));
        file_put_contents("{$app}/marker.txt", "old\n");
        $this->git($app, 'init -q -b main');
        $this->git($app, 'add -A');
        $this->git($app, 'commit -q -m base');

        return $app;
    }

    /** `git push` 剛到時主機工作目錄的樣子:main 指著新 commit,檔案還是舊的(換檔是 hook 的事)。 */
    private function makePushedAppRepo(): string
    {
        $app = $this->makeAppRepo();
        $old = $this->git($app, 'rev-parse HEAD');
        $this->commitFile($app, 'marker.txt', "new\n");
        $this->git($app, "read-tree -u --reset {$old}");

        return $app;
    }

    /** @return array{0: string, 1: string} 本機 repo(兩個 commit)與它的 `linode` 遠端(只有第一個) */
    private function makeLocalRepoWithRemote(): array
    {
        $app = $this->makeAppRepo();
        $remote = $this->tmp.'/remote.git';
        $this->git($this->tmp, 'init -q --bare -b main '.escapeshellarg($remote));
        $this->git($app, 'remote add linode '.escapeshellarg($remote));
        $this->git($app, 'push -q linode main');
        $this->commitFile($app, 'app/Foo.php', "<?php // new\n");

        return [$app, $remote];
    }

    private function commitFile(string $repo, string $path, string $content): void
    {
        if (! is_dir(dirname("{$repo}/{$path}"))) {
            mkdir(dirname("{$repo}/{$path}"), 0777, true);
        }
        file_put_contents("{$repo}/{$path}", $content);
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m '.escapeshellarg("change {$path}"));
    }

    private function imageTags(string $repo, string $rev = 'HEAD'): string
    {
        $out = $this->runCommand(['bash', $this->repoRoot.'/deployment/image-tags.sh', $rev], $repo);
        $this->assertSame(0, $out['exit'], $out['output']);

        return $out['output'];
    }

    /** 這一版要的三個映像,以空白分隔(給 FAKE_PRESENT_IMAGES / FAKE_REMOTE_IMAGES) */
    private function allImages(string $tags): string
    {
        return implode(' ', array_map(fn ($key) => $this->line($tags, $key), ['PGCS_APP_IMAGE', 'PGCS_NGINX_IMAGE', 'PGCS_POSTGRES_IMAGE']));
    }

    /** 一行 KEY=value 的值。 */
    private function line(string $output, string $key): string
    {
        preg_match('/^'.$key.'=(.+)$/m', $output, $m);

        return $m[1];
    }

    /** compose 檔裡某個服務那一段(到下一個同層服務或檔尾)。 */
    private function serviceBlock(string $compose, string $service): string
    {
        preg_match('/^    '.$service.':\n(.*?)(?=^    \S|^\S|\z)/ms', $compose, $m);
        $this->assertNotEmpty($m, "compose 裡找不到服務 {$service}");

        return $m[1];
    }

    /** 照 git 叫 hook 的樣子跑:目錄在 .git 裡、環境帶著相對的 GIT_DIR=. */
    private function runHook(string $app, array $env): array
    {
        return $this->runCommand(['bash', $this->repoRoot.'/deployment/docker/post-receive.hook'], "{$app}/.git", $env + [
            'GIT_DIR' => '.',
            'PGCS_BACKEND_DIR' => $app,
            'PGCS_UPLOADS_DIR' => $this->tmp.'/uploads',
            'PGCS_PGSQL_DIR' => $this->tmp.'/pgsql',
            'PGCS_ENV_KEY' => 'base64:fake',
        ]);
    }

    private function runDeploy(string $app, array $env): array
    {
        return $this->runCommand(['bash', $this->repoRoot.'/deployment/deploy.sh'], $app, $env);
    }

    private function dockerCalls(): array
    {
        $log = $this->tmp.'/docker.log';

        return file_exists($log) ? array_values(array_filter(explode("\n", file_get_contents($log)))) : [];
    }

    private function indexOfCall(array $calls, string $needle): ?int
    {
        foreach ($calls as $i => $call) {
            if (str_contains($call, $needle)) {
                return $i;
            }
        }

        return null;
    }

    private function git(string $cwd, string $args): string
    {
        $out = $this->runCommand(['sh', '-c', 'git '.$args], $cwd);
        $this->assertSame(0, $out['exit'], "git {$args}: {$out['output']}");

        return trim($out['output']);
    }

    /** @return array{exit: int, output: string} stdout 與 stderr 合在一起 */
    private function runCommand(array $command, string $cwd, array $env = []): array
    {
        $env += [
            'PATH' => $this->tmp.'/bin:'.getenv('PATH'),
            'HOME' => $this->tmp.'/home',
            'GIT_AUTHOR_NAME' => 'test', 'GIT_AUTHOR_EMAIL' => 'test@example.com',
            'GIT_COMMITTER_NAME' => 'test', 'GIT_COMMITTER_EMAIL' => 'test@example.com',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ];
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['exit' => proc_close($process), 'output' => $output];
    }
}
