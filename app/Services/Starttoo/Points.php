<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;

/**
 * 적립금(서비스 약관 제33조, 기획안 F02 · F03).
 * - 쓸 수 있는 금액 = 유효기간이 남은 적립(earn) · 복원(restore) 건의 남은 금액 합.
 * - 사용은 유효기간이 먼저 끝나는 건부터 뺀다(use 줄, earn_id 로 어느 건에서 뺐는지 남김).
 * - 예약금에만 쓸 수 있고, 한 번에 예약금의 points.use_max_pct 까지.
 * - 취소 · 환불로 돌려줄 때는 restore 줄을 새로 만든다(원래 적립 건의 유효기간을 그대로 이어받음).
 * 원장 줄은 고치지 않는다. 적립 · 복원 건의 remaining 만 줄어든다.
 */
class Points
{
    private function db() { return app(ProjectDatabase::class)->database(); }

    public function available(int $userId): int
    {
        return (int) $this->db()->table('starttoo_point_ledger')->where('user_id', $userId)->whereIn('kind', ['earn', 'restore'])
            ->where('remaining', '>', 0)->where('expires_at', '>', now())->sum('remaining');
    }

    /** 이 예약금에 쓸 수 있는 최대 금액(보유액과 한도 중 작은 값) */
    public function maxFor(int $userId, int $deposit): int
    {
        return min($this->available($userId), intdiv($deposit * app(RuleValues::class)->int('points.use_max_pct'), 100));
    }

    /** 사용(트랜잭션 안). 모자라면 false 를 돌려주고 아무것도 바꾸지 않는다 */
    public function use(int $userId, int $amount, int $reservationId, int $paymentId): bool
    {
        if ($amount <= 0) return true;
        $rows = $this->db()->table('starttoo_point_ledger')->where('user_id', $userId)->whereIn('kind', ['earn', 'restore'])
            ->where('remaining', '>', 0)->where('expires_at', '>', now())->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get();
        if ((int) $rows->sum('remaining') < $amount) return false;
        $left = $amount;
        foreach ($rows as $row) {
            if ($left <= 0) break;
            $part = min($left, (int) $row->remaining);
            $this->db()->table('starttoo_point_ledger')->where('id', $row->id)->update(['remaining' => (int) $row->remaining - $part]);
            $this->db()->table('starttoo_point_ledger')->insert([
                'user_id' => $userId, 'kind' => 'use', 'amount' => -$part, 'earn_id' => $row->id,
                'reservation_id' => $reservationId, 'payment_id' => $paymentId, 'expires_at' => $row->expires_at, 'created_at' => now(),
            ]);
            $left -= $part;
        }
        return true;
    }

    /** 탈퇴: 남은 적립금을 모두 소멸(expire 줄). 반환: 소멸액 */
    public function forfeit(int $userId): int
    {
        $rows = $this->db()->table('starttoo_point_ledger')->where('user_id', $userId)->whereIn('kind', ['earn', 'restore'])
            ->where('remaining', '>', 0)->lockForUpdate()->get();
        $total = 0;
        foreach ($rows as $row) {
            $this->db()->table('starttoo_point_ledger')->where('id', $row->id)->update(['remaining' => 0]);
            $this->db()->table('starttoo_point_ledger')->insert([
                'user_id' => $userId, 'kind' => 'expire', 'amount' => -(int) $row->remaining, 'earn_id' => $row->id,
                'expires_at' => $row->expires_at, 'created_at' => now(),
            ]);
            $total += (int) $row->remaining;
        }
        return $total;
    }

