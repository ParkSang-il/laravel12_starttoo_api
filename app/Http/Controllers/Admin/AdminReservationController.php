<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\BusinessDays;
use App\Services\Starttoo\PaymentGateway;
use App\Services\Starttoo\ReservationCases;
use App\Services\Starttoo\ReservationStates;
use App\Services\Starttoo\RuleValues;
use App\Support\AdminUi as Ui;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 예약 · 정산 메뉴(디자인 AdminPayments · AdminRsvDetail · AdminRules).
 * - 「결제 예약」: 결제 예약 목록(상태 탭) + 「이전 방식」 탭(결제 도입 전 예약 요청)
 * - 예약 상세: 상태 타임라인 · 견적 스냅샷 · 타이머 · 결제 · 환불 · 정산 줄 · 관련 약관
 * - 규칙값 · 휴일(M-SYS-02 · M-SYS-01)
 */
class AdminReservationController extends AdminBaseController
{
    // 디자인 탭: 전체 · 확정 대기 · 예약 확정 · 변경 요청 · 취소 · 분쟁. 결제 예약에서 「확정 대기」 = 입금 대기,
    // 「변경 요청」은 Phase 2(일정 변경)부터. 「시술 완료」는 따로 두고, 결제 도입 전 예약 요청은 「이전 방식」 탭.
    private const TABS = [
        '전체' => null,
        '확정 대기' => ['awaiting_deposit'],
        '예약 확정' => ['confirmed', 'performed'],
        '취소' => ['cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired'],
        '분쟁' => ['no_show_pending', 'no_show', 'balance_unpaid'],
        '시술 완료' => ['completed'],
        '이전 방식' => 'legacy',
    ];
    private const PILL = ['awaiting_deposit' => 'amber', 'confirmed' => 'blue', 'performed' => 'blue', 'completed' => 'green',
        'no_show_pending' => 'red', 'no_show' => 'red', 'balance_unpaid' => 'red', 'cancelled_customer' => 'gray',
        'cancelled_artist' => 'gray', 'cancelled_admin' => 'gray', 'expired' => 'gray'];
    private const PAY_TYPE = ['fixed' => '정찰', 'box' => '박스페이', 'hourly' => '타임제', 'retouch' => '리터치'];
    private const PAY_METHOD = ['card' => '카드', 'easy_pay' => '간편결제', 'virtual_account' => '가상계좌', 'transfer' => '계좌이체'];
    private const PAY_STATE = ['paid' => ['승인', 'green'], 'va_issued' => ['입금 대기', 'amber'], 'cancel_pending' => ['취소 대기', 'red'],
        'cancelled' => ['취소', 'gray'], 'partial_cancelled' => ['부분 취소', 'gray'], 'failed' => ['실패', 'red'], 'ready' => ['결제 전', 'gray']];
    private const CANCEL_REASON = ['quote_expired' => '견적 만료 후 결제', 'duplicate' => '중복 결제', 'amount_mismatch' => '금액 불일치',
        'quote_closed' => '취소된 견적', 'artist_unavailable' => '작가 이용 불가', 'slot_taken' => '시간대 겹침', 'va_expired' => '입금 기한 지남'];
    private const CAUSE = [
        'payment.paid' => '결제 승인 · 확인서 발송(청약철회 시작)', 'payment.va_issued' => '가상계좌 발급 · 시간대 잡음',
        'timer.va_expire' => '입금 기한 지남', 'timer.noshow_appeal' => '이의 기간 지남', 'timer.balance_due' => '잔금 기한 지남',
        'customer.cancel' => '고객 취소', 'artist.cancel' => '작가 취소', 'artist.perform' => '작가 시술 완료',
        'artist.perform_zero_balance' => '시술 완료 · 잔금 없음', 'artist.no_show' => '작가 노쇼 처리',
        'artist.id_check_failed' => '신분증 확인 불가(고객 사유 취소)', 'change.accepted' => '일정 변경',
    ];
    private const ACTOR = ['customer' => '고객', 'artist' => '작가', 'admin' => '운영', 'system' => '시스템'];

    // 규칙값 화면 탭 순서(디자인)
    private const RULE_TABS = ['견적 · 취소', '시술 · 잔금', '박스페이', '수수료 · 정산', '적립금', '제재 · 운영'];
    // 결제를 켜야 쓰는 규칙값 탭: 결제를 끈 동안 회색 · 저장 막음(2026-12-16)
    private const PAYMENT_RULE_TABS = ['박스페이', '수수료 · 정산', '적립금'];
    private const LEGACY_STATE = ['pending' => ['확정 대기', 'amber'], 'confirmed' => ['예약 확정', 'blue'], 'change_requested' => ['변경 요청', 'amber'],
        'cancelled' => ['취소', 'gray'], 'completed' => ['시술 완료', 'green'], 'rejected' => ['거절', 'red'], 'expired' => ['요청 만료', 'gray']];
    // 정산 줄 상태(콘솔 표시용)
    private const STL_STATE = ['waiting' => '지급 대기', 'batched' => '지급 묶음', 'requested' => '지급 요청', 'held' => '보류', 'carried' => '이월', 'paid' => '지급 완료'];

    // ================================================================ 예약 · 결제

