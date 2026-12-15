<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * 결제를 끈 동안(STARTTOO_PAYMENTS_ENABLED=false) 운영 콘솔의 결제 · 정산 · 돈이 움직이는 도구(F13)를 막는다.
 * 직접 거래 예약 화면으로 보낸다. 결제를 다시 켜면 그대로 열린다.
 */
class StarttooPaymentsOnly
{
    public function handle(Request $request, Closure $next)
    {
        if (!config('starttoo.payments_enabled', false)) {
            return redirect()->route('admin.direct-bookings')->with('status', '앱 결제를 끈 동안에는 결제 · 정산 화면을 쓰지 않아요.');
        }
        return $next($request);
    }
}
