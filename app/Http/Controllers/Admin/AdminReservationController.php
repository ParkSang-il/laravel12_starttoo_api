<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\BusinessDays;
use App\Services\Starttoo\PaymentGateway;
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
 * - 예약 · 결제: 결제 예약 목록(상태 탭) + 「이전 방식」 탭(결제 도입 전 예약 요청)
 * - 예약 상세: 상태 타임라인 · 견적 스냅샷 · 타이머 · 결제 · 환불 · 정산 줄 · 관련 약관
 * - 규칙값 · 휴일(M-SYS-02 · M-SYS-01)
 */
class AdminReservationController extends AdminBaseController
{
    // 디자인 탭: 전체 · 확정 대기 · 확정 · 변경 요청 · 취소 · 분쟁. 결제 예약에서 「확정 대기」 = 입금 대기,
    // 「변경 요청」은 Phase 2(일정 변경)부터. 완료는 따로 두고, 결제 도입 전 예약 요청은 「이전 방식」 탭.
    private const TABS = [
        '전체' => null,
        '확정 대기' => ['awaiting_deposit'],
        '확정' => ['confirmed', 'performed'],
        '취소' => ['cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired'],
        '분쟁' => ['no_show_pending', 'no_show', 'balance_unpaid'],
        '완료' => ['completed'],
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
    private const LEGACY_STATE = ['pending' => ['확정 대기', 'amber'], 'confirmed' => ['확정', 'blue'], 'change_requested' => ['변경 요청', 'amber'],
        'cancelled' => ['취소', 'gray'], 'completed' => ['완료', 'green'], 'rejected' => ['거절', 'red'], 'expired' => ['만료', 'gray']];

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

    private function payMode(): string
    {
        $g = app(PaymentGateway::class);
        return !$g->configured() ? 'off' : (config('starttoo.portone.test_mode') ? 'test' : 'live');
    }

    /** [탭, 쿼리(정렬 포함), 이전 방식인지] */
    private function query(Request $request): array
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : '전체';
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
        $states = app(ReservationStates::class);
        $last = $this->db()->table('starttoo_rsv_events')->where('reservation_id', $r->id)->orderByDesc('id')->first();
        $pay = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('kind', 'deposit')->orderByDesc('id')->first();
        return [
            'id' => 'R-' . $r->id, 'href' => route('admin.payments.show', $r->id),
            'customer' => $r->customer_status === 'withdrawn' ? '(탈퇴 회원)' : ($r->customer_nickname ?? '-'), 'customerHref' => Ui::memberUrl($r->customer_id),
            'artist' => $r->artist_nickname ?? '-', 'artistHref' => Ui::memberUrl($r->artist_id),
            'when' => $this->when($r->starts_at),
            'quote' => Ui::won((int) $r->total),
            'deposit' => Ui::won((int) $r->deposit) . ($pay ? ' · ' . (self::PAY_STATE[$pay->status][0] ?? $pay->status) : ''),
            'state' => $states->label($r->status), 'pill' => Ui::pill(self::PILL[$r->status] ?? 'gray'),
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
            'id' => 'B-' . $b->id, 'href' => null,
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
            ['label' => '분쟁 · 확인 필요', 'value' => number_format($rsv()->whereIn('status', ['no_show_pending'])->count()
                + $db->table('starttoo_pay_payments')->where('status', 'cancel_pending')->count()), 'sub' => '노쇼 이의 대기 + 자동 취소 실패 결제'],
        ];
    }

    // ================================================================ 예약 상세

