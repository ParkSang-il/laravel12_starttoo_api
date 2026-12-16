<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 결제 예약(기획안 F02, 개발 플랜 Phase 1): 견적 → 고지 동의 → 예약금 결제 → 예약 확정.
 *
 * 흐름
 *  1) 작가가 결제 예약 견적을 보낸다(Consultations::quote, pay_type). 그 시간대를 24시간 잡아둔다.
 *  2) 고객이 checkout 으로 금액 · 취소 기준 · 판매자 · 중개자 고지를 보고, 두 가지에 동의하면 prepare 로 결제 ID 를 받는다.
 *  3) 앱이 결제창(포트원 SDK)을 띄운다. 끝나면 complete 를 부르고, 결제대행사도 웹훅을 보낸다.
 *  4) sync 가 결제대행사에 결제를 다시 조회해(앱 · 웹훅 내용은 믿지 않는다) 금액 · 견적 유효성 · 중복을 확인하고 예약을 확정한다.
 *     승인은 됐는데 확정할 수 없으면(만료 · 중복 · 금액 다름) 바로 결제를 취소한다.
 *  가상계좌: 발급되면 「입금 대기」 예약을 만들어 시간대를 잡고, 3시간(견적 유효기간이 더 짧으면 그때까지) 안에 입금되면 확정한다.
 */
class Reservations
{
    /** 결제 방식: 정찰 · 박스페이 · 타임제 · 리터치(기획안 F02) */
    public const QUOTE_PAY_TYPES = ['fixed', 'box', 'hourly', 'retouch'];

    public const METHODS = ['card' => 'CARD', 'easy_pay' => 'EASY_PAY', 'virtual_account' => 'VIRTUAL_ACCOUNT', 'transfer' => 'TRANSFER'];

    /** 시간대를 잡고 있는 예약 상태 */
    private const HOLDING = ['awaiting_deposit', 'confirmed', 'no_show_pending'];

    /** 예약 확정 때 함께 저장하는 규칙값(이후 규칙이 바뀌어도 이 예약은 그대로) */
    private const SNAPSHOT_RULES = [
        'cancel.withdrawal_days', 'cancel.window1_hours', 'cancel.window2_hours', 'cancel.penalty_mid_pct', 'cancel.penalty_late_pct',
        'reschedule.before_hours', 'reschedule.max', 'reschedule.reply_hours', 'noshow.open_minutes', 'noshow.appeal_hours',
        'balance.due_hours', 'refund.due_service_days', 'refund.delay_rate_pct', 'points.earn_pct',
        // Phase 3
        'hourly.cap_pct', 'hourly.unit_minutes', 'box.session_confirm_hours', 'box.terminate_pct',
        // 박스페이 미예약 해지도 계약 때 값으로(2026-12-11)
        'box.idle_days', 'box.idle_grace_days',
    ];

    private function db() { return app(ProjectDatabase::class)->database(); }

    private function rules(): RuleValues { return app(RuleValues::class); }

    // ── 견적(작가) ───────────────────────────────

    /**
     * 견적 입력 검증 + 결제 방식별 금액 · 예약금 · 시간대 · 유효기간(기획안 F02 결제 방식별 표).
     * - 정찰: 총액(amount) · 소요 시간
     * - 박스페이: 작품 금액(amount) · 예상 회차(planned_sessions) · 회차당 시간 · 1회차 일시
     * - 타임제: 시간당 단가(hourly_rate) · 예상 시간(duration_minutes, 시간 단위 규칙값) → 총액 = 단가 × 예상 시간
     * - 리터치: 원래 시술(parent_reservation_id, 이 작가 · 이 고객의 완료 예약) · 리터치 금액(0원 가능 → 예약금 0원)
     * 예약금 = 총액 × 비율(규칙값 범위, 1% 단위), 원 미만 버림. 총액 0원이면 예약금 0원.
     */
    public function planQuote(int $artist, int $customer, array $in): array
    {
        $payType = (string) ($in['pay_type'] ?? '');
        if (!in_array($payType, self::QUOTE_PAY_TYPES, true)) $this->fail(422, 'PAY_TYPE_UNAVAILABLE', '아직 지원하지 않는 결제 방식이에요.');
        $this->assertSellerReady($artist);
        $minutes = (int) ($in['duration_minutes'] ?? 0);
        $unit = $payType === 'hourly' ? max(1, $this->rules()->int('hourly.unit_minutes')) : 30;
        if ($minutes < $unit || $minutes % $unit !== 0) $this->fail(422, 'INVALID_DURATION', "시간은 {$unit}분 단위로 정해 주세요.");
        $amount = (int) ($in['amount'] ?? 0);
        $extra = [];
        $label = '시술 총액';
        switch ($payType) {
            case 'box':
                $sessions = (int) ($in['planned_sessions'] ?? 0);
                if ($sessions < 1) $this->fail(422, 'INVALID_SESSIONS', '예상 회차를 1회 이상으로 정해 주세요.');
                $total = $amount;
                $label = '작품 금액';
                $extra = ['planned_sessions' => $sessions];
                break;
            case 'hourly':
                $rate = (int) ($in['hourly_rate'] ?? 0);
                if ($rate < 1000) $this->fail(422, 'INVALID_RATE', '시간당 단가를 정해 주세요.');
                $total = intdiv($rate * $minutes, 60);
                $label = '시간당 ' . number_format($rate) . '원 × ' . $this->hm($minutes);
                $extra = ['hourly_rate' => $rate, 'est_minutes' => $minutes];
                break;
            case 'retouch':
                $parentId = (int) ($in['parent_reservation_id'] ?? 0);
                $check = $this->retouchCheck($artist, $customer, $parentId, $amount);
                $total = $amount;
                $label = '리터치';
                $extra = ['parent_reservation_id' => $parentId, 'retouch_free_fee' => $check['free_fee']];
                break;
            default:
                $total = $amount;
        }
        if ($payType !== 'retouch' && $total < 10000) $this->fail(422, 'INVALID_AMOUNT', '금액을 확인해 주세요.');
        $pct = (int) ($in['deposit_pct'] ?? 0);
        if ($total > 0) {
            $min = $this->rules()->int('quote.deposit_min_pct');
            $max = $this->rules()->int('quote.deposit_max_pct');
            if ($pct < $min || $pct > $max) $this->fail(422, 'INVALID_DEPOSIT_PCT', "예약금 비율은 {$min}~{$max}% 사이로 정해 주세요.");
        } else {
            $pct = 0;
        }
        try {
            $start = Carbon::parse((string) $in['starts_at'], 'Asia/Seoul')->timezone(config('app.timezone'))->seconds(0);
        } catch (\Throwable) {
            $this->fail(422, 'INVALID_START', '시술 일시를 확인해 주세요.');
        }
        // 견적 유효기간 = min(발송 + 24시간, 시술 − 12시간). 시술까지 12시간이 안 남았으면 보낼 수 없다
        $closeHours = $this->rules()->int('quote.close_hours');
        $close = $start->copy()->subHours($closeHours);
        if (now()->gte($close)) $this->fail(422, 'START_TOO_SOON', "시술 {$closeHours}시간 전까지만 견적을 보낼 수 있어요. 시술 일시를 더 뒤로 정해 주세요.");
        $validUntil = now()->addHours($this->rules()->int('quote.valid_hours'))->seconds(0);
        if ($validUntil->gt($close)) $validUntil = $close->copy();
        if ($start->gt(now()->addDays(365))) $this->fail(422, 'START_TOO_LATE', '시술 일시는 1년 안으로 정해 주세요.');
        return [
            'total' => $total, 'deposit' => intdiv($total * $pct, 100), 'deposit_pct' => $pct,
            'items' => [['label' => $label, 'amount' => $total]],
            'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes), 'valid_until' => $validUntil,
            'extra' => $extra,
        ];
    }

    /**
     * 리터치 요건(기획안 F02 · 수수료 정책): 이 작가가 이 고객에게 한 완료 시술이어야 하고(다른 사람의 문신은 대상이 아님),
     * 수수료 0%는 ① 원래 시술 완료 후 N개월 안 ② 그 시술의 첫 리터치 ③ 원래 금액의 N% 이하일 때만.
     */
    public function retouchCheck(int $artist, int $customer, int $parentId, int $amount): array
    {
        $p = $parentId ? $this->db()->table('starttoo_rsv_reservations')->where('id', $parentId)->first() : null;
        if (!$p || (int) $p->artist_id !== $artist || (int) $p->customer_id !== $customer || $p->status !== 'completed' || $p->pay_type === 'retouch') {
            $this->fail(422, 'RETOUCH_PARENT', '리터치할 시술을 골라 주세요. 이 고객에게 내가 한 완료 시술만 고를 수 있어요.');
        }
        $months = $this->rules()->int('fee.retouch_months');
        $maxPct = $this->rules()->int('fee.retouch_max_pct');
        $within = $p->completed_at && Carbon::parse($p->completed_at)->addMonthsNoOverflow($months)->isFuture();
        $first = !$this->db()->table('starttoo_rsv_reservations')->where('parent_id', $p->id)
            ->whereNotIn('status', ['cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired'])->exists();
        $limit = intdiv((int) $p->total * $maxPct, 100);
        return ['parent' => $p, 'within' => $within, 'first' => $first, 'limit' => $limit, 'under_limit' => $amount <= $limit,
            'free_fee' => $within && $first && $amount <= $limit];
    }

