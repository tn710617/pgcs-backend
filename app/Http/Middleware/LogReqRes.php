<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LogReqRes
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $cloneResponse = clone $response;
        $cloneRequest = clone $request;

        if ($cloneRequest->hasHeader('Authorization')) {
            $cloneRequest->headers->set('Authorization', 'Bearer ******');
        }

        // 登入狀態在 cookie 裡;密碼、passkey 回應、連結 token 都不進紀錄
        foreach (['Cookie', 'X-XSRF-TOKEN'] as $header) {
            if ($cloneRequest->hasHeader($header)) {
                $cloneRequest->headers->set($header, '******');
            }
        }
        $body = $cloneRequest->except(['password', 'credential']);
        $uri = preg_replace('#account-links/[^/?]+#', 'account-links/******', $cloneRequest->getRequestUri());
        $responseText = preg_replace('/"token":"[^"]*"/', '"token":"******"', (string) $cloneResponse);
        $responseText = preg_replace('/^(Set-Cookie:\s*[^=]+=)[^;]*/mi', '$1******', $responseText);

        Log::debug(
            PHP_EOL.'Request:'.PHP_EOL.
            PHP_EOL.
            $cloneRequest->getMethod().' '.$uri.' '.$cloneRequest->getProtocolVersion().
            PHP_EOL.
            $cloneRequest->headers.
            PHP_EOL.
            json_encode($body).
            PHP_EOL.
            PHP_EOL.'====================分隔線===================='.PHP_EOL.
            PHP_EOL.
            'Response:'.PHP_EOL.
            PHP_EOL.
            $responseText.
            PHP_EOL.
            PHP_EOL.'====================結束線===================='.PHP_EOL.
            PHP_EOL
        );

        return $response;
    }
}
