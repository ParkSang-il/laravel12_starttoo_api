<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\BookingCases;
use App\Services\Starttoo\Bookings;
use App\Services\Starttoo\Consultations;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 결제를 끈 동안의 직접 거래 예약(starttoo_bookings) 운영(2026-12-15 요청 7). 메뉴 이름 「예약」(2026-12-16).
 * - 「오늘 처리할 일」: 노쇼 판정(소명 들어옴) · 시술 완료 확인(작가 이의 · 「시술 받았어요」 7일 무응답) · 예약금 미반환 신고
 * - 예약 상세: 견적의 예약금 · 받는 방법 · 취소 기준, 「시술 받았어요」 기록, 노쇼 신고 · 소명, 작가 취소 사유 · 90일 작가 취소 수, 고객 1년 노쇼 수
 */
class AdminDirectBookingsController extends AdminBaseController
{
    private const TABS = ['오늘 처리할 일', '시술 완료 대기', '확정', '취소 · 노쇼', '전체'];
    /** 직접 거래 예약 상태 라벨 · 색(회원 상세 「최근 예약」도 같은 기준으로 쓴다) */
    public const STATUS = ['pending' => ['확정 대기', 'amber'], 'confirmed' => ['확정', 'blue'], 'change_requested' => ['변경 요청', 'amber'],
        'completed' => ['시술 완료', 'green'], 'cancelled' => ['취소', 'gray'], 'rejected' => ['거절', 'gray'], 'expired' => ['요청 만료', 'gray'], 'no_show' => ['노쇼', 'red']];
    private const DECIDABLE = ['done_claim' => ['escalated'], 'noshow' => ['review'], 'deposit' => ['pending', 'requested']];
    private const VERDICTS = [
        'done_claim' => ['complete' => '완료 처리', 'reject' => '기각'],
        'noshow' => ['accept' => '노쇼 인정', 'reject' => '기각(집계 제외)'],
        'deposit' => ['request' => '작가에게 반환 요청', 'returned' => '반환 확인 · 종결', 'unreturned' => '미반환 · 작가 제재(경고)', 'reject' => '기각'],
    ];
    // 콘솔 용어(2026-12-16): BookingCases 라벨은 앱 API 응답에도 나가므로 콘솔 화면에서만 덮어쓴다
    private const CASE_KIND_LABEL = ['done_claim' => '시술 완료 확인', 'noshow' => '노쇼 판정'];
    private const CASE_STATUS_LABEL = ['escalated' => '판정 대기', 'review' => '판정 대기', 'pending' => '판정 대기'];

