<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * 예약 · 결제 · 정산의 숫자 규칙(기획안 F15 · M-SYS-02).
 * - 코드가 아니라 설정값으로 둔다. 바꾼 값은 「적용 시작 시각」 이후 생기는 건에만 적용된다(값마다 이력이 쌓인다).
 * - 저장된 값이 없으면 아래 CATALOG 의 기본값.
 * - 약관에 적힌 값(clause 가 있는 것)을 바꾸려 하면 화면에서 「약관 개정이 필요합니다」를 경고한다.
 */
class RuleValues
{
    /**
     * key => [묶음, 이름, 기본값, 단위, 약관 조항 키(있으면 약관 개정 필요)]
     * 기본값은 기획안 F15 · 결정 사항(2026-12-09)을 따른다.
     */
    public const CATALOG = [
        'quote.valid_hours' => ['견적 · 취소', '견적 유효 시간', 24, '시간', 'SVC.QUOTE.VALID'],
        // 견적 유효기간 = min(발송 + 유효 시간, 시술 − 마감 시간). 시술까지 마감 시간이 안 남았으면 보낼 수 없다(2026-12-11)
        'quote.close_hours' => ['견적 · 취소', '견적 마감(시술 전)', 12, '시간', 'SVC.QUOTE.VALID'],
        'quote.deposit_min_pct' => ['견적 · 취소', '예약금 최소 비율', 5, '%', 'SVC.QUOTE.DEPOSIT'],
        'quote.deposit_max_pct' => ['견적 · 취소', '예약금 최대 비율', 15, '%', 'SVC.QUOTE.DEPOSIT'],
        'payment.va_hours' => ['견적 · 취소', '가상계좌 입금 기한', 3, '시간', 'SVC.PAY.VA'],
        'reschedule.before_hours' => ['견적 · 취소', '고객 일정 변경 요청 마감(시술 전)', 24, '시간', 'SVC.RESCHEDULE'],
        'reschedule.max' => ['견적 · 취소', '고객 일정 변경 횟수', 1, '회', 'SVC.RESCHEDULE'],
        'reschedule.reply_hours' => ['견적 · 취소', '작가 일정 변경 응답 기한', 24, '시간', 'SVC.RESCHEDULE'],

        'cancel.withdrawal_days' => ['견적 · 취소', '청약철회 기간(예약 확인서부터)', 7, '일', 'SVC.CANCEL.CUSTOMER'],
        'cancel.window1_hours' => ['견적 · 취소', '위약금 구간 1(이상 남으면 0%)', 168, '시간', 'SVC.CANCEL.CUSTOMER'],
        'cancel.window2_hours' => ['견적 · 취소', '위약금 구간 2(이상 남으면 50%)', 72, '시간', 'SVC.CANCEL.CUSTOMER'],
        'cancel.penalty_mid_pct' => ['견적 · 취소', '구간 2 위약금', 50, '%', 'SVC.CANCEL.CUSTOMER'],
        'cancel.penalty_late_pct' => ['견적 · 취소', '구간 2 미만 위약금', 100, '%', 'SVC.CANCEL.CUSTOMER'],

        'noshow.open_minutes' => ['시술 · 잔금', '노쇼 처리 가능(예약 시각 후)', 30, '분', 'SVC.NOSHOW'],
        'noshow.appeal_hours' => ['시술 · 잔금', '노쇼 이의 기간', 48, '시간', 'SVC.NOSHOW'],
        'balance.due_hours' => ['시술 · 잔금', '잔금 결제 기한', 72, '시간', 'SVC.BALANCE'],
        'hourly.cap_pct' => ['시술 · 잔금', '타임제 초과 동의 기준', 120, '%', 'SVC.HOURLY'],
        'hourly.unit_minutes' => ['시술 · 잔금', '타임제 시간 단위', 30, '분', 'SVC.HOURLY'],

        'box.session_confirm_hours' => ['박스페이', '회차 확정(이의 기간)', 72, '시간', 'SVC.BOX'],
        'box.plan_changes_max' => ['박스페이', '예상 회차 수정 횟수', 3, '회', 'SVC.BOX'],
        'box.idle_days' => ['박스페이', '미예약 알림', 90, '일', 'SVC.BOX.TERMINATE'],
        'box.idle_grace_days' => ['박스페이', '미예약 알림 후 해지까지', 14, '일', 'SVC.BOX.TERMINATE'],
        'box.terminate_pct' => ['박스페이', '고객 사유 해지 위약금(미지급액 대비)', 30, '%', 'SVC.BOX.TERMINATE'],

        'refund.due_service_days' => ['견적 · 취소', '환불 기한', 3, '영업일', 'SVC.REFUND'],
        'refund.delay_rate_pct' => ['견적 · 취소', '지연배상 연이율', 15, '%', 'SVC.REFUND'],

        'points.earn_pct' => ['적립금', '적립률', 1, '%', 'SVC.POINTS'],
        'points.use_max_pct' => ['적립금', '한 번 사용 한도', 30, '%', 'SVC.POINTS'],
        'points.valid_days' => ['적립금', '유효기간', 365, '일', 'SVC.POINTS'],
        'points.expire_notice_days' => ['적립금', '소멸 알림(만료 전)', 30, '일', null],

        'fee.base_pct' => ['수수료 · 정산', '기본 수수료율', 10, '%', 'ART.FEE'],
        'fee.beta_pct' => ['수수료 · 정산', '베타 수수료율', 5, '%', 'ART.FEE'],
        'fee.beta_until' => ['수수료 · 정산', '베타 요율 적용 끝(이 시각 전 확정 예약)', '2027-10-29T00:00:00+09:00', '시각', 'ART.FEE'],
        // 기획안 F02 · F06 · F15 · 작가 약관 제10조(3개월): 원래 시술 완료일(박스페이는 작품 완성일)로부터 3개월
        'fee.retouch_months' => ['수수료 · 정산', '리터치 0% — 원래 시술 후', 3, '개월', 'ART.FEE.RETOUCH'],
        'fee.retouch_max_pct' => ['수수료 · 정산', '리터치 0% — 원래 금액 대비 상한', 30, '%', 'ART.FEE.RETOUCH'],

        'settle.pay_bank_days' => ['수수료 · 정산', '지급 기한(확정 후)', 7, '은행 영업일', 'ART.SETTLE'],
        'settle.batch_time' => ['수수료 · 정산', '지급 배치 시각', '09:00', '시각', null],
        'settle.min_payout' => ['수수료 · 정산', '최소 지급액', 1000, '원', 'ART.SETTLE'],
        'settle.hold_alert_days' => ['수수료 · 정산', '보류 경보', 30, '일', null],
        'settle.reclaim_days' => ['수수료 · 정산', '미수 반환 청구', 30, '일', 'ART.SETTLE.RECLAIM'],
        'settle.wht_income_pct' => ['수수료 · 정산', '원천징수 소득세율', 3, '%', 'ART.TAX'],
        'settle.wht_local_pct' => ['수수료 · 정산', '지방소득세(소득세 대비)', 10, '%', 'ART.TAX'],
        // Phase 4 지급 게이트(개발 플랜 · 작가 제12조 제7항): 사유 확정 뒤 이의 대기 시간, 신규 작가 첫 지급 지연
        'settle.gate_wait_hours' => ['수수료 · 정산', '지급 전 이의 대기', 72, '시간', 'ART.SETTLE'],
        'settle.new_artist_delay_days' => ['수수료 · 정산', '신규 작가 첫 지급 지연', 0, '일', 'ART.SETTLE'],
        'settle.spike_multiple' => ['수수료 · 정산', '이상치 — 지난 4주 평균 대비', 3, '배', null],
        'settle.weekly_kyc_amount' => ['수수료 · 정산', '개인 판매자 주간 누적 확인 기준', 9000000, '원', null],
        // 미수금 기한 30일로 통일(2026-12-11 기획 F06 · F14 · F15). DB에 60이 저장돼 있으면 콘솔 규칙값에서 30으로 바꿔야 한다
        'settle.carry_claim_days' => ['수수료 · 정산', '차감 이월 청구', 30, '일', 'ART.SETTLE'],
        // PG 수수료 처리 방식 = 작가 정산에서 차감(Q23). 결제 수단으로 낸 금액(적립금 제외) × 요율. 대사 때 실제 값으로 고친다
        'settle.pg_fee_bp' => ['수수료 · 정산', 'PG 수수료(추정, 0.01% 단위)', 300, 'bp', 'ART.SETTLE'],

        'sanction.deposit_only_warn' => ['제재 · 운영', '작가 예약금만 누적 — 경고(90일)', 3, '건', 'ART.SANCTION'],
        'sanction.deposit_only_suspend' => ['제재 · 운영', '작가 예약금만 누적 — 30일 정지', 5, '건', 'ART.SANCTION'],
        'sanction.deposit_only_revoke' => ['제재 · 운영', '작가 예약금만 누적 — 자격 박탈', 8, '건', 'ART.SANCTION'],
        'sanction.artist_cancel_warn' => ['제재 · 운영', '작가 취소 — 경고(90일)', 3, '건', 'ART.SANCTION'],
        'sanction.artist_cancel_limit' => ['제재 · 운영', '작가 취소 — 노출 제한', 5, '건', 'ART.SANCTION'],
        // 2026-12-16 결정: 노출 제한은 운영자 확정 뒤 이 기간이 지나면 자동 해제(운영자가 더 일찍 해제할 수 있다)
        'sanction.artist_cancel_limit_days' => ['제재 · 운영', '작가 취소 — 노출 제한 기간(확정 후)', 30, '일', 'ART.SANCTION'],
        'sanction.customer_noshow_30d' => ['제재 · 운영', '고객 노쇼 1년 — 30일 예약 제한', 2, '회', 'SVC.SANCTION'],
        'sanction.customer_noshow_90d' => ['제재 · 운영', '고객 노쇼 1년 — 90일 예약 제한', 3, '회', 'SVC.SANCTION'],
        'sanction.appeal_days' => ['제재 · 운영', '소명 기간', 7, '일', 'SVC.SANCTION'],

        'ops.two_person_approval' => ['제재 · 운영', '2인 승인 사용', false, '켜기/끄기', null],
        'ops.approval_threshold' => ['제재 · 운영', '2인 승인 기준 금액', 500000, '원', null],
        'ops.report_decide_days' => ['제재 · 운영', '신고 · 이의 판정 기한', 7, '영업일', 'SVC.REPORT'],

        // F17 오픈견적(서비스 제15조의2)
        'openq.close_days' => ['오픈견적', '자동 마감(올린 날부터)', 14, '일', 'SVC.OPENQ'],
        'openq.extend_days' => ['오픈견적', '연장 1회', 14, '일', 'SVC.OPENQ'],
        'openq.extend_max' => ['오픈견적', '연장 횟수 상한(0 = 무제한)', 0, '회', 'SVC.OPENQ'],        'openq.min_artists' => ['오픈견적', '지역 작가 적음 안내 기준(이하면 「작가가 적어요」 안내, 숫자는 앱에 안 보임)', 5, '명', null],
        'openq.home_every' => ['오픈견적', '작가 홈 피드 카드 간격', 8, '게시물', null],
        'openq.photo_keep_days' => ['오픈견적', '마감 뒤 사진 보관', 30, '일', 'PRIV.RETENTION'],
        'openq.cap_enabled' => ['오픈견적', '고객당 진행 중 오픈견적 상한 사용', false, '켜기/끄기', null],
        'openq.cap' => ['오픈견적', '고객당 진행 중 오픈견적 상한', 2, '개', null],

        // 직접 거래(결제 꺼짐) 확인 기한(F15)
        'direct.done_claim_days' => ['직접 거래', '「시술 받았어요」 작가 무응답 → 분쟁(운영 큐)', 7, '일', null],
        'direct.noshow_appeal_days' => ['직접 거래', '고객 노쇼 신고 소명 기간', 3, '일', 'SVC.SANCTION'],
        // 12-16 결정: 예약 확정 뒤 고객의 앱 변경 · 취소는 시술 N시간 전까지(최소값). 작가 기한이 더 길면 둘 다 그쪽(확정 대기 「요청 취소」는 제한 없음)
        'direct.customer_change_cutoff_hours' => ['직접 거래', '고객 예약 변경 · 취소 마감(시술 전 · 작가 일정 변경 기한이 더 길면 변경 · 취소 모두 그쪽)', 24, '시간', null],
    ];