    /** 결제 건에서 쓴 적립금을 $amount 만큼 돌려준다(취소 · 환불 · 입금 기한 만료). 이미 돌려준 만큼은 빼고 */
    public function restore(int $paymentId, int $amount): int
    {
        if ($amount <= 0) return 0;
        $uses = $this->db()->table('starttoo_point_ledger')->where('payment_id', $paymentId)->where('kind', 'use')->orderByDesc('expires_at')->get();
        $used = -(int) $uses->sum('amount');
        $restored = (int) $this->db()->table('starttoo_point_ledger')->where('payment_id', $paymentId)->where('kind', 'restore')->sum('amount');
        $amount = min($amount, $used - $restored);
        if ($amount <= 0) return 0;
        $first = $uses->first();
        $expires = $first->expires_at ? Carbon::parse($first->expires_at) : now();
        $expired = $expires->lte(now());
        $id = $this->db()->table('starttoo_point_ledger')->insertGetId([
            'user_id' => $first->user_id, 'kind' => 'restore', 'amount' => $amount, 'remaining' => $expired ? 0 : $amount,
            'reservation_id' => $first->reservation_id, 'payment_id' => $paymentId,
            // 가장 늦게 끝나는 원래 적립 건의 유효기간을 이어받는다
            'expires_at' => $expires, 'created_at' => now(),
        ]);
        // 원래 유효기간이 이미 지났으면 복원과 동시에 소멸: 소멸 줄을 남기고 고객에게 따로 알린다
        if ($expired) {
            $this->db()->table('starttoo_point_ledger')->insert([
                'user_id' => $first->user_id, 'kind' => 'expire', 'amount' => -$amount, 'earn_id' => $id,
                'reservation_id' => $first->reservation_id, 'payment_id' => $paymentId, 'expires_at' => $expires, 'created_at' => now(),
            ]);
            app(Notifications::class)->notice((int) $first->user_id, 'points', 'points', (string) $amount, 'restored_expired');
        }
        return $amount;
    }

    /**
     * 완료 뒤 환불되면 그 예약으로 지급한 적립금을 환불 비율만큼 회수한다(revoke 줄, 서비스 약관 제33조).
     * 이미 써서 남은 금액이 모자라면 남은 만큼만 회수한다. 반환: 회수액
     */
    public function revokeForRefund(int $reservationId, int $refundAmount): int
    {
        if ($refundAmount <= 0) return 0;
        $earn = $this->db()->table('starttoo_point_ledger')->where('reservation_id', $reservationId)->where('kind', 'earn')->lockForUpdate()->first();
        if (!$earn) return 0;
        $paid = (int) $this->db()->table('starttoo_pay_payments')->where('reservation_id', $reservationId)
            ->whereIn('status', ['paid', 'partial_cancelled', 'cancelled'])->sum('amount');
        if ($paid <= 0) return 0;
        $already = -(int) $this->db()->table('starttoo_point_ledger')->where('earn_id', $earn->id)->where('kind', 'revoke')->sum('amount');
        $target = intdiv((int) $earn->amount * min($refundAmount, $paid), $paid);
        $amount = min($target, (int) $earn->amount - $already, (int) $earn->remaining);
        if ($amount <= 0) return 0;
        $this->db()->table('starttoo_point_ledger')->where('id', $earn->id)->update(['remaining' => (int) $earn->remaining - $amount]);
        $this->db()->table('starttoo_point_ledger')->insert([
            'user_id' => $earn->user_id, 'kind' => 'revoke', 'amount' => -$amount, 'earn_id' => $earn->id,
            'reservation_id' => $reservationId, 'expires_at' => $earn->expires_at, 'created_at' => now(),
        ]);
        app(Notifications::class)->notice((int) $earn->user_id, 'points', 'points', (string) $amount, 'revoked');
        return $amount;
    }

    /** 매일: 30일 뒤 소멸하는 적립금이 있는 회원에게 알림(points.expire_notice_days). 반환: 알린 회원 수 */
    public function notifyExpiring(): int
    {
        $days = app(RuleValues::class)->int('points.expire_notice_days');
        $from = now()->addDays($days)->startOfDay();
        $rows = $this->db()->table('starttoo_point_ledger')->whereIn('kind', ['earn', 'restore'])->where('remaining', '>', 0)
            ->whereBetween('expires_at', [$from, $from->copy()->endOfDay()])
            ->groupBy('user_id')->selectRaw('user_id, SUM(remaining) AS total')->get();
        foreach ($rows as $r) {
            app(Notifications::class)->notice((int) $r->user_id, 'points', 'points', (string) (int) $r->total, 'expire_soon');
        }
        return $rows->count();
    }
}