    public function index(Request $request)
    {
        // 회원 필터(회원 상세 「예약」에서): 고객이나 작가로 그 회원이 낀 예약만. 탭을 안 고르고 왔으면 「전체」
        $member = ctype_digit((string) $request->query('member', '')) ? (int) $request->query('member') : null;
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : ($member ? '전체' : '오늘 처리할 일');
        $db = $this->db();
        $q = $db->table('starttoo_bookings as b')->leftJoin('starttoo_users as c', 'c.id', '=', 'b.customer_id')->leftJoin('starttoo_users as a', 'a.id', '=', 'b.artist_id');
        if ($member) $q->where(fn ($w) => $w->where('b.customer_id', $member)->orWhere('b.artist_id', $member));
        $openCase = fn ($w) => $w->selectRaw('1')->from('starttoo_booking_cases as k')->whereColumn('k.booking_id', 'b.id')
            ->where(fn ($s) => $s->where(fn ($x) => $x->where('k.kind', 'noshow')->where('k.status', 'review'))
                ->orWhere(fn ($x) => $x->where('k.kind', 'done_claim')->where('k.status', 'escalated'))
                ->orWhere(fn ($x) => $x->where('k.kind', 'deposit')->whereIn('k.status', ['pending', 'requested'])
                    ->whereRaw(app(BookingCases::class)->depositEnabled() ? '1 = 1' : '1 = 0')));
        match ($tab) {
            '오늘 처리할 일' => $q->whereExists($openCase),
            '시술 완료 대기' => $q->whereIn('b.status', Bookings::HOLDING)->where('b.starts_at', '<', now()),
            '확정' => $q->whereIn('b.status', Bookings::HOLDING)->where('b.starts_at', '>=', now()),
            '취소 · 노쇼' => $q->whereIn('b.status', ['cancelled', 'no_show']),
            default => null,
        };
        $page = max(1, (int) $request->query('page', 1));
        $rows = $q->orderByDesc('b.updated_at')->offset(($page - 1) * 30)->limit(31)->get(['b.*', 'c.nickname as customer', 'a.nickname as artist']);
        $selId = (int) $request->query('sel', $rows->first()->id ?? 0);
        $counts = app(BookingCases::class)->queueCounts();
        $list = $rows->take(30)->map(function ($b) use ($selId) {
            $s = self::STATUS[$b->status] ?? [$b->status, 'gray'];
            if (in_array($b->status, Bookings::HOLDING, true) && Carbon::parse($b->starts_at)->isPast()) $s = ['시술 완료 대기', 'amber'];
            return ['id' => Ui::ref('B', $b->id), 'when' => Ui::date($b->starts_at, 'm.d H:i'), 'subject' => $b->subject,
                'customer' => Ui::maskName($b->customer), 'artist' => $b->artist ?? '-', 'total' => Ui::won((int) $b->total), 'deposit' => Ui::won((int) $b->deposit),
                'state' => $s[0], 'pill' => Ui::pill($s[1]), 'href' => Ui::url(['sel' => $b->id]),
                'rowStyle' => (int) $b->id === $selId ? 'background: #F4F2EE' : 'background: #FFFFFF'];
        })->values()->all();
        // 작가 제22조 작가 취소 누적 큐(D9): 운영자가 경고 · 노출 제한을 적용
        $nicks = [];
        $cancelQueue = app(BookingCases::class)->artistCancelQueue();
        if ($cancelQueue) $nicks = $db->table('starttoo_users')->whereIn('id', array_column($cancelQueue, 'artist_id'))->pluck('nickname', 'id');
        $cancelQueue = array_map(fn ($c) => $c + ['artist' => ($nicks[$c['artist_id']] ?? '-') . ' (' . Ui::ref('U', $c['artist_id']) . ')',
            'href' => Ui::memberUrl($c['artist_id']), 'action' => route('admin.direct-bookings.artist-cancel', $c['artist_id']),
            'label' => $c['level'] === 'limit' ? '노출 제한 대상' : '경고 대상'], $cancelQueue);
        // 노쇼 예약 제한 후보(R1, 자동 적용 없음) · 적용 예정(S1 소명 대기 → 확정 · 철회) · 지금 걸린 제한
        $cases = app(BookingCases::class);
        $restrictQueue = $cases->noShowRestrictionQueue();
        $planned = $cases->plannedRestrictions();
        $active = $cases->activeRestrictions();
        $liftCandidates = array_flip($cases->liftCandidates());
        $ids = [...array_column($restrictQueue, 'customer_id'), ...array_column($planned, 'customer_id'), ...array_column($active, 'customer_id')];
        $names = $ids ? $db->table('starttoo_users')->whereIn('id', $ids)->pluck('nickname', 'id') : collect();
        $who = fn (int $id) => ($names[$id] ?? '-') . ' (' . Ui::ref('U', $id) . ')';
        $what = fn (array $r) => $r['kind'] === 'exposure' ? '작가 노출 제한(작가 취소 ' . $r['count'] . '건)' : "예약 제한 {$r['days']}일(노쇼 {$r['count']}회)";
        // 소명: 예정 알림 뒤 대상이 남긴 1:1 문의(한 번에 읽는다)
        $appeals = collect();
        if ($planned) {
            $since = min(array_column($planned, 'created_at'));
            $appeals = $db->table('starttoo_inquiries as i')->whereIn('i.user_id', array_column($planned, 'customer_id'))->where('i.created_at', '>=', $since)
                ->orderBy('i.id')->get(['i.id', 'i.user_id', 'i.title', 'i.created_at'])->groupBy('user_id');
            $firstBodies = $appeals->flatten()->isEmpty() ? collect() : $db->table('starttoo_inquiry_messages')->whereIn('inquiry_id', $appeals->flatten()->pluck('id'))
                ->where('author', 'user')->orderBy('id')->get(['inquiry_id', 'body'])->unique('inquiry_id')->pluck('body', 'inquiry_id');
        }
        $restrictQueue = array_map(fn ($r) => $r + ['customer' => $who($r['customer_id']), 'href' => Ui::memberUrl($r['customer_id']),
            'action' => route('admin.direct-bookings.restrict', $r['customer_id']), 'lastAt' => Ui::date($r['last_at'], 'm.d')], $restrictQueue);
        $planned = array_map(fn ($r) => $r + ['customer' => $who($r['customer_id']), 'href' => Ui::memberUrl($r['customer_id']), 'what' => $what($r),
            // 제재 단계 이름(2026-12-16): 소명 기한 전은 「적용 예정」, 기한이 지나면 「확정 대기」
            'state' => $r['appeal_open'] ? '적용 예정 · 소명 대기 · ' . Ui::date($r['appeal_until'], 'm.d H:i') . '까지' : '확정 대기 · 소명 기한 지남',
            'action' => route('admin.direct-bookings.restrict-decide', $r['id']),
            'appeals' => collect($appeals->get($r['customer_id'], []))->filter(fn ($i) => $i->created_at >= $r['created_at'])
                ->map(fn ($i) => ['title' => $i->title, 'at' => Ui::date($i->created_at, 'm.d H:i'),
                    'body' => mb_strimwidth((string) ($firstBodies[$i->id] ?? ''), 0, 300, '…'),
                    'href' => route('admin.inquiries', ['tab' => '전체', 'user' => $r['customer_id'], 'sel' => $i->id])])->values()->all()], $planned);
        $active = array_map(fn ($r) => $r + ['customer' => $who($r['customer_id']), 'href' => Ui::memberUrl($r['customer_id']), 'what' => $what($r),
            'liftCandidate' => isset($liftCandidates[$r['id']]),
            'action' => route('admin.direct-bookings.restrict-lift', $r['id']), 'untilLabel' => $r['until'] ? Ui::date($r['until'], 'Y.m.d H:i') : '해제할 때까지'], $active);
        $planned = array_map(fn ($r) => $r + ['liftCandidate' => isset($liftCandidates[$r['id']])], $planned);
        return view('admin.direct-bookings', [
            'restrictQueue' => $restrictQueue, 'plannedRestrictions' => $planned, 'activeRestrictions' => $active, 'depositOn' => $cases->depositEnabled(),
            'cancelQueue' => $cancelQueue,
            'tabs' => Ui::tabs(self::TABS, $tab), 'rows' => $list, 'counts' => $counts, 'sel' => $selId ? $this->detail($selId) : null,
            'canDecide' => $this->can($request, 'case.decide'), 'member' => $member,
            'pages' => Ui::pages($page, $rows->count() > 30, $page + ($rows->count() > 30 ? 1 : 0)),
        ]);
    }

