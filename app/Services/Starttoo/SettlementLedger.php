<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;

/**
 * 작가 정산 원장 줄 쌓기(개발 플랜 Phase 2 「정산 원장에 줄 쌓기 시작」). 지급 배치 · 결제대행 수수료 · 원천징수는 Phase 4.
 * - 줄은 고치지 않는다. 바로잡을 때는 반대 부호 줄(reversal)을 더한다.
 * - 수수료는 예약 확정 때 고정한 요율(fee_rate), 수수료 부가세 10% 별도.
 * - 지급 기한 = 사유 확정 + 은행 영업일 7일(규칙값 settle.pay_bank_days).
 */
class SettlementLedger
{
    private function db() { return app(ProjectDatabase::class)->database(); }

    /**
     * @param  string  $type  service · cancel_fee · noshow · unpaid · deduct …
     * @param  int  $gross  작가 몫이 되는 금액(위약금 · 시술 대금)
     * @param  int  $pointsCovered  그중 적립금으로 낸 부분(회사가 보전)
     */
    public function add(object $r, string $type, int $gross, int $pointsCovered = 0, array $paymentIds = [], array $basis = [], ?int $actionId = null): int
    {
        $rate = (float) ($r->fee_rate ?? 0);
        // 수수료는 정수로 계산한다: 수수료율(소수 4자리)을 만분율 정수로 바꿔 intdiv(부동소수점 오차로 1원이 틀어지지 않게)
        $rateBp = (int) round($rate * 10000);
        // 작가가 내는 차감 줄(작가 취소 결제 수수료 등)은 수수료를 붙이지 않는다
        $fee = $gross > 0 && $type !== 'deduct' ? intdiv($gross * $rateBp, 10000) : 0;
        $vat = intdiv($fee, 10);
        // PG 수수료(Q23 「차감」): 결제와 연결된 작가 몫 줄에만, 적립금 충당분은 빼고. 대사에서 실제 값으로 고친다
        $pg = $gross > 0 && $paymentIds && in_array($type, ['service', 'cancel_fee', 'noshow', 'unpaid', 'box_session', 'box_terminate'], true)
            ? intdiv(max(0, $gross - $pointsCovered) * app(RuleValues::class)->int('settle.pg_fee_bp'), 10000) : 0;
        $now = now();
        $payBy = app(BusinessDays::class)->addBankDays($now, app(RuleValues::class)->int('settle.pay_bank_days'));
        return (int) $this->db()->table('starttoo_stl_entries')->insertGetId([
            'artist_id' => $r->artist_id, 'reservation_id' => $r->id, 'payment_ids' => $paymentIds ? json_encode(array_values($paymentIds)) : null,
            'action_id' => $actionId, 'type' => $type, 'gross' => $gross, 'points_covered' => $pointsCovered,
            'fee_rate' => $type === 'deduct' ? 0 : $rate, 'fee' => $fee, 'fee_vat' => $vat,
            'pg_fee' => $pg, 'pg_fee_source' => $pg > 0 ? 'estimate' : null, 'income_tax' => 0, 'local_tax' => 0, 'net' => $gross - $fee - $vat - $pg,
            // 자격이 철회된 작가의 줄은 처음부터 보류(작가 약관 제24조, ArtistApplications::executeRevoke)
            // 시술 불만 신고가 판정 전이면 그 예약(박스페이는 작품 전체)의 줄도 보류(서비스 약관 제39조, 기획 F04)
            'settled_at' => $now, 'pay_by' => $payBy, 'status' => $this->artistHeld((int) $r->artist_id) || $this->complaintPending($r) ? 'held' : 'waiting',
            'basis' => json_encode($basis + ['fee_reason' => $r->fee_reason ?? null], JSON_UNESCAPED_UNICODE), 'created_at' => $now,
        ]);
    }

    private function artistHeld(int $artist): bool
    {
        return $this->db()->table('starttoo_users')->where('id', $artist)->value('artist_status') === 'revoked';
    }

    /** 이 예약과 정산을 같이 하는 예약들(박스페이는 작품의 모든 회차) */
    public function relatedReservationIds(object $r): array
    {
        if (empty($r->project_id)) return [(int) $r->id];
        return $this->db()->table('starttoo_rsv_reservations')->where('project_id', $r->project_id)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private function complaintPending(object $r): bool
    {
        return $this->db()->table('starttoo_rsv_appeals')->whereIn('reservation_id', $this->relatedReservationIds($r))
            ->where('kind', 'service_complaint')->where('status', 'pending')->exists();
    }

    /** 시술 불만 신고 접수: 지급 전(waiting) 줄을 보류. 반환: 보류한 줄 수 */
    public function holdForComplaint(object $r): int
    {
        return $this->db()->table('starttoo_stl_entries')->whereIn('reservation_id', $this->relatedReservationIds($r))
            ->where('status', 'waiting')->update(['status' => 'held']);
    }

    /** 시술 불만 판정 뒤: 보류를 푼다(자격 철회 작가의 줄은 그대로 보류). 반환: 푼 줄 수 */
    public function releaseComplaint(object $r): int
    {
        if ($this->artistHeld((int) $r->artist_id) || $this->complaintPending($r)) return 0;
        return $this->db()->table('starttoo_stl_entries')->whereIn('reservation_id', $this->relatedReservationIds($r))
            ->where('status', 'held')->update(['status' => 'waiting']);
    }

    /** 자격 철회: 이 작가의 지급 전(waiting) 줄을 모두 보류. 반환: 보류한 줄 수 */
    public function holdArtist(int $artist): int
    {
        return $this->db()->table('starttoo_stl_entries')->where('artist_id', $artist)->where('status', 'waiting')->update(['status' => 'held']);
    }

    /** 예약금 · 잔금 결제 ID(정산 줄에 연결) */
    public function paymentIds(int $reservationId, array $kinds = ['deposit', 'balance']): array
    {
        return $this->db()->table('starttoo_pay_payments')->where('reservation_id', $reservationId)->whereIn('kind', $kinds)
            ->where('status', 'paid')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** 적립금 지급(완료 때). 결제 수단으로 낸 금액 × 적립률(예약 확정 때 저장한 값), 원 미만 버림, 유효기간 1년 */
    public function earnPoints(object $r): int
    {
        $paid = (int) $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('status', 'paid')->sum('amount');
        $rules = app(RuleValues::class);
        $snap = json_decode((string) ($r->rules_snapshot ?? ''), true) ?: [];
        $pct = array_key_exists('points.earn_pct', $snap) ? (int) $snap['points.earn_pct'] : $rules->int('points.earn_pct');
        $amount = intdiv($paid * $pct, 100);
        if ($amount <= 0) return 0;
        $exists = $this->db()->table('starttoo_point_ledger')->where('reservation_id', $r->id)->where('kind', 'earn')->exists();
        if ($exists) return 0;
        $this->db()->table('starttoo_point_ledger')->insert([
            'user_id' => $r->customer_id, 'kind' => 'earn', 'amount' => $amount, 'remaining' => $amount, 'reservation_id' => $r->id,
            'expires_at' => Carbon::now()->addDays($rules->int('points.valid_days')), 'created_at' => now(),
        ]);
        return $amount;
    }
}
