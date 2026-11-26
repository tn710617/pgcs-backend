<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\TestCase;

/**
 * 「文字與檔案」那張票(04vsz)直接沿用的接口:已登入的人用一般連結
 * (網址列直接開、<a download>、<img src>)就取得到受保護的資源。
 */
class CookieCredentialTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    public function test_protected_resource_with_only_browser_cookies_and_no_custom_header_is_200_and_without_is_401(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $withCookies = $this->browserOpen('/api/users/self');
        $withCookies->assertOk();
        $this->assertNull($withCookies->baseRequest->headers->get('Authorization'));
        $this->assertNull($withCookies->baseRequest->headers->get('X-Requested-With'));

        $this->browserOpen('/api/users/self', withCookies: false)->assertUnauthorized();
    }
}