    private function detail(int $id): ?array
    {
        $db = $this->db();
        $b = $db->table('starttoo_bookings as b')->leftJoin('starttoo_users as c', 'c.id', '=', 'b.customer_id')->leftJoin('starttoo_users as a', 'a.id', '=', 'b.artist_id')
            ->where('b.id', $id)->first(['b.*', 'c.nickname as customer', 'a.nickname as artist']);
        if (!$b) return null;
        $quote = $db->table('starttoo_quotes')->where('id', $b->quote_id)->first(['deposit', 'deposit_method', 'deposit_method_note', 'cancel_terms', 'total']);
        $cases = app(BookingCases::class);
        $s = self::STATUS[$b->status] ?? [$b->status, 'gray'];
        return ['id' => Ui::ref('B', $b->id), 'rawId' => (int) $b->id, 'subject' => $b->subject, 'state' => $s[0], 'pill' => Ui::pill($s[1]),
            'customer' => ($b->customer ?? '-') . ' (' . Ui::ref('U', $b->customer_id) . ')', 'customerHref' => Ui::memberUrl((int) $b->customer_id),
            'artist' => ($b->artist ?? '-') . ' (' . Ui::ref('U', $b->artist_id) . ')', 'artistHref' => Ui::memberUrl((int) $b->artist_id),
            'when' => Ui::date($b->starts_at, 'Y.m.d H:i'), 'total' => Ui::won((int) $b->total), 'deposit' => Ui::won((int) ($quote->deposit ?? $b->deposit)),
            'method' => Consultations::depositMethodLabel($quote->deposit_method ?? null, $quote->deposit_method_note ?? null) ?? '(예전 견적 · 기록 없음)',
            'cancelTerms' => $quote->cancel_terms ?? '(예전 견적 · 기록 없음)',
            'toolAction' => route('admin.direct-bookings.tool', $b->id),
            'canCancel' => in_array($b->status, Bookings::ACTIVE, true),
            'cancel' => $b->status === 'cancelled' ? ((['artist' => '작가 취소', 'operator' => '운영 취소'][$b->cancelled_by] ?? '고객 취소') . ' · ' . Ui::date($b->cancelled_at, 'm.d H:i')
                . ($b->cancel_note ? ' · 사유: ' . $b->cancel_note : '')) : null,
            'artistCancels' => app(Bookings::class)->artistCancelCount((int) $b->artist_id) . '건(최근 90일)',
            'customerNoShows' => $cases->customerNoShowCount((int) $b->customer_id) . '회(최근 1년, 인정만)',
            'chatHref' => \Illuminate\Support\Facades\Route::has('admin.chats') ? route('admin.chats', ['sel' => $b->consultation_id]) : null,
            'restrictedUntil' => ($u = $cases->noShowRestrictedUntil((int) $b->customer_id)) ? Ui::date($u, 'Y.m.d H:i') . '까지 예약 제한 중' : null,
            // 결제를 끈 동안 예약금 건은 보이지 않는다(R2)
            'cases' => $db->table('starttoo_booking_cases')->where('booking_id', $id)->when(!$cases->depositEnabled(), fn ($q) => $q->where('kind', '<>', 'deposit'))
                ->orderBy('id')->get()->map(fn ($c) => array_filter([
                    // 콘솔 용어로 덮어쓴 종류 · 상태 이름(앱 API 라벨은 그대로, 없으면 view() 라벨)
                    'kind_label' => self::CASE_KIND_LABEL[$c->kind] ?? null, 'status_label' => self::CASE_STATUS_LABEL[$c->status] ?? null,
                ]) + $cases->view($c) + [
                // 판정은 운영 차례일 때만: 시술 완료 확인은 판정 대기(escalated: 작가 이의 · 7일 무응답, 기한 없음), 노쇼는 소명이 들어온 뒤(review), 예약금은 접수 · 반환 요청 중
                'verdicts' => in_array($c->status, self::DECIDABLE[$c->kind] ?? [], true) ? (self::VERDICTS[$c->kind] ?? []) : [],
                'action' => route('admin.direct-bookings.decide', $c->id), 'at' => Ui::date($c->created_at, 'm.d H:i'),
                'due' => $c->due_at ? Ui::date($c->due_at, 'm.d H:i') : null])->all()];
    }