    public function index(Request $request): View
    {
        [$tab, $q, $legacy] = $this->query($request);
        $page = $this->page($request);
        $total = (clone $q)->count();
        $rows = $q->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get()
            ->map(fn ($r) => $legacy ? $this->legacyRow($r) : $this->row($r))->all();

        return view('admin.payments', [
            'kpis' => $this->kpis(), 'rows' => $rows,
            'tabs' => Ui::tabs(array_keys(self::TABS), $tab),
            'pages' => Ui::pages($page, false, (int) ceil($total / self::PER_PAGE)),
            'canExport' => $this->can($request, 'export'),
            'payMode' => $this->payMode(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->need($request, 'export');
        [$tab, $q, $legacy] = $this->query($request);
        $rows = $q->limit(50000)->get()->map(function ($r) use ($legacy) {
            $row = $legacy ? $this->legacyRow($r) : $this->row($r);
            return [$row['id'], $row['customer'], $row['artist'], $row['when'], $row['quote'], $row['deposit'], $row['state'], $row['log']];
        })->all();
        $this->audit($request, '결제', '예약 목록 내보내기', $tab . ' · ' . count($rows) . '건');
        return $this->csv('starttoo-reservations-' . now()->format('Ymd-His') . '.csv',
            ['예약번호', '고객', '작가', '시술 일시', '견적', '예약금', '상태', '최근 변경'], $rows);
    }

    /** 결제 예약 상태 이름: ReservationStates 라벨은 앱 API 에도 나가므로 콘솔에서만 「완료」 → 「시술 완료」로 바꿔 보인다 */
    private function stateLabel(string $status): string
    {
        return $status === 'completed' ? '시술 완료' : app(ReservationStates::class)->label($status);
    }

    private function payMode(): string
    {
        $g = app(PaymentGateway::class);
        return !$g->configured() ? 'off' : (config('starttoo.portone.test_mode') ? 'test' : 'live');
    }

    /** [탭, 쿼리(정렬 포함), 이전 방식인지] */
    private function query(Request $request): array
    {
        $want = (string) $request->query('tab');
        if ($want === '확정') $want = '예약 확정'; // 예전 이름으로 저장된 링크
        $tab = array_key_exists($want, self::TABS) ? $want : '전체';
        $member = ctype_digit((string) $request->query('member', '')) ? (int) $request->query('member') : null;
        if (self::TABS[$tab] === 'legacy') {
            $q = $this->db()->table('starttoo_bookings as b')
                ->leftJoin('starttoo_users as c', 'c.id', '=', 'b.customer_id')
                ->leftJoin('starttoo_users as a', 'a.id', '=', 'b.artist_id')
                ->select('b.*', 'c.nickname as customer_nickname', 'c.status as customer_status', 'a.nickname as artist_nickname')
                ->orderByDesc('b.id');
            if ($member) $q->where(fn ($w) => $w->where('b.customer_id', $member)->orWhere('b.artist_id', $member));
            return [$tab, $q, true];
        }
        $q = $this->db()->table('starttoo_rsv_reservations as r')
            ->leftJoin('starttoo_users as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('starttoo_users as a', 'a.id', '=', 'r.artist_id')
            ->select('r.*', 'c.nickname as customer_nickname', 'c.status as customer_status', 'a.nickname as artist_nickname')
            ->orderByDesc('r.id');
        if (is_array(self::TABS[$tab])) $q->whereIn('r.status', self::TABS[$tab]);
        if ($member) $q->where(fn ($w) => $w->where('r.customer_id', $member)->orWhere('r.artist_id', $member));
        return [$tab, $q, false];
    }

    private function row(object $r): array
    {
        $last = $this->db()->table('starttoo_rsv_events')->where('reservation_id', $r->id)->orderByDesc('id')->first();
        $pay = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('kind', 'deposit')->orderByDesc('id')->first();
        return [
            'id' => Ui::ref('R', $r->id), 'href' => route('admin.payments.show', $r->id),
            'customer' => $r->customer_status === 'withdrawn' ? '(탈퇴 회원)' : ($r->customer_nickname ?? '-'), 'customerHref' => Ui::memberUrl($r->customer_id),
            'artist' => $r->artist_nickname ?? '-', 'artistHref' => Ui::memberUrl($r->artist_id),
            'when' => $this->when($r->starts_at),
            'quote' => Ui::won((int) $r->total),
            'deposit' => Ui::won((int) $r->deposit) . ($pay ? ' · ' . (self::PAY_STATE[$pay->status][0] ?? $pay->status) : ''),
            'state' => $this->stateLabel($r->status), 'pill' => Ui::pill(self::PILL[$r->status] ?? 'gray'),
            'log' => $last ? Ui::date($last->created_at, 'm.d H:i') . ' ' . (self::CAUSE[$last->cause] ?? $last->cause) : '-',
        ];
    }

    private function legacyRow(object $b): array
    {
        $log = match ($b->status) {
            'confirmed' => Ui::date($b->confirmed_at, 'm.d') . ' 작가 확정',
            'change_requested' => Ui::date($b->updated_at, 'm.d H:i') . ' 일정 변경 요청',
            'cancelled' => Ui::date($b->cancelled_at ?? $b->updated_at, 'm.d') . ' ' . (['customer' => '고객', 'artist' => '작가', 'system' => '자동'][$b->cancelled_by] ?? '') . ' 취소',
            'completed' => Ui::date($b->completed_at ?? $b->updated_at, 'm.d') . ' 시술 완료',
            'rejected' => Ui::date($b->updated_at, 'm.d') . ' 작가 거절',
            'expired' => Ui::date($b->updated_at, 'm.d') . ' 확정 기한 만료',
            default => Ui::date($b->created_at, 'm.d H:i') . ' 요청',
        };
        return [
            'id' => Ui::ref('B', $b->id), 'href' => null,
            'customer' => $b->customer_status === 'withdrawn' ? '(탈퇴 회원)' : ($b->customer_nickname ?? '-'), 'customerHref' => Ui::memberUrl($b->customer_id),
            'artist' => $b->artist_nickname ?? '-', 'artistHref' => Ui::memberUrl($b->artist_id),
            'when' => $this->when($b->starts_at), 'quote' => Ui::won((int) $b->total), 'deposit' => '결제 미사용',
            'state' => self::LEGACY_STATE[$b->status][0] ?? $b->status, 'pill' => Ui::pill(self::LEGACY_STATE[$b->status][1] ?? 'gray'),
            'log' => $log,
        ];
    }

    private function when($at): string
    {
        $t = Carbon::parse($at);
        return $t->format('m.d') . ' (' . ['일', '월', '화', '수', '목', '금', '토'][$t->dayOfWeek] . ') ' . $t->format('H:i');
    }

    private function kpis(): array
    {
        $db = $this->db();
        $today = now()->startOfDay();
        $week = now()->subDays(7);
        $rsv = fn () => $db->table('starttoo_rsv_reservations');
        $sent = $db->table('starttoo_quotes')->whereNotNull('pay_type')->where('created_at', '>=', $week)->count();
        $paid = $db->table('starttoo_quotes')->whereNotNull('pay_type')->where('created_at', '>=', $week)->whereNotNull('reservation_id')->count();
        return [
            ['label' => '오늘 예약 확정', 'value' => number_format($rsv()->where('confirmed_at', '>=', $today)->count()),
                'sub' => '어제 ' . number_format($rsv()->whereBetween('confirmed_at', [$today->copy()->subDay(), $today])->count()) . '건'],
            ['label' => '결제 전환율', 'value' => $sent ? round($paid / $sent * 100) . '%' : '-', 'sub' => '보낸 견적 중 결제 · 최근 7일'],
            ['label' => '취소', 'value' => number_format($rsv()->whereIn('status', ['cancelled_customer', 'cancelled_artist', 'cancelled_admin'])->where('closed_at', '>=', $week)->count()),
                'sub' => '최근 7일 · 입금 기한 지남 제외'],
            ['label' => '판정 대기 · 확인 필요', 'value' => number_format($db->table('starttoo_rsv_appeals')->where('status', 'pending')->count()
                + $db->table('starttoo_pay_payments')->where('status', 'cancel_pending')->count()
                + $db->table('starttoo_pay_refunds')->where('status', 'failed')->count()
                + $db->table('starttoo_pay_refunds')->where('delay_transfer_status', 'pending')->count()), 'sub' => '판정 대기 + 자동 취소 실패 + 환불 실패(3회) + 지연배상금 송금 대기'],
        ];
    }

    // ================================================================ 예약 상세

    public function show(Request $request, int $id): View
    {
        $db = $this->db();
        $r = $db->table('starttoo_rsv_reservations')->where('id', $id)->first() ?? abort(404);
        $users = $db->table('starttoo_users')->whereIn('id', [$r->customer_id, $r->artist_id])->pluck('nickname', 'id');
        $shop = $db->table('starttoo_shops')->where('user_id', $r->artist_id)->first(['studio_name', 'activity_name']);
        $quote = $r->quote_id ? $db->table('starttoo_quotes')->where('id', $r->quote_id)->first() : null;
        $rules = json_decode((string) $r->rules_snapshot, true) ?: [];
        $policies = json_decode((string) $r->policy_versions, true) ?: [];
        $artistName = $users[$r->artist_id] ?? Ui::ref('U', $r->artist_id);
        $artistLabel = ($shop->studio_name ?? '') !== '' ? "{$shop->studio_name}({$artistName})" : $artistName;

        // 상태 타임라인: 견적 발송 + 상태 이벤트
        $timeline = [];
        if ($quote) {
            $timeline[] = ['at' => Ui::date($quote->created_at, 'm.d H:i'), 'move' => '견적 발송',
                'why' => '시간대 ' . (int) round(Carbon::parse($quote->created_at)->diffInHours(Carbon::parse($quote->valid_until), true)) . '시간 잡음', 'who' => '작가 ' . $artistName];
        }
        foreach ($db->table('starttoo_rsv_events')->where('reservation_id', $id)->orderBy('id')->get() as $e) {
            $timeline[] = [
                'at' => Ui::date($e->created_at, 'm.d H:i'),
                'move' => ($e->from_status ? $this->stateLabel($e->from_status) . ' → ' : '') . $this->stateLabel($e->to_status),
                'why' => self::CAUSE[$e->cause] ?? $e->cause,
                'who' => (self::ACTOR[$e->actor_type] ?? $e->actor_type) . match ($e->actor_type) {
                    'customer' => ' ' . ($users[$r->customer_id] ?? ''), 'artist' => ' ' . $artistName, default => '' },
            ];
        }

        // 견적 스냅샷(확정 때 저장한 값)
        $fee = $r->fee_rate !== null ? rtrim(rtrim(number_format((float) $r->fee_rate * 100, 2), '0'), '.') . '%' . ($r->fee_reason === 'beta' ? ' (베타)' : '') : '-';
        $depositPct = $quote->deposit_pct ?? null;
        $snap = [
            ['결제 방식', self::PAY_TYPE[$r->pay_type] ?? $r->pay_type],
            ['총액', Ui::won((int) $r->total)],
            ['예약금', ($depositPct ? $depositPct . '% · ' : '') . Ui::won((int) $r->deposit)],
            ['수수료율', $fee],
            ['취소 기준', isset($rules['cancel.window1_hours'])
                ? intdiv((int) $rules['cancel.window1_hours'], 24) . '일 · ' . intdiv((int) $rules['cancel.window2_hours'], 24) . '일 · 0/'
                    . ($rules['cancel.penalty_mid_pct'] ?? '-') . '/' . ($rules['cancel.penalty_late_pct'] ?? '-') . '%' : '-'],
            ['약관 버전', $policies ? collect($policies)->map(fn ($v, $k) => ($this->policyKind($k)) . ' ' . (is_array($v) ? 'v' . ($v['version'] ?? '') : $v))->implode(' · ') : '-'],
        ];

        // 타이머(이 예약에 걸린 기한)
        $start = Carbon::parse($r->starts_at);
        $timers = [];
        $va = $db->table('starttoo_pay_payments')->where('reservation_id', $id)->where('status', 'va_issued')->value('va_due_at');
        if ($r->status === 'awaiting_deposit' && $va) $timers[] = ['입금 기한', Ui::date($va, 'm.d H:i') . ' · ' . $this->left(Carbon::parse($va)), 'color: #A3301A'];
        // 취소 구간은 앱 · 실제 취소 금액과 같은 계산(CancelPolicy): 청약철회 끝은 시술을 넘지 않고, 지난 구간은 빠진다
        $policy = app(\App\Services\Starttoo\Reservations::class)->cancelTableFrom($rules, $start, $r->receipt_sent_at ? Carbon::parse($r->receipt_sent_at) : null);
        if ($r->receipt_sent_at) {
            $end = Carbon::parse($policy['withdrawal_until']);
            $timers[] = ['청약철회 끝', Ui::date($end, 'm.d H:i') . ' · ' . $this->left($end), ''];
        }
        foreach ($policy['rows'] as $row) {
            // 노쇼 줄은 아래 「노쇼 버튼」과 같은 시각이라 따로 적지 않는다
            if ($row['tier'] === 'noshow') continue;
            $timers[] = [($row['penalty_pct'] ? '위약금 ' . $row['penalty_pct'] . '% 구간' : '전액 환불') . ($row['current'] ? ' · 지금' : ''),
                ($row['from'] ? Ui::date($row['from'], 'm.d H:i') . '부터 ' : '') . Ui::date($row['until'], 'm.d H:i') . '까지', $row['current'] ? 'font-weight: 700' : ''];
        }
        if (isset($rules['noshow.open_minutes'])) {
            $timers[] = ['노쇼 버튼', Ui::date($start->copy()->addMinutes((int) $rules['noshow.open_minutes']), 'm.d H:i') . '부터', ''];
        }
        // 실패한 자동 처리: 작업 이름 · 오류 문구는 개발 정보라 최고 관리자에게만 보인다
        $tech = Ui::showTech($this->admin($request));
        foreach ($db->table('starttoo_timers')->where('subject_type', 'reservation')->where('subject_id', $id)->where('status', 'failed')->get() as $t) {
            $timers[] = ['자동 처리 실패', $tech ? $t->kind . ' · ' . mb_substr((string) $t->last_error, 0, 40) : '개발 담당에게 알려 주세요', 'color: #A3301A'];
        }

        // 결제 · 환불
        $pays = [];
        foreach ($db->table('starttoo_pay_payments')->where('reservation_id', $id)->orderBy('id')->get() as $p) {
            $pays[] = ['at' => Ui::date($p->paid_at ?? $p->created_at, 'm.d H:i'), 'kind' => ($p->kind === 'deposit' ? '예약금' : '잔금') . ' ' . ($p->status === 'paid' ? '승인' : '결제'),
                'method' => self::PAY_METHOD[$p->method] ?? ($p->method ?? '-'), 'amt' => Ui::won((int) $p->amount),
                'key' => $p->provider_payment_id ?: $p->order_id,
                'state' => (self::PAY_STATE[$p->status][0] ?? $p->status) . ($p->cancel_reason ? ' · ' . (self::CANCEL_REASON[$p->cancel_reason] ?? $p->cancel_reason) : ''),
                'pill' => Ui::pill(self::PAY_STATE[$p->status][1] ?? 'gray')];
            if ((int) $p->points_used > 0) {
                $pays[] = ['at' => Ui::date($p->paid_at ?? $p->created_at, 'm.d H:i'), 'kind' => '적립금 사용', 'method' => '적립금',
                    'amt' => Ui::won((int) $p->points_used), 'key' => '—', 'state' => '차감', 'pill' => Ui::pill('gray')];
            }
        }
        foreach ($db->table('starttoo_pay_refunds')->where('reservation_id', $id)->orderBy('id')->get() as $f) {
            $pays[] = ['at' => Ui::date($f->completed_at ?? $f->occurred_at, 'm.d H:i'), 'kind' => '환불', 'method' => '기한 ' . Ui::date($f->due_at, 'm.d'),
                'amt' => '−' . Ui::won((int) $f->amount), 'key' => $f->provider_cancel_id ?: ($f->last_error ? mb_substr($f->last_error, 0, 40) : '—'),
                'state' => ['done' => '환불 완료', 'failed' => '실패 · 재시도 필요', 'requested' => '처리 중'][$f->status] ?? $f->status,
                'pill' => Ui::pill(['done' => 'green', 'failed' => 'red'][$f->status] ?? 'amber'),
                'retry' => $f->status === 'failed' && $this->can($request, 'settle.approve') ? route('admin.refunds.retry', $f->id) : null];
            // 지연배상금: 환불 원금과 별도로 고객 계좌 송금(이전 방식 건은 결제 취소로 보낸 몫도 표시)
            if ((int) $f->delay_interest > 0) {
                $pending = $f->delay_transfer_status === 'pending';
                $pays[] = ['at' => Ui::date($f->delay_transferred_at ?? $f->completed_at, 'm.d H:i'), 'kind' => '지연배상금',
                    'method' => ((int) $f->delay_via_pg > 0 ? '결제 취소 ' . Ui::won((int) $f->delay_via_pg) . ' · ' : '')
                    . '계좌 송금 ' . Ui::won((int) $f->delay_transfer),
                    'amt' => '−' . Ui::won((int) $f->delay_interest), 'key' => $f->delay_transfer_memo ?: '—',
                    'state' => $pending ? '송금 대기' : '지급 완료', 'pill' => Ui::pill($pending ? 'red' : 'green'),
                    'transfer' => $pending && $this->can($request, 'settle.approve') ? route('admin.refunds.delay-transfer', $f->id) : null];
            }
        }

        // 정산 줄(Phase 4 부터 쌓인다)
        $lines = $db->table('starttoo_stl_entries')->where('reservation_id', $id)->orderBy('id')->get()->map(fn ($e) => [
            'kind' => \App\Services\Starttoo\Payouts::TYPE_LABELS[$e->type] ?? $e->type, 'gross' => number_format((int) $e->gross), 'fee' => '−' . number_format((int) $e->fee),
            'pg' => '−' . number_format((int) $e->pg_fee), 'net' => number_format((int) $e->net),
            'due' => $e->pay_by ? Ui::date($e->pay_by, 'm.d') : '-', 'state' => self::STL_STATE[$e->status] ?? $e->status, 'pill' => Ui::pill($e->status === 'paid' ? 'green' : 'gray'),
        ])->all();

        // 관련 약관(화면 · 기능 키 → 조항). 약관 버전이 등록된 뒤 채워진다
        $versionIds = collect($policies)->map(fn ($v) => is_array($v) ? ($v['id'] ?? null) : null)->filter()->values()->all();
        $clauses = [];
        if ($versionIds) {
            $keys = $db->table('starttoo_policy_function_clauses')->where('function_key', 'admin.reservation')->orderBy('sort')->get();
            foreach ($keys as $k) {
                $c = $db->table('starttoo_policy_clauses')->whereIn('policy_version_id', $versionIds)->where('clause_key', $k->clause_key)->first();
                if ($c) $clauses[] = ['key' => $c->clause_key . ($c->article ? ' · ' . $c->article : ''), 'title' => $c->title, 'body' => $c->body];
            }
        }

        // 기한 변경 패널(M-ADJ-01): 지금 값 · 걸려 있는 작업 시각
        $adjust = null;
        if ($this->can($request, 'case.decide')) {
            $project = $r->project_id ? $db->table('starttoo_rsv_projects')->where('id', $r->project_id)->first() : null;
            $local = fn ($v) => $v ? Carbon::parse($v)->format('Y-m-d\TH:i') : '';
            $jobs = [];
            foreach (self::ADJUST_JOBS as $key => $label) {
                [$kind, $type, $stage] = \App\Services\Starttoo\ReservationAdjust::RUNNABLE[$key];
                if ($type === 'project' && !$project) continue;
                if ($key === 'box_session_confirm' && !$r->project_id) continue;
                $tq = $db->table('starttoo_timers')->where('kind', $kind)->where('subject_type', $type)
                    ->where('subject_id', $type === 'project' ? $project->id : $r->id)->where('status', 'pending');
                if ($stage) $tq->where('payload', 'like', '%"stage":"' . $stage . '"%');
                $due = $tq->min('due_at');
                $jobs[] = ['key' => $key, 'label' => $label, 'due' => $due ? Ui::date($due, 'm.d H:i') : '걸린 작업 없음(실행하면 지금 하나 걸고 처리)'];
            }
            $adjust = [
                'starts_at' => $local($r->starts_at), 'ends_at' => $local($r->ends_at), 'terminal' => in_array($r->status, ReservationStates::TERMINAL, true),
                'jobs' => $jobs,
                'project' => $project ? ['id' => (int) $project->id, 'status' => $project->status,
                    'last_session_at' => $local($project->last_session_at), 'idle_notified_at' => $local($project->idle_notified_at)] : null,
            ];
        }

        $this->audit($request, '결제', '예약 상세 열람', 'R-' . $id);
        return view('admin.reservation', [
            'adjust' => $adjust, 'rid' => (int) $r->id,
            'title' => Ui::ref('R', $r->id),
            'sub' => implode(' · ', array_filter([
                self::PAY_TYPE[$r->pay_type] ?? $r->pay_type,
                ($users[$r->customer_id] ?? Ui::ref('U', $r->customer_id)) . ' → ' . $artistLabel,
                Ui::date($r->starts_at, 'm.d') . '(' . ['일', '월', '화', '수', '목', '금', '토'][$start->dayOfWeek] . ') ' . $start->format('H:i'),
                $r->confirmed_at ? '확정 ' . Ui::date($r->confirmed_at, 'm.d H:i') : null,
            ])),
            'customerHref' => Ui::memberUrl($r->customer_id), 'artistHref' => Ui::memberUrl($r->artist_id),
            'state' => $this->stateLabel($r->status), 'stPill' => Ui::pill(self::PILL[$r->status] ?? 'gray'),
            'timeline' => $timeline, 'snap' => $snap, 'timers' => $timers, 'pays' => $pays, 'lines' => $lines,
            'clauses' => $clauses,
            'detections' => $quote ? app(\App\Services\Starttoo\ChatContactGuard::class)->history((int) $quote->consultation_id) : [],
            'verLabel' => $policies ? '이 예약: ' . collect($policies)->map(fn ($v, $k) => is_array($v) ? 'v' . ($v['version'] ?? '') : $v)->implode(' · ') : '약관 버전 등록 전',
        ]);
    }

    private function left(Carbon $t): string
    {
        if ($t->isPast()) return '지남';
        $days = (int) now()->diffInDays($t, true);
        return $days >= 1 ? "{$days}일 남음" : max(1, (int) now()->diffInHours($t, true)) . '시간 남음';
    }

    private function policyKind(string $kind): string
    {
        return ['service' => '서비스', 'artist' => '작가', 'privacy' => '처리방침', 'terms_effective' => '시행일'][$kind] ?? $kind;
    }

    // ================================================================ 노쇼 판정 · 시술 완료 확인(M-NS-01, 디자인 AdminCases)

    private const CASE_TABS = ['판정 대기 전체' => ['pending', null], '노쇼' => ['pending', ['noshow', 'artist_absent']],
        '금액 · 시간' => ['pending', ['balance_dispute', 'time_dispute', 'service_complaint']], '박스페이' => ['pending', ['box_session', 'box_finish', 'box_overlap']], '처리됨' => ['done', null]];
    // 세 번째 값(NS · AB …)은 감사 로그 대상에 저장하는 예전 코드. 화면에는 「종류 #번호」로 보인다(2026-12-16)
    private const CASE_KIND = ['noshow' => ['노쇼 판정', 'amber', 'NS'], 'artist_absent' => ['작가 부재', 'red', 'AB'], 'balance_dispute' => ['잔금 증액', 'blue', 'BD'],
        'time_dispute' => ['시간 이의', 'blue', 'TD'], 'box_session' => ['회차 이의', 'amber', 'BS'], 'box_finish' => ['완성 이의', 'amber', 'BF'], 'box_overlap' => ['우회 의심', 'red', 'BO'],
        'service_complaint' => ['시술 불만', 'red', 'SC']];

    public function cases(Request $request): View
    {
        $db = $this->db();
        $tab = array_key_exists((string) $request->query('tab'), self::CASE_TABS) ? (string) $request->query('tab') : '판정 대기 전체';
        [$status, $kinds] = self::CASE_TABS[$tab];
        $q = $db->table('starttoo_rsv_appeals as a')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'a.reservation_id')
            ->leftJoin('starttoo_users as c', 'c.id', '=', 'r.customer_id')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.artist_id')
            ->select('a.*', 'r.starts_at', 'r.total', 'r.deposit', 'r.pay_type', 'r.status as rsv_status', 'r.customer_id', 'r.artist_id',
                'c.nickname as customer_name', 'u.nickname as artist_name');
        $status === 'pending' ? $q->where('a.status', 'pending')->orderBy('a.decide_by') : $q->where('a.status', '!=', 'pending')->orderByDesc('a.decided_at');
        if ($kinds) $q->whereIn('a.kind', $kinds);
        $rows = $q->limit(100)->get();
        $selId = (int) $request->query('sel', 0);
        $sel = $rows->firstWhere('id', $selId) ?? $rows->first();

        $list = $rows->map(function ($a) use ($sel) {
            $daysLeft = $a->decide_by ? (int) floor(now()->startOfDay()->diffInDays(Carbon::parse($a->decide_by)->startOfDay(), false)) : null;
            [$kind, $color] = self::CASE_KIND[$a->kind] ?? [$a->kind, 'gray', 'C'];
            return [
                'kind' => $kind, 'pill' => Ui::pill($color), 'id' => '#' . $a->id,
                'due' => $a->status !== 'pending' ? (self::CASE_VERDICT_LABEL[$a->decision] ?? $a->decision) : ($daysLeft === null ? '-' : ($daysLeft >= 0 ? 'D-' . $daysLeft : '기한 지남')),
                'dueSt' => $a->status === 'pending' && $daysLeft !== null && $daysLeft <= 1 ? 'color: #A3301A' : 'color: #66625B',
                'title' => ($a->customer_name ?? '-') . ' ↔ ' . ($a->artist_name ?? '-') . ' · ' . Ui::date($a->starts_at, 'm.d H:i'),
                'sub' => ($a->status === 'pending' ? '접수 ' : '판정 ') . Ui::date($a->status === 'pending' ? $a->created_at : $a->decided_at, 'm.d H:i')
                    . (($n = count(json_decode((string) $a->attachments, true) ?: [])) ? " · 증빙 {$n}장" : ''),
                'href' => Ui::url(['sel' => $a->id]), 'bg' => $sel && $a->id === $sel->id ? 'background: #F7F5F1' : 'background: #FFFFFF',
            ];
        })->all();

        $detail = null;
        if ($sel) {
            [$kindLabel, , $prefix] = self::CASE_KIND[$sel->kind] ?? [$sel->kind, 'gray', 'C'];
            $noShowEvent = $db->table('starttoo_rsv_events')->where('reservation_id', $sel->reservation_id)->where('to_status', 'no_show_pending')->orderByDesc('id')->first();
            $room = $db->table('starttoo_quotes')->where('id', $db->table('starttoo_rsv_reservations')->where('id', $sel->reservation_id)->value('quote_id'))->value('consultation_id');
            $start = Carbon::parse($sel->starts_at);
            // 판정 근거로 시술 전후 채팅을 본다(연결된 이의 건이 있어 열람 가능, 열람은 감사 로그에 남김)
            $chat = $room ? $db->table('starttoo_messages')->where('consultation_id', $room)
                ->whereBetween('created_at', [$start->copy()->subHours(3), $start->copy()->addHours(6)])->orderBy('id')->limit(40)->get()
                ->map(fn ($m) => ['t' => Ui::date($m->created_at, 'H:i'), 'who' => $m->sender_id === null ? '시스템' : ((int) $m->sender_id === (int) $sel->customer_id ? '고객' : '작가'),
                    'msg' => $m->kind === 'text' ? mb_substr((string) $m->body, 0, 200) : ($m->kind === 'image' ? '(사진)' : mb_substr((string) ($m->body ?? '(' . $m->kind . ')'), 0, 200))])->all() : [];
            $reasons = ['artist_absent' => '제시간에 갔는데 작가가 없었어요', 'agreed_change' => '작가와 일정 변경을 합의했어요', 'unavoidable' => '피할 수 없는 사정',
                'closed' => '상점 문이 닫혀 있었어요', 'no_contact' => '작가와 연락이 되지 않아요', 'increase_declined' => '증액에 동의하지 않음', 'other' => '기타'];
            $attachments = array_map(fn ($p) => app(\App\Services\Starttoo\MediaUrls::class)->url($p, 1080), json_decode((string) $sel->attachments, true) ?: []);
            $detail = [
                'id' => $sel->id, 'title' => $kindLabel . ' #' . $sel->id, 'pending' => $sel->status === 'pending',
                'hold' => '정산 보류 ' . Ui::won((int) $sel->deposit),
                'facts' => [
                    ['예약', Ui::ref('R', $sel->reservation_id) . ' · ' . (['fixed' => '정찰'][$sel->pay_type] ?? $sel->pay_type) . ' ' . Ui::won((int) $sel->total)],
                    ['노쇼 처리', $noShowEvent ? Ui::date($noShowEvent->created_at, 'm.d H:i') . ' · 작가 ' . ($sel->artist_name ?? '') : '—'],
                    ['고객 노쇼 이력', '최근 1년 ' . $db->table('starttoo_rsv_reservations')->where('customer_id', $sel->customer_id)->where('status', 'no_show')->where('closed_at', '>=', now()->subYear())->count() . '회'],
                    ['작가 노쇼 처리 이력', '최근 90일 ' . $db->table('starttoo_rsv_events as e')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'e.reservation_id')
                        ->where('r.artist_id', $sel->artist_id)->where('e.to_status', 'no_show_pending')->where('e.created_at', '>=', now()->subDays(90))->count() . '건'],
                    ['예약 상태', $this->stateLabel($sel->rsv_status)],
                    ['판정 기한', $sel->decide_by ? Ui::date($sel->decide_by, 'm.d') . ' (7영업일)' : '-'],
                ],
                'claim' => ($reasons[$sel->reason] ?? ($sel->reason ?? '')) . ' · 「' . $sel->details . '」' . ($attachments ? ' · 증빙 ' . count($attachments) . '장' : ''),
                'attachments' => $attachments, 'chat' => $chat, 'chatLabel' => '채팅 기록 (열람 사유: ' . $kindLabel . ' #' . $sel->id . ' 판정 · 기록됨)',
                'verdicts' => collect(ReservationCases::VERDICTS[$sel->kind] ?? [])->map(fn ($v, $k) => ['code' => $k, 'label' => $v[0], 'effect' => $v[1]])->values()->all(),
                'decision' => $sel->status !== 'pending' ? (self::CASE_VERDICT_LABEL[$sel->decision] ?? $sel->decision) . ' · ' . ($sel->decision_memo ?? '') : null,
                'rsvHref' => route('admin.payments.show', $sel->reservation_id),
                'decideAction' => route('admin.cases.decide', $sel->id), 'extendAction' => route('admin.cases.extend', $sel->id),
            ];
            // 감사 로그 대상은 예전 코드(NS-12) 그대로 저장 — 기록 검색이 이어지게
            if ($chat) $this->audit($request, '결제', '판정용 채팅 열람', $prefix . '-' . $sel->id . ' · ' . $kindLabel);
        }
        return view('admin.cases', [
            'tabs' => Ui::tabs(array_keys(self::CASE_TABS), $tab), 'cases' => $list, 'd' => $detail,
            'canDecide' => $this->can($request, 'case.decide'),
        ]);
    }

    private const CASE_VERDICT_LABEL = ['accept_refund' => '인정 · 환불', 'accept_reschedule' => '인정 · 일정 재조정', 'reject' => '기각',
        'accept_customer' => '고객 의견 인정', 'accept_artist' => '작가 의견 인정', 'accept_adjust' => '시간 조정'];

    public function decideCase(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['verdict' => ['required', 'string', 'max:30'], 'memo' => ['required', 'string', 'max:2000'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:1440']]);
        try {
            $r = app(ReservationCases::class)->decide($id, $data['verdict'], $data['memo'], $this->admin($request),
                ['minutes' => (int) ($data['minutes'] ?? 0)]);
        } catch (HttpResponseException $e) {
            return back()->withErrors(['case' => $e->getResponse()->getData(true)['message'] ?? '판정하지 못했어요.'])->withInput();
        }
        return back()->with('status', "판정을 저장하고 양쪽에 알렸어요 · {$r['label']}");
    }

    /** 3회 실패한 환불 다시 보내기(정산 승인 권한) */
    public function retryRefund(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'settle.approve');
        $ok = app(\App\Services\Starttoo\Refunds::class)->process($id);
        $this->audit($request, '결제', '환불 재시도', "환불 #{$id} · " . ($ok ? '성공' : '실패'));
        return $ok ? back()->with('status', '환불을 다시 보냈어요.') : back()->withErrors(['refund' => '환불을 보내지 못했어요. 오류 내용을 확인해주세요.']);
    }

    /** 원결제 한도를 넘는 지연배상금을 고객 계좌로 송금했다고 기록 */
    public function transferDelay(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'settle.approve');
        $data = $request->validate(['memo' => ['required', 'string', 'max:300']], ['memo.required' => '송금 기록(은행 · 거래번호)을 입력해주세요.']);
        try {
            app(\App\Services\Starttoo\Refunds::class)->markDelayTransferred($id, $data['memo']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }
        $this->audit($request, '결제', '지연배상금 계좌 송금', "환불 #{$id}", ['memo' => trim($data['memo'])]);
        return back()->with('status', '지연배상금 송금을 기록했어요.');
    }

    public function extendCase(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        try {
            $due = app(ReservationCases::class)->extend($id, $this->admin($request));
        } catch (HttpResponseException $e) {
            return back()->withErrors(['case' => $e->getResponse()->getData(true)['message'] ?? '연장하지 못했어요.']);
        }
        return back()->with('status', '판정 기한을 ' . $due->format('m.d') . '까지 늘렸어요.');
    }

    // ================================================================ 기한 변경(기획 F13 M-ADJ-01). 사유 필수 · 감사 로그

    private const ADJUST_JOBS = ['balance_due' => '잔금 기한 처리(미결제 종료)', 'noshow_appeal' => '노쇼 판정 기한 처리(노쇼 확정)',
        'box_session_confirm' => '박스페이 회차 자동 확정', 'box_finish_confirm' => '박스페이 작품 완성 자동 확인',
        'box_idle_notice' => '박스페이 미예약 알림', 'box_idle_terminate' => '박스페이 미예약 해지'];

    public function adjustSchedule(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate([
            'starts_at' => ['required', 'date'], 'ends_at' => ['nullable', 'date'], 'reason' => ['required', 'string', 'min:2', 'max:300'],
        ], ['reason.required' => '사유를 입력해주세요.', 'starts_at.required' => '시작 시각을 입력해주세요.']);
        try {
            $changes = app(\App\Services\Starttoo\ReservationAdjust::class)->moveSchedule($id, Carbon::parse($data['starts_at']),
                ($data['ends_at'] ?? null) ? Carbon::parse($data['ends_at']) : null);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['adjust' => $e->getMessage()])->withInput();
        }
        $this->audit($request, '결제', '기한 변경 · 예약 시각', 'R-' . $id, $changes + ['reason' => trim($data['reason'])]);
        return back()->with('status', '예약 시각을 옮겼어요. 일정 변경 마감 · 노쇼 · 잔금 기한도 같이 옮겼어요(타이머 ' . $changes['timers_shifted'] . '개).');
    }

    public function adjustRun(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate([
            'job' => ['required', 'in:' . implode(',', array_keys(self::ADJUST_JOBS))], 'reason' => ['required', 'string', 'min:2', 'max:300'],
        ], ['reason.required' => '사유를 입력해주세요.']);
        try {
            $res = app(\App\Services\Starttoo\ReservationAdjust::class)->runNow($id, $data['job']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['adjust' => $e->getMessage()]);
        }
        $this->audit($request, '결제', '기한 변경 · 작업 바로 실행', 'R-' . $id . ' · ' . self::ADJUST_JOBS[$data['job']], $res + ['reason' => trim($data['reason'])]);
        $label = self::ADJUST_JOBS[$data['job']];
        return match ($res['result']) {
            // 상태는 영문 코드 대신 콘솔 상태 이름으로 보인다
            'done' => back()->with('status', "{$label}: 실행했어요(상태 " . $this->stateLabel((string) $res['status_before']) . ' → ' . $this->stateLabel((string) $res['status_after']) . '). 조건이 안 맞으면 처리기가 그대로 둬요.'),
            'failed' => back()->withErrors(['adjust' => "{$label}: 실행하지 못했어요 · " . ($res['error'] ?? '')]),
            default => back()->withErrors(['adjust' => "{$label}: 다른 작업자가 처리 중이에요. 잠시 뒤 확인해주세요."]),
        };
    }

    public function adjustProject(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate([
            'last_session_at' => ['nullable', 'date'], 'idle_notified_at' => ['nullable', 'date'], 'clear_notified' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:2', 'max:300'],
        ], ['reason.required' => '사유를 입력해주세요.']);
        try {
            $changes = app(\App\Services\Starttoo\ReservationAdjust::class)->setProjectDates($id,
                ($data['last_session_at'] ?? null) ? Carbon::parse($data['last_session_at']) : null,
                ($data['idle_notified_at'] ?? null) ? Carbon::parse($data['idle_notified_at']) : null,
                (bool) ($data['clear_notified'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['adjust' => $e->getMessage()]);
        }
        $this->audit($request, '결제', '기한 변경 · 박스페이 날짜', 'R-' . $id . ' · P-' . $changes['project_id'], $changes + ['reason' => trim($data['reason'])]);
        return back()->with('status', '박스페이 날짜를 바꿨어요.' . ($changes['idle_timers_rescheduled'] ? ' 미예약 알림 · 해지 타이머를 마지막 시술일 기준으로 다시 걸었어요.' : ''));
    }

    // ================================================================ 규칙값 · 휴일

    public function rules(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::RULE_TABS, true) ? $request->query('tab') : self::RULE_TABS[0];
        $listing = app(RuleValues::class)->listing();
        $year = (int) ($request->query('year') ?: now()->timezone('Asia/Seoul')->year);
        $tomorrow = now()->addDay()->startOfDay();
        $paymentsOff = !Ui::paymentsOn();
        // 결제를 끈 동안 결제 탭은 회색 + 안내(탭은 열어서 값은 볼 수 있다)
        $tabs = array_map(fn ($t) => $paymentsOff && in_array($t['label'], self::PAYMENT_RULE_TABS, true)
            ? ['style' => $t['style'] . '; ' . Ui::PAYMENTS_OFF_STYLE, 'title' => Ui::PAYMENTS_OFF_NOTE] + $t : $t + ['title' => null], Ui::tabs(self::RULE_TABS, $tab));
        return view('admin.rules', [
            'tab' => $tab, 'tabs' => $tabs,
            'paymentsLocked' => $paymentsOff && in_array($tab, self::PAYMENT_RULE_TABS, true),
            'rules' => array_map(fn ($r) => $r + [
                'input' => is_bool($r['value']) ? 'bool' : (is_int($r['default']) ? 'int' : 'text'),
                'pill' => Ui::pill($r['clause'] ? 'amber' : 'gray'),
                'note' => $r['clause'] ? '약관 값' : '자유롭게 변경',
            ], $listing[$tab] ?? []),
            'hasClause' => collect($listing[$tab] ?? [])->contains(fn ($r) => $r['clause']),
            'canRules' => $this->can($request, 'rules.manage'),
            'holidays' => app(BusinessDays::class)->listing($year), 'holidayYear' => $year,
            'holidayKinds' => BusinessDays::KINDS,
            'canHolidays' => $this->can($request, 'holidays.manage'),
            'quickFrom' => [
                ['label' => '지금 바로', 'value' => now()->addMinute()->format('Y-m-d\TH:i')],
                ['label' => '내일 00:00', 'value' => $tomorrow->format('Y-m-d\TH:i')],
                ['label' => '다음 달 1일', 'value' => now()->addMonthNoOverflow()->startOfMonth()->format('Y-m-d\TH:i')],
            ],
        ]);
    }

    /** 「변경 저장」: 이 탭에서 바뀐 값만 같은 적용 시작 시각 · 사유로 예약한다 */
    public function saveRules(Request $request): RedirectResponse
    {
        $this->need($request, 'rules.manage');
        $data = $request->validate([
            'values' => ['required', 'array'], 'values.*' => ['nullable', 'string', 'max:100'],
            'effective_from' => ['required', 'date'], 'reason' => ['required', 'string', 'max:500'],
        ]);
        $rules = app(RuleValues::class);
        // 결제를 끈 동안 결제 탭(박스페이 · 수수료 · 정산 · 적립금) 값은 바꾸지 않는다
        if (!Ui::paymentsOn() && collect(array_keys($data['values']))->contains(fn ($k) => in_array(RuleValues::CATALOG[$k][0] ?? null, self::PAYMENT_RULE_TABS, true))) {
            return back()->withErrors(['rule' => '결제를 켜면 바꿀 수 있어요.'])->withInput();
        }
        $from = Carbon::parse($data['effective_from'], 'Asia/Seoul');
        $changed = [];
        try {
            foreach ($data['values'] as $key => $value) {
                if (!$rules->has($key) || $value === null || trim($value) === '') continue;
                $current = $rules->get($key, $from);
                $normalized = is_bool($current) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (is_int($current) ? (int) str_replace(',', '', $value) : trim($value));
                if ($normalized === $current) continue;
                $rules->set($key, is_int($current) ? str_replace(',', '', $value) : $value, $from, $data['reason'], $this->admin($request));
                $changed[] = RuleValues::CATALOG[$key][1];
            }
        } catch (HttpResponseException $e) {
            return back()->withErrors(['rule' => $e->getResponse()->getData(true)['message'] ?? '저장하지 못했어요.'])->withInput();
        }
        if (!$changed) return back()->with('status', '바뀐 값이 없어요.');
        return back()->with('status', implode(', ', $changed) . ' — ' . $from->format('m.d H:i') . '부터 생기는 건에 적용돼요.');
    }

    public function addHoliday(Request $request): RedirectResponse
    {
        $this->need($request, 'holidays.manage');
        $data = $request->validate(['day' => ['required', 'date_format:Y-m-d'], 'kind' => ['required', 'string'], 'name' => ['nullable', 'string', 'max:50']]);
        try {
            app(BusinessDays::class)->add($data['day'], $data['kind'], $data['name'] ?? null, $this->admin($request));
        } catch (HttpResponseException $e) {
            return back()->withErrors(['holiday' => $e->getResponse()->getData(true)['message'] ?? '저장하지 못했어요.'])->withInput();
        }
        return back()->with('status', '휴일을 추가했어요. 이미 계산된 기한은 바뀌지 않아요.');
    }

    /** 「임시 휴무 (오늘)」: 오늘을 서비스 휴무일로 */
    public function closeToday(Request $request): RedirectResponse
    {
        $this->need($request, 'holidays.manage');
        app(BusinessDays::class)->add(now()->timezone('Asia/Seoul')->format('Y-m-d'), 'service', '임시 휴무', $this->admin($request));
        return back()->with('status', '오늘을 서비스 휴무일로 지정했어요.');
    }

    public function removeHoliday(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'holidays.manage');
        app(BusinessDays::class)->remove($id, $this->admin($request));
        return back()->with('status', '휴일을 삭제했어요.');
    }
}