    /** 요청 안에서 같은 키를 여러 번 읽을 때 다시 조회하지 않는다 */
    private array $memo = [];

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function has(string $key): bool { return array_key_exists($key, self::CATALOG); }

    /** $at 시각에 적용되는 값(없으면 지금). */
    public function get(string $key, Carbon|string|null $at = null): mixed
    {
        if (!$this->has($key)) throw new \InvalidArgumentException("unknown rule {$key}");
        $at = $at === null ? now() : Carbon::parse($at);
        $memoKey = $key.'@'.$at->format('YmdHis');
        if (array_key_exists($memoKey, $this->memo)) return $this->memo[$memoKey];
        $row = $this->db()->table('starttoo_rule_values')->where('key', $key)->where('effective_from', '<=', $at)
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        return $this->memo[$memoKey] = $row ? json_decode($row->value, true) : self::CATALOG[$key][2];
    }

    public function int(string $key, Carbon|string|null $at = null): int { return (int) $this->get($key, $at); }

    /** 여러 규칙을 한 번에 — 예약 확정 때 rules_snapshot 으로 저장한다 */
    public function snapshot(array $keys, Carbon|string|null $at = null): array
    {
        $out = [];
        foreach ($keys as $key) $out[$key] = $this->get($key, $at);
        return $out;
    }