    public function decide(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['verdict' => ['required', 'string', 'max:20'], 'memo' => ['required', 'string', 'max:500']]);
        try {
            app(BookingCases::class)->decide($id, $data['verdict'], trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['verdict' => $e->getMessage()]);
        }
        $this->audit($request, '제재', '직접 거래 확인 건 판정 · ' . $data['verdict'] . ' · ' . trim($data['memo']), "booking_case_{$id}");
        Ui::forgetBadges();
        return back()->with('status', '처리했어요.');
    }

    /** 노쇼 예약 제한 「적용 예정」(30 · 90일, 소명 기간 뒤 확정) 또는 「적용 안 함」(0) — R1 · S1 */
    public function restrict(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['days' => ['required', 'in:0,30,90'], 'memo' => ['required', 'string', 'max:300']]);
        try {
            $rid = app(BookingCases::class)->applyNoShowRestriction($id, (int) $data['days'], trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['tool' => $e->getMessage()]);
        }
        $label = (int) $data['days'] > 0 ? "예약 제한 {$data['days']}일 적용 예정(소명 대기)" : '예약 제한 적용 안 함';
        $this->audit($request, '제재', "{$label} · " . trim($data['memo']), "U-{$id}", ['restriction_id' => $rid]);
        Ui::forgetBadges();
        return back()->with('status', "{$label} 처리했어요.");
    }

    /** 적용 예정 제한 확정 · 철회(소명 검토 메모 필수) — S1 */
    public function restrictDecide(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['decision' => ['required', 'in:confirm,withdraw'], 'memo' => ['required', 'string', 'max:500']]);
        $confirm = $data['decision'] === 'confirm';
        try {
            $r = app(BookingCases::class)->decideRestriction($id, $confirm, trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['tool' => $e->getMessage()]);
        }
        $label = ($r['kind'] === 'exposure' ? '작가 노출 제한' : '예약 제한') . ($confirm ? ' 확정' : ' 철회');
        $this->audit($request, '제재', "{$label} · " . trim($data['memo']), "U-{$r['customer_id']}", ['restriction_id' => $id]);
        Ui::forgetBadges();
        return back()->with('status', "{$label} 처리했어요.");
    }

    /** 예약 제한 · 노출 제한 해제 — R1 */
    public function restrictLift(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['memo' => ['required', 'string', 'max:300']]);
        try {
            $customer = app(BookingCases::class)->liftNoShowRestriction($id, trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['tool' => $e->getMessage()]);
        }
        $this->audit($request, '제재', '제한 해제 · ' . trim($data['memo']), "U-{$customer}", ['restriction_id' => $id]);
        return back()->with('status', '제한을 해제했어요.');
    }

    /** 작가 취소 누적 조치(D9): 경고는 바로, 노출 제한은 적용 예정(S1) */
    public function artistCancel(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['level' => ['required', 'in:warn,limit'], 'memo' => ['required', 'string', 'max:300']]);
        $rid = app(BookingCases::class)->applyArtistCancel($id, $data['level'], trim($data['memo']), (int) $this->admin($request)->id);
        $label = $data['level'] === 'limit' ? '노출 제한 적용 예정(소명 대기)' : '경고';
        $this->audit($request, '제재', "작가 취소 누적 {$label} · " . trim($data['memo']), "U-{$id}", $rid ? ['restriction_id' => $rid] : []);
        Ui::forgetBadges();
        return back()->with('status', "{$label} 처리했어요.");
    }

    /** 운영 도구(기획 F13): 예약 취소 · 노쇼 취소 · 기한 변경(시술 확인 · 소명) */
    public function tool(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['tool' => ['required', 'in:cancel,noshow_undo,due'], 'memo' => ['required', 'string', 'max:300'],
            'case_id' => ['nullable', 'integer'], 'due' => ['nullable', 'date']]);
        $memo = trim($data['memo']);
        try {
            match ($data['tool']) {
                'cancel' => app(Bookings::class)->cancelByOperator($id, $memo),
                'noshow_undo' => app(BookingCases::class)->revertNoShow((int) ($data['case_id'] ?? 0), $memo, (int) $this->admin($request)->id),
                'due' => app(BookingCases::class)->changeDue((int) ($data['case_id'] ?? 0),
                    $data['due'] ? \Illuminate\Support\Carbon::parse($data['due']) : throw new \InvalidArgumentException('새 기한을 골라주세요.')),
            };
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['tool' => $e->getMessage()]);
        }
        $label = ['cancel' => '예약 취소', 'noshow_undo' => '노쇼 취소', 'due' => '기한 변경'][$data['tool']];
        $this->audit($request, '제재', "직접 거래 운영 {$label} · {$memo}" . ($data['tool'] === 'due' ? ' · ' . $data['due'] : ''), "booking_{$id}");
        Ui::forgetBadges();
        // 노쇼를 되돌려 1년 인정 횟수가 기준 아래로 내려간 고객의 예약 제한(예정 · 적용 중)은 「해제 후보」로 표시된다(자동 해제 없음)
        $hint = $data['tool'] === 'noshow_undo' && app(BookingCases::class)->liftCandidates() ? ' 예약 제한 「해제 후보」를 확인해 주세요.' : '';
        return back()->with('status', $label . ' 처리했어요.' . $hint);
    }
}