    public function show(Request $request, int $id): View
    {
        $db = $this->db();
        $r = $db->table('starttoo_rsv_reservations')->where('id', $id)->first() ?? abort(404);
        $states = app(ReservationStates::class);
        $users = $db->table('starttoo_users')->whereIn('id', [$r->customer_id, $r->artist_id])->pluck('nickname', 'id');
        $shop = $db->table('starttoo_shops')->where('user_id', $r->artist_id)->first(['studio_name', 'activity_name']);
        $quote = $r->quote_id ? $db->table('starttoo_quotes')->where('id', $r->quote_id)->first() : null;
        $rules = json_decode((string) $r->rules_snapshot, true) ?: [];
        $policies = json_decode((string) $r->policy_versions, true) ?: [];
        $artistName = $users[$r->artist_id] ?? 'U-' . $r->artist_id;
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
                'move' => ($e->from_status ? $states->label($e->from_status) . ' → ' : '') . $states->label($e->to_status),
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
        if ($r->receipt_sent_at && isset($rules['cancel.withdrawal_days'])) {
            $end = Carbon::parse($r->receipt_sent_at)->addDays((int) $rules['cancel.withdrawal_days']);
            $timers[] = ['청약철회 끝', Ui::date($end, 'm.d H:i') . ' · ' . $this->left($end), ''];
        }
        if (isset($rules['cancel.window1_hours'])) {
            $timers[] = ['위약금 ' . ($rules['cancel.penalty_mid_pct'] ?? 50) . '% 구간', Ui::date($start->copy()->subHours((int) $rules['cancel.window1_hours']), 'm.d H:i') . '부터', ''];
        }
        if (isset($rules['noshow.open_minutes'])) {
            $timers[] = ['노쇼 버튼', Ui::date($start->copy()->addMinutes((int) $rules['noshow.open_minutes']), 'm.d H:i') . '부터', ''];
        }
        foreach ($db->table('starttoo_timers')->where('subject_type', 'reservation')->where('subject_id', $id)->where('status', 'failed')->get() as $t) {
            $timers[] = ['처리 실패 타이머', $t->kind . ' · ' . mb_substr((string) $t->last_error, 0, 40), 'color: #A3301A'];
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
            $pays[] = ['at' => Ui::date($f->completed_at ?? $f->occurred_at, 'm.d H:i'), 'kind' => '환불', 'method' => '-',
                'amt' => '−' . Ui::won((int) $f->amount), 'key' => $f->provider_cancel_id ?: '—', 'state' => $f->status, 'pill' => Ui::pill('gray')];
        }

        // 정산 줄(Phase 4 부터 쌓인다)
        $lines = $db->table('starttoo_stl_entries')->where('reservation_id', $id)->orderBy('id')->get()->map(fn ($e) => [
            'kind' => $e->type, 'gross' => number_format((int) $e->gross), 'fee' => '−' . number_format((int) $e->fee),
            'pg' => '−' . number_format((int) $e->pg_fee), 'net' => number_format((int) $e->net),
            'due' => $e->pay_by ? Ui::date($e->pay_by, 'm.d') : '-', 'state' => $e->status, 'pill' => Ui::pill($e->status === 'paid' ? 'green' : 'gray'),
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

        $this->audit($request, '결제', '예약 상세 열람', 'R-' . $id);
        return view('admin.reservation', [
            'title' => '예약 R-' . $r->id,
            'sub' => implode(' · ', array_filter([
                self::PAY_TYPE[$r->pay_type] ?? $r->pay_type,
                ($users[$r->customer_id] ?? 'U-' . $r->customer_id) . ' → ' . $artistLabel,
                Ui::date($r->starts_at, 'm.d') . '(' . ['일', '월', '화', '수', '목', '금', '토'][$start->dayOfWeek] . ') ' . $start->format('H:i'),
                $r->confirmed_at ? '확정 ' . Ui::date($r->confirmed_at, 'm.d H:i') : null,
            ])),
            'customerHref' => Ui::memberUrl($r->customer_id), 'artistHref' => Ui::memberUrl($r->artist_id),
            'state' => $states->label($r->status), 'stPill' => Ui::pill(self::PILL[$r->status] ?? 'gray'),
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

    // ================================================================ 규칙값 · 휴일

    public function rules(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::RULE_TABS, true) ? $request->query('tab') : self::RULE_TABS[0];
        $listing = app(RuleValues::class)->listing();
        $year = (int) ($request->query('year') ?: now()->timezone('Asia/Seoul')->year);
        $tomorrow = now()->addDay()->startOfDay();
        return view('admin.rules', [
            'tab' => $tab, 'tabs' => Ui::tabs(self::RULE_TABS, $tab),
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