    /** 우회 방지: 진행 중인 박스페이가 있는 고객에게 새 박스페이 견적 → 운영 큐(판정 화면)에 기록(기획안 F05, 작가 제19조 제7호) */
    public function flagBoxOverlap(int $artist, int $customer, int $quoteId): void
    {
        $project = $this->db()->table('starttoo_rsv_projects')->where('artist_id', $artist)->where('customer_id', $customer)->where('status', 'active')->first();
        if (!$project) return;
        $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $project->id)->orderBy('id')->value('id');
        if (!$first) return;
        $this->db()->table('starttoo_rsv_appeals')->insert([
            'reservation_id' => $first, 'kind' => 'box_overlap', 'user_id' => $artist, 'reason' => 'new_box_quote',
            'details' => "진행 중인 박스페이 작품(#{$project->id}, 예상 {$project->planned_sessions}회)이 있는 고객에게 새 박스페이 견적(#{$quoteId})을 보냈어요.",
            'status' => 'pending', 'decide_by' => app(BusinessDays::class)->addServiceDays(now(), $this->rules()->int('ops.report_decide_days')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * 결제 예약 견적은 판매자(셀러 · 서브몰) 등록이 승인되고 정산 계좌가 확인된 작가만 보낼 수 있다(기획안 F06 4단계).
     * 그전에 결제를 받으면 작가에게 지급할 수 없는 돈이 생긴다.
     */
    /**
     * 앱 결제(결제 예약 견적 · 예약금 결제) 사용 여부(STARTTOO_PAYMENTS_ENABLED, 2026-12-15 결정: 출시는 끔).
     * 끄면 견적은 기존 방식(견적 → 예약 요청 → 작가 확정)만 쓰고, 돈은 작가가 직접 받는다. 코드는 남겨 두고 나중에 다시 켠다.
     */
    public static function paymentsEnabled(): bool
    {
        return (bool) config('starttoo.payments_enabled', false);
    }

    public function assertPaymentsEnabled(): void
    {
        if (!self::paymentsEnabled()) {
            $this->fail(409, 'PAYMENTS_OFF', '지금은 앱 결제를 쓰지 않아요. 견적과 예약 요청으로 진행해 주세요.');
        }
    }

    public function sellerReady(int $artist): bool
    {
        $a = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first(['status', 'bank_account', 'kyc_status']);
        return $a && $a->status === 'approved' && !empty($a->bank_account) && $a->kyc_status === 'verified';
    }

    private function assertSellerReady(int $artist): void
    {
        // 자격 철회 소명 기간에는 새 견적을 보낼 수 없다(작가 약관 제23조 제2항)
        if (app(ArtistApplications::class)->revokePending($artist)) {
            $this->fail(409, 'ARTIST_REVOKE_PENDING', '자격 철회 소명 기간에는 새 견적을 보낼 수 없어요. MY › 1:1 문의로 소명해 주세요.');
        }
        if (!$this->sellerReady($artist)) {
            $this->fail(409, 'SELLER_NOT_READY', '판매자 등록과 정산 계좌 확인을 마쳐야 결제 예약 견적을 보낼 수 있어요.');
        }
    }

    private function hm(int $minutes): string
    {
        return trim(($minutes >= 60 ? intdiv($minutes, 60) . '시간' : '') . ($minutes % 60 ? ' ' . ($minutes % 60) . '분' : ''));
    }

    /** 작가 단위 잠금(트랜잭션 안에서). 같은 작가의 시간대 확인 · 결제 확정을 한 줄로 세운다 */
    public function lockArtist(int $artist): void
    {
        $this->db()->table('starttoo_users')->where('id', $artist)->lockForUpdate()->first(['id']);
    }

    /** 같은 작가의 (시작~끝)이 확정 · 입금 대기 예약이나 유효한 결제 예약 견적과 겹치면 막는다 */
    public function assertSlotFree(int $artist, Carbon $start, Carbon $end, ?int $exceptQuote = null, ?int $exceptReservation = null): void
    {
        $reserved = $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)->whereIn('status', self::HOLDING)
            ->when($exceptReservation, fn ($q) => $q->where('id', '!=', $exceptReservation))
            ->where('starts_at', '<', $end)->whereRaw('COALESCE(ends_at, starts_at) > ?', [$start])->exists();
        $held = $this->db()->table('starttoo_quotes')->where('artist_id', $artist)->whereNotNull('pay_type')
            ->whereNull('superseded_at')->whereNull('cancelled_at')->whereNull('reservation_id')->where('valid_until', '>', now())
            ->when($exceptQuote, fn ($q) => $q->where('id', '!=', $exceptQuote))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
        // 기존 방식 예약(작가 확정)도 같은 시작 시각대를 피한다
        $legacy = $this->db()->table('starttoo_bookings')->where('artist_id', $artist)->whereIn('status', ['confirmed', 'change_requested'])
            ->where('starts_at', '>=', $start)->where('starts_at', '<', $end)->exists();
        if ($reserved || $held || $legacy) $this->fail(409, 'SLOT_TAKEN', '그 시간에는 이미 다른 예약이나 견적이 있어요. 다른 시간을 골라 주세요.');
    }

    /**
     * A-QUO-01 견적 보내기 화면 준비: 규칙(예약금 비율 · 유효 시간 · 수수료), 추천 시간(내 가용 시간 중 가까운 것),
     * 시술 장소(상점), 고객 이름. 추천 시간에서 이미 잡힌 시간은 busy=true.
     */
    public function quoteForm(int $viewer, int $consultationId): array
    {
        $room = app(Consultations::class)->room($viewer, $consultationId);
        if ((int) $room->artist_id !== $viewer) $this->fail(403, 'QUOTE_ARTIST_ONLY', '상담 받은 작가만 견적을 보낼 수 있어요.');
        // 앱 결제를 끈 동안: 앱은 이 값을 보고 기존 방식 견적 화면을 연다
        if (!self::paymentsEnabled()) return ['payments_enabled' => false];
        $this->assertSellerReady($viewer);
        [$feePct, $feeReason] = $this->feeFor(now());
        $validHours = $this->rules()->int('quote.valid_hours');
        $closeHours = $this->rules()->int('quote.close_hours');
        // 시술 12시간 전까지 견적을 보낼 수 있다(유효기간은 그 시각에서 끊긴다)
        $earliest = now()->addHours($closeHours);
        $slots = $this->suggestSlots($viewer, $earliest, 9);
        $customer = $this->db()->table('starttoo_users')->where('id', $room->customer_id)->value('nickname');
        return [
            'payments_enabled' => true,
            'customer' => ['id' => (int) $room->customer_id, 'name' => $customer ?? ''],
            'shop' => $this->seller($viewer),
            'rules' => [
                'deposit_min_pct' => $this->rules()->int('quote.deposit_min_pct'), 'deposit_max_pct' => $this->rules()->int('quote.deposit_max_pct'),
                'valid_hours' => $validHours, 'close_hours' => $closeHours, 'fee_pct' => $feePct, 'fee_reason' => $feeReason,
                'earliest_start' => $earliest->toIso8601String(),
                'hourly_unit_minutes' => $this->rules()->int('hourly.unit_minutes'),
                'hourly_cap_pct' => $this->rules()->int('hourly.cap_pct'),
                'retouch_months' => $this->rules()->int('fee.retouch_months'),
                'retouch_max_pct' => $this->rules()->int('fee.retouch_max_pct'),
                'box_plan_changes_max' => $this->rules()->int('box.plan_changes_max'),
            ],
            'pay_types' => self::QUOTE_PAY_TYPES,
            'slots' => $slots,
            // 리터치할 수 있는 시술: 이 작가가 이 고객에게 한 완료 예약(리터치 제외)과 0% 요건
            'retouch_candidates' => $this->db()->table('starttoo_rsv_reservations as r')->leftJoin('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
                ->where('r.artist_id', $viewer)->where('r.customer_id', $room->customer_id)->where('r.status', 'completed')->where('r.pay_type', '!=', 'retouch')
                ->orderByDesc('r.completed_at')->limit(20)->get(['r.id', 'r.total', 'r.completed_at', 'q.subject'])
                ->map(function ($p) use ($viewer, $room) {
                    $c = $this->retouchCheck($viewer, (int) $room->customer_id, (int) $p->id, 0);
                    return ['id' => (int) $p->id, 'subject' => $p->subject, 'total' => (int) $p->total,
                        'completed_at' => $p->completed_at ? Carbon::parse($p->completed_at)->toIso8601String() : null,
                        'within' => $c['within'], 'first' => $c['first'], 'limit' => $c['limit']];
                })->all(),
            // 우회 방지: 같은 고객과 진행 중인 박스페이가 있으면 경고(기획안 F05, 약관 제26조 7호)
            'ongoing_box' => $this->db()->table('starttoo_rsv_projects')->where('artist_id', $viewer)->where('customer_id', $room->customer_id)
                ->where('status', 'active')->exists(),
        ];
    }

    /**
     * 작가 가용 시간(휴무 요일 · 특정 휴무일 · 시작 가능 시간) 중 $earliest 이후 가까운 시간 $count 개.
     * 이미 잡힌 시간은 busy=true. $exceptReservation 의 시간은 비어 있는 것으로 본다(일정 변경 때 자기 예약).
     */
    public function suggestSlots(int $artist, Carbon $earliest, int $count, ?int $exceptReservation = null): array
    {
        $bookings = app(Bookings::class);
        $own = $exceptReservation ? $this->db()->table('starttoo_rsv_reservations')->where('id', $exceptReservation)->value('starts_at') : null;
        $ownKey = $own ? Carbon::parse($own)->format('Y-m-d H:i') : null;
        $slots = [];
        for ($m = 0, $month = $earliest->copy()->startOfMonth(); $m < 3 && count($slots) < $count; $m++, $month->addMonthNoOverflow()) {
            $a = $bookings->availability($artist, $month->format('Y-m'));
            $taken = (array) $a['taken'];
            $day = Carbon::parse($a['month'].'-01');
            for (; $day->format('Y-m') === $a['month'] && count($slots) < $count; $day->addDay()) {
                if (in_array($day->dayOfWeekIso, $a['closed_weekdays'], true) || in_array($day->toDateString(), $a['closures'], true)) continue;
                foreach ($a['start_times'] as $time) {
                    $at = Carbon::parse($day->toDateString().' '.$time);
                    if ($at->lte($earliest)) continue;
                    if ($ownKey === $at->format('Y-m-d H:i')) continue;
                    $slots[] = ['starts_at' => $at->toIso8601String(), 'busy' => in_array($time, $taken[$day->toDateString()] ?? [], true)];
                    if (count($slots) >= $count) break;
                }
            }
        }
        return $slots;
    }

    /** 작가가 보낸 결제 예약 견적을 취소(결제 전만). 시간대가 풀린다 */
    public function cancelQuote(int $viewer, int $quoteId): array
    {
        $quote = $this->db()->transaction(function () use ($viewer, $quoteId) {
            $q = $this->db()->table('starttoo_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            if (!$q || (int) $q->artist_id !== $viewer || empty($q->pay_type)) $this->fail(404, 'QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
            if ($q->reservation_id) $this->fail(409, 'QUOTE_RESERVED', '결제가 진행된 견적은 취소할 수 없어요.');
            if ($q->cancelled_at || $q->superseded_at) $this->fail(409, 'ALREADY_HANDLED', '이미 처리된 견적이에요.');
            $this->db()->table('starttoo_quotes')->where('id', $q->id)->update(['cancelled_at' => now()]);
            app(Timers::class)->cancel('quote_expire', 'quote', (int) $q->id);
            app(Consultations::class)->systemMessage((int) $q->consultation_id, $viewer, '작가가 견적을 취소했어요.',
                ['event' => 'quote_cancelled', 'quote_id' => (int) $q->id], $this->quotedCase($q), 'consulting');
            return $q;
        }, 3);
        return ['quote_id' => (int) $quote->id, 'state' => 'cancelled'];
    }

    /** 타이머: 24시간 동안 결제가 없으면 만료 안내(시간대는 valid_until 이 지나면 자동으로 풀린다) */
    public function expireQuote(int $quoteId): void
    {
        $this->db()->transaction(function () use ($quoteId) {
            $q = $this->db()->table('starttoo_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            if (!$q || $q->reservation_id || $q->cancelled_at || $q->superseded_at) return;
            if (Carbon::parse($q->valid_until)->gt(now())) return;
            app(Consultations::class)->systemMessage((int) $q->consultation_id, (int) $q->artist_id, '견적 유효기간이 지나 만료됐어요.',
                ['event' => 'quote_expired', 'quote_id' => (int) $q->id], $this->quotedCase($q), 'consulting');
        }, 3);
    }

    /** 상담 건이 「견적 도착」일 때만 「상담 중」으로 되돌린다(종료된 건을 다시 열지 않게) */
    private function quotedCase(object $q): ?int
    {
        if (!$q->case_id) return null;
        $status = $this->db()->table('starttoo_consultation_cases')->where('id', $q->case_id)->value('status');
        return $status === 'quoted' ? (int) $q->case_id : null;
    }

    // ── 결제 전(고객) ─────────────────────────────

    /** C-RSV-01 견적 확인: 금액 · 남은 시간 · 취소 기준 · 판매자 · 고지 · 결제 가능 여부 */
    public function checkout(int $viewer, int $quoteId): array
    {
        $this->assertPaymentsEnabled();
        $q = $this->quoteFor($viewer, $quoteId);
        $reason = $this->unpayableReason($q, $viewer);
        $start = Carbon::parse($q->starts_at);
        $gateway = app(PaymentGateway::class);
        return [
            'consultation_id' => (int) $q->consultation_id,
            'quote' => app(Consultations::class)->quoteDetail($viewer, (int) $q->consultation_id, (int) $q->id)['quote'],
            'amounts' => ['total' => (int) $q->total, 'deposit' => (int) $q->deposit, 'balance' => (int) $q->total - (int) $q->deposit,
                'points_available' => app(Points::class)->available($viewer),
                'points_max' => app(Points::class)->maxFor($viewer, (int) $q->deposit)],
            'cancel_policy' => $this->cancelTable($start, now()),
            // 일정 변경 요청 마감(시술 − reschedule.before_hours). 이미 지났으면 앱이 「일정 변경 불가」
            'change_deadline' => $start->copy()->subHours($this->rules()->int('reschedule.before_hours') ?: 24)->toIso8601String(),
            'seller' => $this->seller((int) $q->artist_id),
            'notices' => $this->notices(),
            // 결제 전 본인확인 · 만 19세 확인 상태(identity_required · underage 이면 앱이 본인인증을 연다)
            'identity' => app(IdentityVerifications::class)->summary($viewer),
            // 개인정보 제3자 제공 동의 내용(처리방침 제4조 제2항)
            'privacy_provide' => ['to' => '예약한 작가', 'purpose' => self::PROVIDE_PURPOSE, 'items' => self::PROVIDE_ITEMS, 'retention' => self::PROVIDE_RETENTION],
            'payable' => $reason === null, 'unpayable_reason' => $reason,
            'methods' => array_keys(array_filter($gateway->clientConfig()['channels'])),
            // 박스페이 중도 해지 규칙(결제 전 고지, 약관 제17조 제1항 · 제31조)
            'box_terms' => $q->pay_type === 'box' ? $this->boxTerms([], (int) $q->total, (int) ($q->planned_sessions ?? 0)) : null,
        ];
    }

    /** 이 예약으로 적립된 금액(earn) − 회수(revoke). 적립 전이면 0 */
    private function pointsEarned(int $reservationId): int
    {
        return max(0, (int) $this->db()->table('starttoo_point_ledger')->where('reservation_id', $reservationId)
            ->whereIn('kind', ['earn', 'revoke'])->sum('amount'));
    }

    /**
     * 박스페이 해지 규칙: 고객 사유 위약금 = min(다음 회차분, 정산하지 않은 금액 × terminate_pct%),
     * 마지막 시술 뒤 idle_days일 + 알림 뒤 idle_grace_days일 미예약이면 고객 사유 해지. $snapshot 이 있으면 계약 때 값
     */
    private function boxTerms(array $snapshot, int $total, int $planned): array
    {
        $rule = fn (string $k) => array_key_exists($k, $snapshot) ? (int) $snapshot[$k] : $this->rules()->int($k);
        return [
            'planned_sessions' => $planned, 'session_amount' => $planned > 0 ? intdiv($total, $planned) : $total,
            'terminate_pct' => $rule('box.terminate_pct'), 'idle_days' => $rule('box.idle_days'),
            'idle_grace_days' => $rule('box.idle_grace_days'), 'withdrawal_days' => $rule('cancel.withdrawal_days'),
        ];
    }

    /**
     * 결제 준비: 동의 두 가지를 기록하고 결제 ID 를 만든다. 두 기기에서 동시에 준비해도 되고, 먼저 승인된 하나만 확정된다.
     * 반환값으로 앱이 결제창을 띄운다(비밀값 없음).
     */
    public function prepare(int $viewer, int $quoteId, array $input): array
    {
        $this->assertPaymentsEnabled();
        // TODO(결제 재개 전): 노쇼 예약 제한(Bookings 의 403 BOOKING_NOSHOW_RESTRICTED)을 이 결제 예약 경로에도 넣어야 한다.
        // 지금은 결제를 꺼 둬 이 경로를 쓰지 않으므로 고치지 않는다(2026-12-15 5차 검토 메모).
        $this->assertConsents($input);
        $method = (string) ($input['method'] ?? '');
        if (!isset(self::METHODS[$method])) $this->fail(422, 'INVALID_METHOD', '결제 수단을 골라 주세요.');
        $points = (int) ($input['points'] ?? 0);
        if ($points < 0) $this->fail(422, 'POINTS_INVALID', '적립금 금액을 확인해 주세요.');
        $gateway = app(PaymentGateway::class);
        $channel = $gateway->clientConfig()['channels'][$method] ?? null;
        if (!$gateway->configured() || !$channel) $this->fail(503, 'PAYMENT_UNAVAILABLE', '지금은 이 결제 수단을 쓸 수 없어요.');

        return $this->db()->transaction(function () use ($viewer, $quoteId, $method, $channel, $gateway, $points) {
            $q = $this->db()->table('starttoo_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            if (!$q || (int) $q->customer_id !== $viewer || empty($q->pay_type)) $this->fail(404, 'QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
            $reason = $this->unpayableReason($q, $viewer);
            if ($reason !== null) $this->fail(409, 'QUOTE_UNPAYABLE', $this->reasonMessage($reason), ['reason' => $reason]);
            // 적립금: 보유액 · 한도(예약금의 points.use_max_pct) 안에서. 실제 차감은 예약이 만들어질 때(sync)
            $max = app(Points::class)->maxFor($viewer, (int) $q->deposit);
            if ($points > $max) $this->fail(422, 'POINTS_OVER', '쓸 수 있는 적립금은 최대 '.number_format($max).'원이에요.', ['points_max' => $max]);
            $amount = (int) $q->deposit - $points;
            if ($amount < 100) $this->fail(422, 'DEPOSIT_TOO_SMALL', '결제할 금액이 너무 적어요. 적립금을 줄여 주세요.');
            $attempt = (int) $this->db()->table('starttoo_pay_payments')->where('quote_id', $q->id)->count() + 1;
            $orderId = $gateway->newOrderId('deposit', (int) $q->id, $attempt);
            $now = now();
            // 가상계좌 입금 기한: 3시간, 견적 유효기간이 더 짧으면 그때까지
            $vaDue = $now->copy()->addHours($this->rules()->int('payment.va_hours'));
            if ($vaDue->gt(Carbon::parse($q->valid_until))) $vaDue = Carbon::parse($q->valid_until);
            $this->db()->table('starttoo_pay_payments')->insert([
                'reservation_id' => null, 'quote_id' => $q->id, 'customer_id' => $viewer, 'kind' => 'deposit', 'order_id' => $orderId,
                'provider' => 'portone', 'method' => $method, 'amount' => $amount, 'points_used' => $points, 'status' => 'ready',
                'va_due_at' => $method === 'virtual_account' ? $vaDue : null,
                'consent' => json_encode($this->consentRecord($q, $now), JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $client = $gateway->clientConfig();
            return [
                'payment_id' => $orderId, 'store_id' => $client['store_id'], 'channel_key' => $channel,
                'pay_method' => self::METHODS[$method], 'order_name' => mb_substr('스타투 예약금 · '.$q->subject, 0, 50),
                'total_amount' => $amount, 'currency' => 'KRW',
                'virtual_account_due' => $method === 'virtual_account' ? $vaDue->toIso8601String() : null,
                'customer_id' => (string) $viewer,
                // 가상계좌 발급에 구매자 이름이 필요하다(실명 확인 전이라 닉네임)
                'customer_name' => (string) ($this->db()->table('starttoo_users')->where('id', $viewer)->value('nickname') ?? ''),
                'quote_valid_until' => Carbon::parse($q->valid_until)->toIso8601String(),
            ];
        }, 3);
    }

    /**
     * C-PAY-10 잔금 결제 준비. 작가가 잔금을 올렸으면(증액) 고객이 동의해야 적용되고,
     * 거절하면 원래 잔금으로 결제하고 차액 분쟁 건을 자동으로 만든다(F04).
     */
    public function prepareBalance(int $viewer, int $reservationId, array $input): array
    {
        $method = (string) ($input['method'] ?? '');
        if (!isset(self::METHODS[$method])) $this->fail(422, 'INVALID_METHOD', '결제 수단을 골라 주세요.');
        $gateway = app(PaymentGateway::class);
        $channel = $gateway->clientConfig()['channels'][$method] ?? null;
        if (!$gateway->configured() || !$channel) $this->fail(503, 'PAYMENT_UNAVAILABLE', '지금은 이 결제 수단을 쓸 수 없어요.');

        $result = $this->db()->transaction(function () use ($viewer, $reservationId, $input, $method, $channel, $gateway) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if (!$r || (int) $r->customer_id !== $viewer) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
            if ($r->status !== 'performed') $this->fail(409, 'ALREADY_HANDLED', '결제할 잔금이 없어요.');
            if ($r->balance_paused_at) $this->fail(409, 'APPEAL_PENDING', '작업 시간 이의를 확인하고 있어요. 판정 뒤에 결제할 수 있어요.');
            if ($r->balance_due_at && Carbon::parse($r->balance_due_at)->isPast()) $this->fail(409, 'BALANCE_DUE_PASSED', '잔금 결제 기한이 지났어요.');
            $openVa = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('kind', 'balance')
                ->where('status', 'va_issued')->where('va_due_at', '>', now())->exists();
            if ($openVa) $this->fail(409, 'VA_PENDING', '입금 대기 중인 가상계좌가 있어요.');
            if ($r->balance_proposed !== null) {
                if (!array_key_exists('accept_increase', $input)) $this->fail(422, 'INCREASE_DECISION', '작가가 바꾼 잔금에 동의하는지 골라 주세요.');
                $accept = filter_var($input['accept_increase'], FILTER_VALIDATE_BOOLEAN);
                $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update(
                    ($accept ? ['balance' => (int) $r->balance_proposed, 'total' => (int) $r->deposit + (int) $r->balance_proposed] : [])
                    + ['balance_proposed' => null, 'updated_at' => now()]);
                // 타임제 120% 초과분은 동의하지 않으면 청구하지 않는 것으로 끝(분쟁 아님, 약관 제7조 제2항)
                if (!$accept && !$r->over_minutes) {
                    $this->db()->table('starttoo_rsv_appeals')->insert([
                        'reservation_id' => $r->id, 'kind' => 'balance_dispute', 'user_id' => $viewer, 'reason' => 'increase_declined',
                        'details' => '작가 증액 ' . number_format((int) $r->balance) . '원 → ' . number_format((int) $r->balance_proposed) . '원에 고객이 동의하지 않음. 사유: ' . ($r->balance_change_reason ?? '-'),
                        'status' => 'pending', 'decide_by' => app(BusinessDays::class)->addServiceDays(now(), $this->rules()->int('ops.report_decide_days')),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->first();
            }
            $amount = (int) $r->balance;
            if ($amount < 100) $this->fail(422, 'BALANCE_TOO_SMALL', '결제할 잔금이 너무 적어요. 작가에게 문의해 주세요.');
            $attempt = (int) $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('kind', 'balance')->count() + 1;
            $orderId = $gateway->newOrderId('balance', (int) $r->id, $attempt);
            $vaDue = now()->addHours($this->rules()->int('payment.va_hours'));
            if ($r->balance_due_at && $vaDue->gt(Carbon::parse($r->balance_due_at))) $vaDue = Carbon::parse($r->balance_due_at);
            $this->db()->table('starttoo_pay_payments')->insert([
                'reservation_id' => $r->id, 'quote_id' => $r->quote_id, 'customer_id' => $viewer, 'kind' => 'balance', 'order_id' => $orderId,
                'provider' => 'portone', 'method' => $method, 'amount' => $amount, 'points_used' => 0, 'status' => 'ready',
                'va_due_at' => $method === 'virtual_account' ? $vaDue : null,
                'consent' => json_encode(['agreed_at' => now()->toIso8601String(), 'balance' => $amount], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $subject = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('subject') ?? '타투 시술';
            $client = $gateway->clientConfig();
            return [
                'payment_id' => $orderId, 'store_id' => $client['store_id'], 'channel_key' => $channel, 'pay_method' => self::METHODS[$method],
                'order_name' => mb_substr('스타투 잔금 · ' . $subject, 0, 50), 'total_amount' => $amount, 'currency' => 'KRW',
                'virtual_account_due' => $method === 'virtual_account' ? $vaDue->toIso8601String() : null,
                'customer_id' => (string) $viewer, 'customer_name' => (string) ($this->db()->table('starttoo_users')->where('id', $viewer)->value('nickname') ?? ''),
                'quote_valid_until' => null,
            ];
        }, 3);
        return $result;
    }

    /** 잔금 결제 반영(sync 트랜잭션 안) */
    private function applyBalance(object $p, array $remote, string $status, array $base, ?string &$toCancel): void
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $p->reservation_id)->lockForUpdate()->first();
        switch ($status) {
            case 'VIRTUAL_ACCOUNT_ISSUED':
                if ($p->status !== 'ready') return;
                $va = $remote['method'] ?? [];
                $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'va_issued',
                    'va_info' => app(Pii::class)->encryptJson(['bank' => $va['bank'] ?? null, 'account' => $va['accountNumber'] ?? null,
                        'holder' => $va['remitteeName'] ?? null, 'expired_at' => $va['expiredAt'] ?? null])]);
                return;
            case 'PAID':
                $amount = (int) ($remote['amount']['total'] ?? -1);
                $problem = ($remote['currency'] ?? 'KRW') !== 'KRW' || $amount !== (int) $p->amount ? 'amount_mismatch'
                    : ($r->status !== 'performed' ? 'reservation_closed' : null);
                if ($problem) { $toCancel = $problem; $this->markCancelPending($p, $problem, $base); return; }
                $paidAt = isset($remote['paidAt']) ? Carbon::parse($remote['paidAt']) : now();
                $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'paid', 'paid_at' => $paidAt]);
                $fresh = app(ReservationStates::class)->transition((int) $r->id, 'completed', 'payment.paid', ['actor_type' => 'customer', 'actor_id' => (int) $p->customer_id]);
                app(ReservationFulfillment::class)->log((int) $r->id, 'balance_paid', 'customer', (int) $p->customer_id, ['amount' => (int) $p->amount]);
                app(ReservationActions::class)->afterCompleted($fresh);
                $room = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('consultation_id');
                if ($room) app(Consultations::class)->systemMessage((int) $room, (int) $p->customer_id, '잔금 결제가 끝나 예약이 완료됐어요.',
                    ['event' => 'rsv_completed', 'reservation_id' => (int) $r->id]);
                return;
            case 'FAILED':
                if ($p->status === 'ready') $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'failed']);
                return;
            case 'CANCELLED':
                if ($p->status !== 'cancelled') $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'cancelled']);
                return;
        }
    }

    /** 앱이 결제창을 닫은 뒤 부른다. 결과는 결제대행사 조회로 정한다 */
    public function complete(int $viewer, string $orderId): array
    {
        $p = $this->db()->table('starttoo_pay_payments')->where('order_id', $orderId)->first();
        if (!$p || (int) $p->customer_id !== $viewer) $this->fail(404, 'PAYMENT_NOT_FOUND', '결제를 찾을 수 없어요.');
        $this->sync($orderId);
        return $this->paymentView($this->db()->table('starttoo_pay_payments')->where('order_id', $orderId)->first());
    }

    // ── 결제 반영(앱 완료 · 웹훅 공통, 멱등) ─────────

    public function sync(string $orderId): void
    {
        $local = $this->db()->table('starttoo_pay_payments')->where('order_id', $orderId)->first();
        if (!$local) {
            // 우리가 만들지 않은 결제 ID(고아 결제) — 기록만 하고 운영 대사(Phase 4)에서 본다
            Log::warning('starttoo payment sync: unknown order', ['order_id' => $orderId]);
            return;
        }
        $remote = app(PaymentGateway::class)->find($orderId);
        if ($remote === null) return; // 결제창만 열고 닫음
        $status = (string) ($remote['status'] ?? '');

        $toCancel = null;
        $this->db()->transaction(function () use ($orderId, $remote, $status, &$toCancel) {
            $p = $this->db()->table('starttoo_pay_payments')->where('order_id', $orderId)->lockForUpdate()->first();
            if (in_array($p->status, ['paid', 'partial_cancelled', 'cancelled', 'failed', 'cancel_pending'], true) && $status !== 'CANCELLED') return;
            $base = ['provider_payment_id' => $remote['transactionId'] ?? $p->provider_payment_id, 'raw' => json_encode($this->safeRaw($remote), JSON_UNESCAPED_UNICODE), 'updated_at' => now()];
            // 잔금 결제(C-PAY-10)는 따로
            if ($p->kind === 'balance') { $this->applyBalance($p, $remote, $status, $base, $toCancel); return; }
            $q = $this->db()->table('starttoo_quotes')->where('id', $p->quote_id)->lockForUpdate()->first();
            $this->lockArtist((int) $q->artist_id);

            switch ($status) {
                case 'VIRTUAL_ACCOUNT_ISSUED':
                    if ($p->status !== 'ready') return;
                    $problem = $this->confirmProblem($p, $q, $remote, now());
                    if ($problem) { $toCancel = $problem; $this->markCancelPending($p, $problem, $base); return; }
                    $va = $remote['method'] ?? [];
                    $rsv = $this->createReservation($q, 'awaiting_deposit', 'payment.va_issued');
                    app(Points::class)->use((int) $p->customer_id, (int) $p->points_used, (int) $rsv->id, (int) $p->id);
                    $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + [
                        'status' => 'va_issued', 'reservation_id' => $rsv->id,
                        'va_info' => app(Pii::class)->encryptJson(['bank' => $va['bank'] ?? null, 'account' => $va['accountNumber'] ?? null,
                            'holder' => $va['remitteeName'] ?? null, 'expired_at' => $va['expiredAt'] ?? null]),
                    ]);
                    app(Timers::class)->schedule('va_expire', 'reservation', (int) $rsv->id, Carbon::parse($p->va_due_at ?? now()->addHours(3)));
                    return;

                case 'PAID':
                    $paidAt = isset($remote['paidAt']) ? Carbon::parse($remote['paidAt']) : now();
                    $problem = $this->confirmProblem($p, $q, $remote, $paidAt);
                    if ($problem) { $toCancel = $problem; $this->markCancelPending($p, $problem, $base); return; }
                    if ($p->status === 'va_issued' && $p->reservation_id) {
                        // 가상계좌 입금 → 입금 대기 예약 확정
                        $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'paid', 'paid_at' => $paidAt]);
                        app(ReservationStates::class)->transition((int) $p->reservation_id, 'confirmed', 'payment.paid', ['actor_type' => 'customer', 'actor_id' => (int) $p->customer_id]);
                        app(Timers::class)->cancel('va_expire', 'reservation', (int) $p->reservation_id);
                        $this->afterConfirmed((int) $p->reservation_id, $q);
                        return;
                    }
                    $rsv = $this->createReservation($q, 'confirmed', 'payment.paid');
                    app(Points::class)->use((int) $p->customer_id, (int) $p->points_used, (int) $rsv->id, (int) $p->id);
                    $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'paid', 'paid_at' => $paidAt, 'reservation_id' => $rsv->id]);
                    $this->afterConfirmed((int) $rsv->id, $q);
                    return;

                case 'FAILED':
                    if ($p->status === 'ready') $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'failed']);
                    return;

                case 'CANCELLED':
                    if ($p->status !== 'cancelled') {
                        $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'cancelled']);
                        // 입금 대기 중 가상계좌가 취소되면 예약도 끝낸다(시간대 해제) · 쓴 적립금 복원
                        if ($p->status === 'va_issued' && $p->reservation_id) {
                            $this->releaseAwaiting((int) $p->reservation_id, $q, 'timer.va_expire');
                            app(Points::class)->restore((int) $p->id, (int) $p->points_used);
                        }
                    }
                    return;
            }
        }, 3);

        if ($toCancel) $this->cancelAtGateway($orderId, $toCancel, $status === 'VIRTUAL_ACCOUNT_ISSUED');
    }

    /** 타이머: 가상계좌 입금 기한이 지남 → 예약 만료, 가상계좌 발급 취소, 견적이 유효하면 다시 결제 가능 */
    public function onVaExpired(int $reservationId): void
    {
        $orderId = null;
        $this->db()->transaction(function () use ($reservationId, &$orderId) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->first();
            if (!$r || $r->status !== 'awaiting_deposit') return;
            $q = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->lockForUpdate()->first();
            $p = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $reservationId)->where('status', 'va_issued')->lockForUpdate()->first();
            if ($p) {
                $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update(['status' => 'cancelled', 'cancel_reason' => 'va_expired', 'updated_at' => now()]);
                app(Points::class)->restore((int) $p->id, (int) $p->points_used);
                $orderId = $p->order_id;
            }
            $this->releaseAwaiting($reservationId, $q, 'timer.va_expire');
        }, 3);
        if ($orderId) {
            try {
                app(PaymentGateway::class)->cancelVirtualAccount($orderId);
            } catch (\Throwable $e) {
                Log::warning('starttoo va cancel failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            }
        }
    }

    // ── 예약 조회 ───────────────────────────────

    /** C-RSV-02 · C-RSV-10 · 작가 예약 상세 = 예약 확인서(앱 문서) */
    public function detail(int $viewer, int $id): array
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        if (!$r || ((int) $r->customer_id !== $viewer && (int) $r->artist_id !== $viewer)) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
        return $this->view($r, $viewer, true);
    }

    /**
     * 탭 조건(정렬 없음). 목록 · 탭 숫자 · 스튜디오 대시보드가 같이 쓴다.
     * 앱의 기존 예약 탭과 같은 이름(고객: upcoming · past · cancelled / 작가: action · check · confirmed · cancelled · all)
     */
    public function scoped(int $viewer, bool $artist, string $tab): \Illuminate\Database\Query\Builder
    {
        $q = $this->db()->table('starttoo_rsv_reservations')->where($artist ? 'artist_id' : 'customer_id', $viewer);
        match ($tab) {
            'upcoming' => $q->whereIn('status', ['awaiting_deposit', 'confirmed', 'no_show_pending', 'performed']),
            // 12-16 작가 「예약 확정」: 시술 시각 전만, 「확인 필요」(고객 변경 요청 · 오늘 시술)와 겹치지 않게
            'confirmed' => $q->whereIn('status', ['awaiting_deposit', 'confirmed'])->where('starts_at', '>', now())
                // change_by 는 NULL 일 수 있어 NOT(...) 대신 풀어서 쓴다(NULL 비교로 빠지지 않게)
                ->where(fn ($y) => $y->where('status', 'awaiting_deposit')
                    ->orWhere(fn ($z) => $z->where(fn ($c) => $c->whereNull('change_by')->orWhere('change_by', '<>', 'customer'))
                        ->where('starts_at', '>', now()->endOfDay()))),
            'past' => $q->whereIn('status', ['completed', 'no_show', 'balance_unpaid']),
            'cancelled' => $q->whereIn('status', ['cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired']),
            // 작가 「처리 필요」 · 「확인 필요」: 고객 일정 변경 요청 · 오늘(지난) 시술
            'action', 'check' => $q->where('status', 'confirmed')
                ->where(fn ($y) => $y->where('change_by', 'customer')->orWhere('starts_at', '<=', now()->endOfDay())),
            default => null,
        };
        return $q;
    }

    /** 내 예약 목록(role=customer | artist) */
    public function list(int $viewer, array $input): array
    {
        $tab = (string) ($input['tab'] ?? 'all');
        $q = $this->scoped($viewer, ($input['role'] ?? 'customer') === 'artist', $tab);
        $now = now();
        match ($tab) {
            'upcoming', 'confirmed', 'action', 'check' => $q->orderBy('starts_at'),
            'past' => $q->orderByDesc('starts_at'),
            'cancelled' => $q->orderByDesc('updated_at'),
            // 「전체」: 앞으로 예약(가까운 순) → 지난 예약(최근 순). Bookings::list 와 같은 정렬
            default => $q->orderByRaw('starts_at < ?', [$now])->orderByRaw('case when starts_at >= ? then starts_at end', [$now])->orderByDesc('starts_at'),
        };
        $rows = $q->limit(100)->get();
        return ['items' => $rows->map(fn ($r) => $this->view($r, $viewer, false) + [
            'change_requested' => $r->change_by === 'customer' && $r->change_starts_at !== null,
        ])->all()];
    }

    // ── 내부 ────────────────────────────────────

    private function quoteFor(int $viewer, int $quoteId): object
    {
        $q = $this->db()->table('starttoo_quotes')->where('id', $quoteId)->first();
        if (!$q || empty($q->pay_type) || ((int) $q->customer_id !== $viewer && (int) $q->artist_id !== $viewer)) {
            $this->fail(404, 'QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
        }
        return $q;
    }

    /** null 이면 결제 가능 */
    private function unpayableReason(object $q, int $viewer): ?string
    {
        if ((int) $q->customer_id !== $viewer) return 'not_customer';
        if ((int) $q->artist_id === $viewer) return 'self';
        if ($q->reservation_id) {
            $status = $this->db()->table('starttoo_rsv_reservations')->where('id', $q->reservation_id)->value('status');
            if (in_array($status, ReservationStates::CANCELLED, true)) return 'reservation_cancelled';
            return $status === 'awaiting_deposit' ? 'awaiting_deposit' : 'reserved';
        }
        if ($q->cancelled_at) return 'cancelled';
        if ($q->superseded_at) return 'superseded';
        if (Carbon::parse($q->valid_until)->lte(now())) return 'expired';
        if (!$this->artistPayable((int) $q->artist_id)) return 'artist_unavailable';
        // 작가 자격 철회 소명 기간: 이미 보낸 견적도 결제를 막는다(작가 약관 제23조 제2항)
        if (app(ArtistApplications::class)->revokePending((int) $q->artist_id)) return 'artist_paused';
        $customerStatus = $this->db()->table('starttoo_users')->where('id', $viewer)->value('status');
        if ($customerStatus !== 'active') return 'customer_restricted';
        // 결제 전 본인확인 · 만 19세 확인(서비스 약관 제7조 · 제16조, 부칙: 기존 회원은 첫 결제 전)
        $identity = app(IdentityVerifications::class);
        if (!$identity->isVerified($viewer)) return 'identity_required';
        if (!$identity->isAdult($viewer)) return 'underage';
        return null;
    }

    /** 작가가 결제를 받을 수 있는지: 활동 중 회원 + 아티스트 승인 상태(자격 철회 · 철회 대기 끝난 작가는 불가) */
    private function artistPayable(int $artist): bool
    {
        $u = $this->db()->table('starttoo_users')->where('id', $artist)->first(['status', 'artist_status']);
        return $u && $u->status === 'active' && $u->artist_status === 'approved';
    }

    private function reasonMessage(string $reason): string
    {
        return match ($reason) {
            'expired' => '견적이 만료됐어요.',
            'superseded' => '새 견적이 도착했어요. 새 견적을 확인해 주세요.',
            'cancelled' => '작가가 견적을 취소했어요.',
            'reserved' => '이미 결제된 견적이에요.',
            'awaiting_deposit' => '입금 대기 중인 가상계좌가 있어요.',
            'artist_unavailable' => '지금은 이 작가에게 예약할 수 없어요.',
            'artist_paused' => '지금은 결제할 수 없어요.',
            'customer_restricted' => '지금은 예약할 수 없는 상태예요.',
            'self' => '본인 견적은 결제할 수 없어요.',
            'identity_required' => '결제하려면 본인인증이 필요해요.',
            'underage' => '만 19세 이상만 예약할 수 있어요.',
            default => '결제할 수 없는 견적이에요.',
        };
    }

    /** 결제 승인 뒤 확정 전 확인. 문제가 있으면 사유 코드(→ 결제 취소) */
    private function confirmProblem(object $p, object $q, array $remote, Carbon $at): ?string
    {
        $amount = (int) ($remote['amount']['total'] ?? -1);
        if (($remote['currency'] ?? 'KRW') !== 'KRW' || $amount !== (int) $p->amount) return 'amount_mismatch';
        if ((int) $q->deposit !== (int) $p->amount + (int) $p->points_used) return 'amount_mismatch';
        // 가상계좌 입금 대기로 이미 이 결제가 잡고 있는 경우는 통과
        if ($q->reservation_id && (int) $q->reservation_id !== (int) $p->reservation_id) return 'duplicate';
        if ($q->cancelled_at || $q->superseded_at) return 'quote_closed';
        // 결제창을 연 사이 적립금을 다른 결제에 썼거나 소멸했으면 확정하지 않는다
        if (!$p->reservation_id && (int) $p->points_used > 0 && app(Points::class)->available((int) $p->customer_id) < (int) $p->points_used) return 'points_unavailable';
        if (!$p->reservation_id && Carbon::parse($q->valid_until)->lt($at)) return 'quote_expired';
        if (!$this->artistPayable((int) $q->artist_id)) return 'artist_unavailable';
        // 결제창을 연 사이 소명 요청이 시작됐으면 새 예약을 만들지 않는다(이미 입금 대기 중인 가상계좌 예약은 그대로)
        if (!$p->reservation_id && app(ArtistApplications::class)->revokePending((int) $q->artist_id)) return 'artist_unavailable';
        if (!$p->reservation_id) {
            try {
                $this->assertSlotFree((int) $q->artist_id, Carbon::parse($q->starts_at), Carbon::parse($q->ends_at), (int) $q->id);
            } catch (HttpResponseException) {
                return 'slot_taken';
            }
        }
        return null;
    }

    private function markCancelPending(object $p, string $reason, array $base): void
    {
        $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update($base + ['status' => 'cancel_pending', 'cancel_reason' => $reason]);
    }

    /** 확정할 수 없는 결제는 바로 전액 취소. 실패하면 cancel_pending 으로 남아 운영 대사(고아 결제)에서 처리 */
    private function cancelAtGateway(string $orderId, string $reason, bool $unpaidVirtualAccount = false): void
    {
        try {
            // 입금 전 가상계좌는 「발급 취소」, 승인된 결제는 전액 취소
            $unpaidVirtualAccount
                ? app(PaymentGateway::class)->cancelVirtualAccount($orderId)
                : app(PaymentGateway::class)->cancel($orderId, null, '예약 확정 불가('.$reason.')');
            $this->db()->table('starttoo_pay_payments')->where('order_id', $orderId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('starttoo auto cancel failed', ['order_id' => $orderId, 'reason' => $reason, 'error' => $e->getMessage()]);
        }
    }

    private function createReservation(object $q, string $status, string $cause): object
    {
        [$feePct, $feeReason] = $this->feeFor(now());
        // 리터치 0% 요건을 견적 때 판정해 저장했으면 수수료 0%(기획안 F06)
        if ($q->pay_type === 'retouch' && !empty($q->retouch_free_fee)) [$feePct, $feeReason] = [0, 'retouch'];
        $extra = match ($q->pay_type) {
            'hourly' => ['hourly_rate' => $q->hourly_rate, 'est_minutes' => $q->est_minutes],
            'retouch' => ['parent_id' => $q->parent_reservation_id],
            default => [],
        };
        if ($q->pay_type === 'box') {
            // 박스페이 작품: 첫 회차 예약과 함께 만든다
            $projectId = (int) $this->db()->table('starttoo_rsv_projects')->insertGetId([
                'artist_id' => $q->artist_id, 'customer_id' => $q->customer_id, 'quote_id' => $q->id, 'subject' => $q->subject,
                'pay_type' => 'box', 'total' => $q->total, 'planned_sessions' => (int) $q->planned_sessions,
                'session_minutes' => (int) $q->duration_minutes, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $extra = ['project_id' => $projectId, 'session_no' => 1];
        }
        $rsv = app(ReservationStates::class)->create([
            'quote_id' => $q->id, 'artist_id' => $q->artist_id, 'customer_id' => $q->customer_id, 'pay_type' => $q->pay_type,
            'status' => $status, 'starts_at' => $q->starts_at, 'ends_at' => $q->ends_at,
            'total' => $q->total, 'deposit' => $q->deposit, 'balance' => (int) $q->total - (int) $q->deposit,
            'fee_rate' => $feePct / 100, 'fee_reason' => $feeReason,
            'policy_versions' => json_encode($this->policyVersions(), JSON_UNESCAPED_UNICODE),
            'rules_snapshot' => json_encode($this->rules()->snapshot(self::SNAPSHOT_RULES), JSON_UNESCAPED_UNICODE),
        ] + $extra, $cause, ['actor_type' => 'customer', 'actor_id' => (int) $q->customer_id]);
        $this->db()->table('starttoo_quotes')->where('id', $q->id)->update(['reservation_id' => $rsv->id]);
        app(Timers::class)->cancel('quote_expire', 'quote', (int) $q->id);
        return $rsv;
    }

    /**
     * 무료 리터치(총액 0원 견적): 결제 없이 고객이 승인하면 바로 확정(약관 제5조 제2항).
     * 동의 3가지는 결제 견적과 같게 받는다.
     */
    public function approveFree(int $viewer, int $quoteId, array $input): array
    {
        $this->assertPaymentsEnabled();
        $this->assertConsents($input);
        return $this->db()->transaction(function () use ($viewer, $quoteId) {
            $q = $this->db()->table('starttoo_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            if (!$q || (int) $q->customer_id !== $viewer || empty($q->pay_type)) $this->fail(404, 'QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
            if ((int) $q->total !== 0) $this->fail(409, 'QUOTE_NEEDS_PAYMENT', '예약금을 결제해야 하는 견적이에요.');
            $reason = $this->unpayableReason($q, $viewer);
            if ($reason !== null) $this->fail(409, 'QUOTE_UNPAYABLE', $this->reasonMessage($reason), ['reason' => $reason]);
            $this->lockArtist((int) $q->artist_id);
            $this->assertSlotFree((int) $q->artist_id, Carbon::parse($q->starts_at), Carbon::parse($q->ends_at), (int) $q->id);
            $rsv = $this->createReservation($q, 'confirmed', 'customer.approve_free');
            // 결제가 없으니 동의 기록은 예약에 남긴다
            $this->db()->table('starttoo_rsv_reservations')->where('id', $rsv->id)
                ->update(['consent' => json_encode($this->consentRecord($q, now()), JSON_UNESCAPED_UNICODE)]);
            $this->afterConfirmed((int) $rsv->id, $q);
            return ['reservation_id' => (int) $rsv->id];
        }, 3);
    }

    /**
     * 결제(무료 승인) 전 동의. 앱 견적 확인 화면의 체크 항목과 키가 하나씩 맞는다(기획안 F02).
     * - agree_notice: 취소 · 환불 기준과 위약금 확인
     * - agree_withdrawal_limit: 시술이 시작되면 청약철회 불가(전자상거래법 제17조 제2항 제5호)
     * - agree_age_id: 만 19세 이상 · 시술 당일 신분증 제시(나이는 본인인증으로 따로 확인)
     * - agree_privacy_provide: 개인정보 제3자 제공(예약한 작가, 처리방침 제4조 제2항 · 개인정보 보호법 제17조)
     */
    public const CONSENT_KEYS = ['agree_notice', 'agree_withdrawal_limit', 'agree_age_id', 'agree_privacy_provide'];

    private function assertConsents(array $input): void
    {
        foreach (self::CONSENT_KEYS as $key) {
            if (($input[$key] ?? false) !== true) {
                $this->fail(422, 'CONSENT_REQUIRED', '확인 항목에 모두 동의해야 예약할 수 있어요. 앱을 최신 버전으로 업데이트해 주세요.', ['missing' => $key]);
            }
        }
    }

    /** 동의 기록(기획안 F03: 동의 시각 · 문구 버전 · 제3자 제공 내용 증빙) */
    private function consentRecord(object $q, Carbon $at): array
    {
        return [
            'agreed_at' => $at->toIso8601String(), 'consent_text_version' => '2026-12-11b',
            'notice' => true, 'withdrawal_limit' => true, 'age_id' => true,
            'privacy_provide' => ['to_artist_id' => (int) $q->artist_id, 'items' => self::PROVIDE_ITEMS, 'retention' => self::PROVIDE_RETENTION],
            'policy_versions' => $this->policyVersions(), 'notice_items' => array_column($this->notices(), 'key'),
        ];
    }

    /** 처리방침 제4조 제2항 표와 같은 문구(앱 동의 화면에도 그대로 보여 준다) */
    public const PROVIDE_ITEMS = '이름(또는 닉네임), 휴대전화번호(서비스 안심번호 사용 시 제외), 예약 일시, 견적 · 결제 내역, 상담 내용';
    public const PROVIDE_PURPOSE = '예약 확인, 시술 일정 안내, 시술 당일 본인 · 나이 확인';
    public const PROVIDE_RETENTION = '예약 완료 · 취소 후 3개월(작가가 법령에 따라 보관해야 하는 기록은 그 기간)';

    /** 확정 후: 확인서 발송 시각(청약철회 7일 시작) · 채팅 안내 · 상담 건 「예약 확정」 · 알림 */
    private function afterConfirmed(int $reservationId, object $q): void
    {
        $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->update(['receipt_sent_at' => now(), 'updated_at' => now()]);
        app(Consultations::class)->systemMessage((int) $q->consultation_id, (int) $q->customer_id, '예약금 결제가 끝나 예약이 확정됐어요.',
            ['event' => 'reservation_confirmed', 'reservation_id' => $reservationId, 'quote_id' => (int) $q->id],
            $q->case_id ? (int) $q->case_id : null, 'booked');
        $notifier = app(ReservationNotifier::class);
        $this->db()->afterCommit(function () use ($notifier, $q, $reservationId) {
            $notifier->send((int) $q->customer_id, 'reservation_confirmed_customer', ['push'], [], $reservationId);
            $notifier->send((int) $q->artist_id, 'reservation_confirmed_artist', ['push'], [], $reservationId);
        });
    }

    /** 입금 대기 예약을 끝내고, 견적이 아직 유효하면 다시 결제할 수 있게 연결을 푼다 */
    private function releaseAwaiting(int $reservationId, ?object $q, string $cause): void
    {
        try {
            app(ReservationStates::class)->transition($reservationId, 'expired', $cause, ['actor_type' => 'system']);
        } catch (HttpResponseException $e) {
            if ($e->getResponse()->getStatusCode() !== 409) throw $e;
        }
        if ($q && (int) $q->reservation_id === $reservationId) {
            $this->db()->table('starttoo_quotes')->where('id', $q->id)->update(['reservation_id' => null]);
            if (Carbon::parse($q->valid_until)->gt(now())) {
                app(Timers::class)->schedule('quote_expire', 'quote', (int) $q->id, Carbon::parse($q->valid_until), [], 'r'.$reservationId);
            }
        }
    }

    /** [요율(%), 사유] — 베타 기간(fee.beta_until 전 확정)은 베타 요율 */
    private function feeFor(Carbon $at): array
    {
        $until = Carbon::parse((string) $this->rules()->get('fee.beta_until', $at));
        return $at->lt($until) ? [$this->rules()->int('fee.beta_pct', $at), 'beta'] : [$this->rules()->int('fee.base_pct', $at), 'base'];
    }

    /** 지금 게시된 약관 버전(종류별 최신). 아직 등록 전이면 시행일만 */
    public function policyVersions(): array
    {
        $rows = $this->db()->table('starttoo_policy_versions')->whereNotNull('published_at')->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')->get(['id', 'kind', 'version']);
        $out = [];
        foreach ($rows as $r) $out[$r->kind] ??= ['id' => (int) $r->id, 'version' => $r->version];
        return $out ?: ['terms_effective' => (string) config('starttoo.privacy.effective')];
    }

    /** 취소 기준 표(지금 결제하면: 확인서가 지금 나간다고 보고 계산). 계산은 CancelPolicy 한 곳에서 */
    private function cancelTable(Carbon $start, Carbon $from): array
    {
        return CancelPolicy::table(CancelPolicy::rules(), $start, $from, $from);
    }

    /**
     * 판매자(작가) 표시. 법정 표시(서비스 약관 제17조 제1항, 전자상거래법 제20조 제2항)는 판매자 등록(A-SET-01) 정보로 채운다.
     * - 사업자: 상호 · 대표자 · 사업자등록번호 · 연락처 · 사업장 주소
     * - 개인 판매자: 사업자가 아니라는 사실 + 성명(가림). 연락처 · 주소는 분쟁 때 요청하면 회사가 알려 준다
     */
    public function seller(int $artist, bool $withAddress = false): array
    {
        $u = $this->db()->table('starttoo_users')->where('id', $artist)->first(['id', 'nickname']);
        $account = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first(['seller_type', 'status', 'business_info']);
        $shop = $this->db()->table('starttoo_shops')->where('user_id', $artist)->first(['activity_name', 'studio_name', 'area', 'address', 'address_detail']);
        return [
            'artist_id' => $artist, 'name' => $u->nickname ?? '',
            'activity_name' => $shop->activity_name ?? null, 'studio_name' => $shop->studio_name ?? null,
            // 시술 장소는 상점 주소로 고정. 전체 주소는 예약 확정 뒤 고객 · 작가에게만
            'area' => $shop->area ?? null,
            'address' => $withAddress && $shop && $shop->address ? trim($shop->address.' '.($shop->address_detail ?? '')) : null,
            'seller_type' => $account->seller_type ?? null, // business · individual · null(등록 전)
            'business' => $this->sellerLegal($artist, $account),
        ];
    }

    /** 판매자 법정 정보(등록 전이면 null) */
    private function sellerLegal(int $artist, ?object $account): ?array
    {
        if (!$account) return null;
        $info = $account->business_info ? (app(Pii::class)->decryptJson($account->business_info) ?: []) : [];
        if ($account->seller_type === 'business') {
            return [
                'type' => 'business',
                'company_name' => $info['company_name'] ?? null, 'representative' => $info['representative'] ?? null,
                'business_number' => $info['business_number'] ?? null, 'phone' => $info['phone'] ?? null,
                'address' => $info['address'] ?? null, 'mail_order_number' => $info['mail_order_number'] ?? null,
            ];
        }
        $name = app(IdentityVerifications::class)->realName($artist);
        return ['type' => 'individual', 'name' => $name ? Pii::maskName($name) : null];
    }

    /** 결제 버튼 위 고지(서비스 제17조 제1항). key 는 동의 기록에 남긴다 */
    private function notices(): array
    {
        return [
            ['key' => 'intermediary', 'text' => '스타투는 통신판매중개자이며, 시술의 당사자는 작가(판매자)예요. 시술에 대한 책임은 작가에게 있어요.'],
            ['key' => 'deposit', 'text' => '지금은 예약금만 결제하고, 잔금은 시술 후 앱에서 결제해요.'],
            ['key' => 'cancel', 'text' => '취소하면 위 취소 기준에 따라 환불돼요.'],
            ['key' => 'offline', 'text' => '앱 밖에서 따로 결제하면 보호를 받을 수 없어요.'],
        ];
    }

    private function view(object $r, int $viewer, bool $full): array
    {
        $states = app(ReservationStates::class);
        $quote = $r->quote_id ? $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->first(['id', 'subject', 'consultation_id']) : null;
        $out = [
            'id' => (int) $r->id, 'status' => $r->status, 'status_label' => $states->label($r->status),
            'role' => (int) $r->artist_id === $viewer ? 'artist' : 'customer',
            'pay_type' => $r->pay_type, 'subject' => $quote->subject ?? null, 'consultation_id' => $quote ? (int) $quote->consultation_id : null,
            'starts_at' => Carbon::parse($r->starts_at)->toIso8601String(), 'ends_at' => $r->ends_at ? Carbon::parse($r->ends_at)->toIso8601String() : null,
            'total' => (int) $r->total, 'deposit' => (int) $r->deposit, 'balance' => (int) $r->balance,
            'artist' => $this->seller((int) $r->artist_id, $full && in_array($r->status, ['confirmed', 'no_show_pending', 'performed', 'completed'], true)),
            // 작가에게는 고객 닉네임(예약 목록 · 상세)
            'customer_name' => (int) $r->artist_id === $viewer ? $this->db()->table('starttoo_users')->where('id', $r->customer_id)->value('nickname') : null,
        ];
        if (!$full) return $out;
        $payments = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->orderBy('id')->get();
        $rules = $r->rules_snapshot ? json_decode($r->rules_snapshot, true) : [];
        return $out + [
            'confirmed_at' => $r->confirmed_at ? Carbon::parse($r->confirmed_at)->toIso8601String() : null,
            'receipt_sent_at' => $r->receipt_sent_at ? Carbon::parse($r->receipt_sent_at)->toIso8601String() : null,
            'payments' => $payments->map(fn ($p) => $this->paymentView($p, (int) $r->customer_id === $viewer))->all(),
            'cancel_policy' => $this->cancelTableFrom($rules, Carbon::parse($r->starts_at), $r->receipt_sent_at ? Carbon::parse($r->receipt_sent_at) : null),
            'notices' => $this->notices(),
            // 박스페이 해지 규칙(확정 화면 고지, 계약 때 값)
            'box_terms' => $r->pay_type === 'box' && $r->project_id ? $this->boxTerms($rules, (int) $r->total,
                (int) $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->value('planned_sessions')) : null,
            // 완료 때 받은 적립금(완료 화면 「적립금 N원 적립」, 약관 제33조). 회수분을 뺀 값
            'points_earned' => $r->status === 'completed' && (int) $r->customer_id === $viewer ? $this->pointsEarned((int) $r->id) : null,
            // 수수료율은 작가에게만
            'fee_pct' => (int) $r->artist_id === $viewer && $r->fee_rate !== null ? round((float) $r->fee_rate * 100, 2) : null,
        ] + $this->phase2View($r, $viewer, $rules);
    }

    /** Phase 2: 일정 변경 · 시술 당일 · 잔금 · 노쇼 · 이의 상태와 지금 할 수 있는 일(앱 버튼) */
    private function phase2View(object $r, int $viewer, array $rules): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $asArtist = (int) $r->artist_id === $viewer;
        $start = Carbon::parse($r->starts_at);
        $now = now();
        $confirmed = $r->status === 'confirmed';
        $freeReschedule = app(ReservationActions::class)->freeReschedule($r);
        $beforeHours = (int) ($rules['reschedule.before_hours'] ?? 24);
        $noShowOpen = $start->copy()->addMinutes((int) ($rules['noshow.open_minutes'] ?? 30));
        $appeals = $this->db()->table('starttoo_rsv_appeals')->where('reservation_id', $r->id)->orderBy('id')->get()
            ->map(fn ($a) => ['id' => (int) $a->id, 'kind' => $a->kind, 'status' => $a->status, 'decision' => $a->decision,
                'created_at' => $iso($a->created_at), 'decide_by' => $iso($a->decide_by)])->all();
        $pendingAppeal = fn (string $kind) => collect($appeals)->contains(fn ($a) => $a['kind'] === $kind && $a['status'] === 'pending');
        $noShowDue = $r->status === 'no_show_pending'
            ? $this->db()->table('starttoo_timers')->where('kind', 'noshow_appeal')->where('subject_type', 'reservation')->where('subject_id', $r->id)
                ->whereIn('status', ['pending', 'running'])->value('due_at') : null;
        return [
            'change' => $r->change_starts_at ? ['starts_at' => $iso($r->change_starts_at), 'by' => $r->change_by, 'due_at' => $iso($r->change_due_at),
                'mine' => ($r->change_by === 'artist') === $asArtist] : null,
            'customer_changes_left' => max(0, (int) ($rules['reschedule.max'] ?? 1) - (int) $r->customer_changes),
            'change_deadline' => $start->copy()->subHours($beforeHours)->toIso8601String(),
            // 화면 고정 문구 대신 쓰는 규칙값(예약 때 저장한 값)
            'balance_due_hours' => (int) ($rules['balance.due_hours'] ?? 72),
            'noshow_open_minutes' => (int) ($rules['noshow.open_minutes'] ?? 30),
            'session_confirm_hours' => (int) ($rules['box.session_confirm_hours'] ?? 72),
            'proposal_rejected' => $r->proposal_rejected_at !== null,
            'id_check' => $r->id_check, 'balance_due_at' => $iso($r->balance_due_at),
            'balance_original' => $r->balance_original !== null ? (int) $r->balance_original : null,
            'balance_proposed' => $r->balance_proposed !== null ? (int) $r->balance_proposed : null,
            'balance_change_reason' => $r->balance_change_reason,
            'no_show_opens_at' => $noShowOpen->toIso8601String(), 'no_show_appeal_due' => $iso($noShowDue),
            'cancel_reason' => $r->cancel_reason, 'cancel_tier' => $r->cancel_tier,
            // Phase 3: 박스페이 회차 · 타임제 시간 · 리터치
            'project_id' => $r->project_id ? (int) $r->project_id : null, 'session_no' => $r->session_no ? (int) $r->session_no : null,
            'session_status' => $r->session_status, 'session_amount' => $r->session_amount !== null ? (int) $r->session_amount : null,
            'session_confirm_due' => $iso($r->session_confirm_due),
            'hourly_rate' => $r->hourly_rate ? (int) $r->hourly_rate : null, 'est_minutes' => $r->est_minutes ? (int) $r->est_minutes : null,
            'actual_minutes' => $r->actual_minutes ? (int) $r->actual_minutes : null, 'over_minutes' => $r->over_minutes ? (int) $r->over_minutes : null,
            'hourly_cap_pct' => (int) ($rules['hourly.cap_pct'] ?? 120), 'hourly_unit_minutes' => (int) ($rules['hourly.unit_minutes'] ?? 30),
            'balance_paused' => $r->balance_paused_at !== null, 'parent_id' => $r->parent_id ? (int) $r->parent_id : null,
            'cancel_reason' => $r->cancel_reason, 'cancel_tier' => $r->cancel_tier,
            'appeals' => $appeals,
            'refunds' => $this->db()->table('starttoo_pay_refunds')->where('reservation_id', $r->id)->orderBy('id')->get()
                ->map(fn ($f) => ['amount' => (int) $f->amount, 'status' => $f->status, 'due_at' => $iso($f->due_at), 'completed_at' => $iso($f->completed_at),
                    'delay_interest' => (int) $f->delay_interest, 'delay_transfer' => (int) $f->delay_transfer])->all(),
            // 지금 누를 수 있는 버튼(서버가 다시 확인한다)
            // 운영 재확정(노쇼 이의 인정 · 일정 재조정) 뒤 새 일정 전: 마감 · 횟수 없이 한 번 변경, 노쇼 처리 막음
            'free_reschedule' => $freeReschedule,
            'can' => $asArtist ? [
                'cancel' => $confirmed,
                'propose_change' => $confirmed && !$r->change_starts_at && ($freeReschedule || $now->lt($start)),
                'answer_change' => $confirmed && $r->change_by === 'customer',
                'id_check' => $confirmed && $r->id_check !== 'ok' && $now->gte($start->copy()->subHours(2)),
                'complete' => $confirmed && $r->id_check === 'ok' && $now->gte($start),
                'no_show' => $confirmed && !$freeReschedule && $now->gte($noShowOpen),
            ] : [
                'cancel' => in_array($r->status, ['awaiting_deposit', 'confirmed'], true) && $now->lt($start),
                'request_change' => $confirmed && !$r->change_starts_at && ($freeReschedule
                    || ((int) $r->customer_changes < (int) ($rules['reschedule.max'] ?? 1) && $now->lt($start->copy()->subHours($beforeHours)))),
                'answer_change' => $confirmed && $r->change_by === 'artist',
                'pay_balance' => $r->status === 'performed' && !$r->balance_paused_at && (!$r->balance_due_at || Carbon::parse($r->balance_due_at)->isFuture()),
                'noshow_appeal' => $r->status === 'no_show_pending' && !$pendingAppeal('noshow'),
                'artist_absent' => $confirmed && !$freeReschedule && $now->gte($start) && !$pendingAppeal('artist_absent'),
                'time_dispute' => $r->pay_type === 'hourly' && $r->status === 'performed' && !$r->balance_paused_at,
                'answer_session' => $r->session_status === 'awaiting_confirm',
                // 시술 불만 신고(잔금 화면): 시술 완료 처리 뒤, 판정 전 신고가 없을 때
                'service_complaint' => in_array($r->status, ['performed', 'completed'], true) && !$pendingAppeal('service_complaint'),
            ],
        ];
    }

    /** 예약에 저장된 규칙(rules_snapshot)으로 만든 취소 기준 표. 확인서 전이면 청약철회는 시술까지(cancelQuote 와 같은 판단) */
    public function cancelTableFrom(array $rules, Carbon $start, ?Carbon $receipt): array
    {
        return CancelPolicy::table(CancelPolicy::rules($rules), $start, $receipt);
    }

    private function paymentView(object $p, bool $withAccount = true): array
    {
        $va = $withAccount && $p->va_info ? app(Pii::class)->decryptJson($p->va_info) : null;
        return [
            'payment_id' => $p->order_id, 'kind' => $p->kind, 'method' => $p->method, 'amount' => (int) $p->amount,
            'status' => $p->status, 'paid_at' => $p->paid_at ? Carbon::parse($p->paid_at)->toIso8601String() : null,
            'reservation_id' => $p->reservation_id ? (int) $p->reservation_id : null,
            'virtual_account' => $va && $p->status === 'va_issued' ? $va + ['due_at' => $p->va_due_at ? Carbon::parse($p->va_due_at)->toIso8601String() : null] : null,
            'cancel_reason' => $p->cancel_reason,
        ];
    }

    /** 결제대행사 응답에서 카드번호 · 계좌번호 등을 빼고 저장 */
    private function safeRaw(array $remote): array
    {
        return [
            'id' => $remote['id'] ?? null, 'status' => $remote['status'] ?? null, 'transactionId' => $remote['transactionId'] ?? null,
            'amount' => $remote['amount'] ?? null, 'currency' => $remote['currency'] ?? null, 'paidAt' => $remote['paidAt'] ?? null,
            'method_type' => $remote['method']['type'] ?? null, 'pgProvider' => $remote['channel']['pgProvider'] ?? null,
            'receiptUrl' => $remote['receiptUrl'] ?? null,
        ];
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