    /**
     * 새 값 등록. 이전 값은 지우지 않고, 적용 시작 시각부터 새 값이 쓰인다.
     * 적용 시작 시각은 지금 이후만 허용한다(이미 생긴 건에 거꾸로 적용하지 않는다).
     */
    public function set(string $key, mixed $value, Carbon|string $effectiveFrom, string $reason, ?object $admin): void
    {
        if (!$this->has($key)) $this->fail('RULE_UNKNOWN', '알 수 없는 규칙이에요.');
        $from = Carbon::parse($effectiveFrom);
        if ($from->lt(now()->subMinute())) $this->fail('RULE_PAST', '적용 시작 시각은 지금 이후여야 해요.');
        if (trim($reason) === '') $this->fail('RULE_REASON', '바꾸는 사유를 적어 주세요.');
        $value = $this->cast($key, $value);
        $before = $this->get($key, $from);
        $this->db()->table('starttoo_rule_values')->insert([
            'key' => $key, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'effective_from' => $from,
            'reason' => mb_substr($reason, 0, 500), 'admin_id' => $admin?->id, 'created_at' => now(),
        ]);
        $this->memo = [];
        app(AdminAudit::class)->record($admin, '설정', '규칙값 변경', $key,
            changes: ['before' => $before, 'after' => $value, 'effective_from' => $from->toIso8601String(), 'reason' => $reason]);
    }

