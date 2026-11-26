<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * 讓測試像一台瀏覽器:手上只有一罐 cookie,每一個請求都只帶這罐 cookie,
 * 並把回應裡的 Set-Cookie 收回罐子。每個請求之前把伺服器端記在記憶體裡的
 * session 與登入狀態清掉,所以「登入狀態」只能靠 cookie 帶過去。
 * Laravel 測試的每個請求都跑在同一個 app 裡:2026-11-26 拿掉這一步跑 CookieCredentialTest,
 * 不帶 cookie 的請求照樣拿到 200 —— 上一個請求的登入狀態留在記憶體裡,
 * 那樣「帶 cookie 得 200」也證明不了 cookie 有作用。
 */
trait EmulatesBrowser
{
    /** @var array<string, string> cookie 名稱 → 原樣(加密過)的值 */
    protected array $jar = [];

    protected function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
    }

    /** 換一台裝置:cookie 罐清空 */
    protected function newBrowser(): void
    {
        $this->jar = [];
    }

    /** @param array<string, mixed> $data */
    protected function browserJson(string $method, string $uri, array $data = []): TestResponse
    {
        $this->forgetServerMemory();

        $response = $this->withCredentials()
            ->withUnencryptedCookies($this->jar)
            ->json($method, $uri, $data);

        $this->absorbCookies($response);

        return $response;
    }

    /**
     * 像在網址列直接打開、或 <img src> / <a download> 那樣的 GET:
     * 不加 Accept 或任何自訂標頭,只帶 cookie(或連 cookie 都不帶)。
     */
    protected function browserOpen(string $uri, bool $withCookies = true): TestResponse
    {
        $this->forgetServerMemory();

        $response = $this->call('GET', $uri, [], $withCookies ? $this->jar : []);
        $this->absorbCookies($response);

        return $response;
    }

    private function forgetServerMemory(): void
    {
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $this->withCredentials = false;
        $this->defaultHeaders = [];

        $this->app['auth']->forgetGuards();
        // 資料庫 session 記「誰的 session」時查的是這個單例;不清會一直記成第一個請求的那個人
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    private function absorbCookies(TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared() || $cookie->getValue() === null) {
                unset($this->jar[$cookie->getName()]);

                continue;
            }
            $this->jar[$cookie->getName()] = $cookie->getValue();
        }
    }
}
