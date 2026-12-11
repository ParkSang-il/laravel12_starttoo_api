<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 환불(기획안 F03 「환불 처리」).
 * - 카드 · 간편결제 · 계좌이체: 결제대행사 부분 취소. 가상계좌: 고객이 등록한 환불 계좌로.
 * - 기한 = 환불 사유 시각 + 서비스 영업일 3일. 넘기면 지연배상금 = 환불액 × 15% × 지연일수 ÷ 365 (회사 부담).
 *   배상금은 환불 요청 금액에 더해 결제대행사로 보내고, 원결제 금액을 넘는 부분만 운영자가 고객 계좌로 송금한다(delay_transfer).
 * - 실패하면 재시도(5분 · 30분 · 2시간), 3회 실패하면 failed → 관리자 환불 큐 경보.
 */
class Refunds
{
    /** 결제대행사(포트원) 은행 코드 → 이름 */
    public const BANKS = [
        'KOOKMIN' => 'KB국민', 'SHINHAN' => '신한', 'WOORI' => '우리', 'HANA' => '하나', 'NONGHYUP' => 'NH농협', 'LOCAL_NONGHYUP' => '지역농축협',
        'IBK' => 'IBK기업', 'KAKAO' => '카카오뱅크', 'TOSS' => '토스뱅크', 'K_BANK' => '케이뱅크', 'SC_FIRST' => 'SC제일', 'CITI' => '씨티',
        'KDB' => 'KDB산업', 'SUHYUP' => '수협', 'KFCC' => '새마을금고', 'SHINHYUP' => '신협', 'POST' => '우체국',
        'BUSAN' => '부산', 'DAEGU' => 'iM뱅크(대구)', 'KYONGNAM' => '경남', 'KWANGJU' => '광주', 'JEONBUK' => '전북', 'JEJU' => '제주',
    ];
    private const RETRY_MINUTES = [5, 30, 120];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /**
     * 환불 건 만들기(트랜잭션 안). 실제 취소 요청은 커밋 뒤 process() 로.
     * @param  array{bank:string, number:string, holder:string}|null  $account  가상계좌 환불 계좌
     */
    public function create(object $payment, int $amount, int $pointsRestored, string $reason, ?array $account = null, ?int $actionId = null): ?int
    {
        if ($amount <= 0 && $pointsRestored <= 0) return null;
        $now = now();
        $due = app(BusinessDays::class)->addServiceDays($now, app(RuleValues::class)->int('refund.due_service_days'));
        $id = (int) $this->db()->table('starttoo_pay_refunds')->insertGetId([
            'payment_id' => $payment->id, 'reservation_id' => $payment->reservation_id, 'amount' => max(0, $amount),
            'points_restored' => $pointsRestored, 'reason' => mb_substr($reason, 0, 40), 'status' => $amount > 0 ? 'requested' : 'done',
            'refund_account' => $account ? app(Pii::class)->encryptJson($account) : null,
            'occurred_at' => $now, 'due_at' => $due, 'completed_at' => $amount > 0 ? null : $now, 'action_id' => $actionId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        // 쓴 적립금은 바로 돌려준다(결제대행사 취소와 무관)
        if ($pointsRestored > 0) app(Points::class)->restore((int) $payment->id, $pointsRestored);
        // 완료 뒤 환불(적립금이 이미 지급된 예약)이면 지급한 적립금을 환불 비율만큼 회수
        if ($amount > 0 && $payment->reservation_id) app(Points::class)->revokeForRefund((int) $payment->reservation_id, $amount);
        if ($amount > 0) {
            $this->db()->afterCommit(fn () => $this->process($id));
        }
        return $id;
    }

    /** 결제대행사에 취소 요청. 성공 → done, 실패 → 재시도 타이머 · 3회면 failed */
    public function process(int $refundId): bool
    {
        $f = $this->db()->table('starttoo_pay_refunds')->where('id', $refundId)->first();
        if (!$f || $f->status === 'done') return true;
        $p = $this->db()->table('starttoo_pay_payments')->where('id', $f->payment_id)->first();
        $account = $f->refund_account ? app(Pii::class)->decryptJson($f->refund_account) : null;
        $paidFull = (int) $p->amount;
        // 앞서 돌려준 돈 = 원금 + 결제대행사로 같이 보낸 지연배상금
        $before = $this->db()->table('starttoo_pay_refunds')->where('payment_id', $p->id)->where('status', 'done')->where('id', '!=', $f->id)
            ->selectRaw('COALESCE(SUM(amount), 0) AS a, COALESCE(SUM(delay_via_pg), 0) AS d')->first();
        $refundedBefore = (int) $before->a + (int) $before->d;
        $room = max(0, $paidFull - $refundedBefore);
        // 결제 취소는 환불 원금만 보낸다(판매 · 결제대행 자료에 원금 취소만 남도록). 지연배상금은 전액 고객 계좌로 따로 송금(운영자 처리 · 2026-12-11 재검증)
        // delay_via_pg 는 이전 방식으로 처리된 건을 위해 남겨 두며 새 건은 항상 0
        $delay = $this->delayInterest($f);
        $send = min((int) $f->amount, $room);
        $viaPg = 0;
        $transfer = $delay;
        $full = $send >= $room;
        try {
            $res = app(PaymentGateway::class)->cancel($p->order_id, $full && $refundedBefore === 0 ? null : $send, '예약 환불(' . $f->reason . ')',
                $account ? ['bank' => $account['bank'], 'number' => $account['number'], 'holderName' => $account['holder']] : null);
            $this->db()->table('starttoo_pay_refunds')->where('id', $f->id)->update([
                'status' => 'done', 'provider_cancel_id' => $res['cancellation']['id'] ?? null, 'completed_at' => now(),
                'delay_interest' => $delay, 'delay_via_pg' => $viaPg, 'delay_transfer' => $transfer,
                'delay_transfer_status' => $transfer > 0 ? 'pending' : null,
                'attempts' => (int) $f->attempts + 1, 'last_error' => null, 'updated_at' => now(),
            ]);
            $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update([
                'status' => $full ? 'cancelled' : 'partial_cancelled', 'updated_at' => now(),
            ]);
            if ($delay > 0) {
                // 회사 부담 지급 기록(전액 계좌 송금 대상). 송금 완료는 markDelayTransferred 로 남긴다
                $this->db()->table('starttoo_stl_company_entries')->insert(['reservation_id' => $f->reservation_id, 'payment_id' => $p->id,
                    'kind' => 'delay_interest', 'amount' => $delay,
                    'meta' => json_encode(['refund_id' => $f->id, 'via_pg' => $viaPg, 'transfer' => $transfer]), 'created_at' => now()]);
                Log::info('starttoo refund delay interest paid', ['refund' => $f->id, 'delay' => $delay, 'via_pg' => $viaPg, 'transfer' => $transfer]);
            }
            return true;
        } catch (\Throwable $e) {
            $attempts = (int) $f->attempts + 1;
            $giveUp = $attempts >= count(self::RETRY_MINUTES);
            $this->db()->table('starttoo_pay_refunds')->where('id', $f->id)->update([
                'status' => $giveUp ? 'failed' : 'requested', 'attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now(),
            ]);
            if (!$giveUp) {
                app(Timers::class)->schedule('refund_retry', 'refund', (int) $f->id, now()->addMinutes(self::RETRY_MINUTES[$attempts - 1]), [], 'a' . $attempts);
            }
            Log::warning('starttoo refund failed', ['refund' => $f->id, 'attempts' => $attempts, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** 원결제 한도를 넘어 계좌로 보낼 지연배상금을 송금했다고 기록(운영자) */
    public function markDelayTransferred(int $refundId, string $memo): void
    {
        $n = $this->db()->table('starttoo_pay_refunds')->where('id', $refundId)->where('delay_transfer_status', 'pending')->update([
            'delay_transfer_status' => 'done', 'delay_transferred_at' => now(), 'delay_transfer_memo' => mb_substr(trim($memo), 0, 300), 'updated_at' => now(),
        ]);
        if (!$n) throw new \InvalidArgumentException('송금 대기 중인 지연배상금이 없어요.');
    }

    /** 기한을 넘긴 날수만큼 지연배상금(원 미만 버림) */
    public function delayInterest(object $f, ?Carbon $at = null): int
    {
        $at ??= now();
        $due = Carbon::parse($f->due_at);
        if ($at->lte($due)) return 0;
        $days = (int) ceil($due->diffInHours($at, true) / 24);
        $rate = app(RuleValues::class)->int('refund.delay_rate_pct', $f->occurred_at);
        return (int) floor((int) $f->amount * $rate / 100 * $days / 365);
    }

    public static function validateAccount(?array $a): ?string
    {
        if (!$a) return '환불 받을 계좌를 입력해주세요.';
        if (!isset(self::BANKS[$a['bank'] ?? ''])) return '은행을 골라주세요.';
        if (!preg_match('/^\d{8,16}$/', preg_replace('/\D/', '', (string) ($a['number'] ?? '')))) return '계좌번호를 확인해주세요.';
        if (mb_strlen(trim((string) ($a['holder'] ?? ''))) < 2) return '예금주 이름을 입력해주세요.';
        return null;
    }
}
