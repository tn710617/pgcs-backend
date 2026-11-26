<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/** 每個請求都會寫進除錯紀錄(LogReqRes);密碼、登入 cookie、連結 token 不可以跟著進去 */
class RequestLogRedactionTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    /** @var array<int, string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        Log::listen(fn ($event) => $this->logged[] = $event->message);
    }

    public function test_password_session_cookie_and_link_token_are_not_logged(): void
    {
        $this->actAsOwnerInBrowser();
        $sessionCookie = $this->jar[config('session.cookie')];
        $token = $this->createInvitation();

        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator)->assertCreated();

        $all = implode("\n", $this->logged);
        $this->assertNotEmpty($this->logged);
        $this->assertStringNotContainsString($this->ownerPassword, $all);
        $this->assertStringNotContainsString($sessionCookie, $all);
        $this->assertStringNotContainsString($token, $all);
    }
}