    /** 콘솔 목록: 묶음별 현재 값 · 예약된 다음 값 */
    public function listing(): array
    {
        $rows = $this->db()->table('starttoo_rule_values')->orderBy('effective_from')->orderBy('id')->get()->groupBy('key');
        $out = [];
        foreach (self::CATALOG as $key => [$group, $label, $default, $unit, $clause]) {
            $history = $rows[$key] ?? collect();
            $current = $history->filter(fn ($r) => Carbon::parse($r->effective_from)->lte(now()))->last();
            $next = $history->first(fn ($r) => Carbon::parse($r->effective_from)->gt(now()));
            $out[$group][] = [
                'key' => $key, 'label' => $label, 'unit' => $unit, 'clause' => $clause, 'default' => $default,
                'value' => $current ? json_decode($current->value, true) : $default,
                'next' => $next ? ['value' => json_decode($next->value, true), 'from' => Carbon::parse($next->effective_from)->format('Y-m-d H:i')] : null,
                'changes' => $history->count(),
            ];
        }
        return $out;
    }

    private function cast(string $key, mixed $value): mixed
    {
        $default = self::CATALOG[$key][2];
        if (is_bool($default)) return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        if (is_int($default)) {
            if (!is_numeric($value) || (int) $value < 0) $this->fail('RULE_VALUE', '0 이상의 숫자를 넣어 주세요.');
            return (int) $value;
        }
        $value = trim((string) $value);
        if ($value === '') $this->fail('RULE_VALUE', '값을 넣어 주세요.');
        if ($key === 'fee.beta_until') return Carbon::parse($value, 'Asia/Seoul')->toIso8601String();
        if ($key === 'settle.batch_time' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) $this->fail('RULE_VALUE', '시각은 09:00 형식으로 넣어 주세요.');
        return $value;
    }

    private function fail(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], 422));
    }
}
