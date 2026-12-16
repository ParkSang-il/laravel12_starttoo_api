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
 * 결제를 끈 동안의 직접 거래 예약(starttoo_bookings) 목록 「예약」(관리자 개편 2단계 · 디자인 M-29).
 * - 상태 칩(?st=) · 검색(?q= 예약 # · 회원 # · 상점 이름) · 회원 필터(?member=, 회원 상세에서)
 * - 예약 상세(?sel=): 견적의 예약금 · 받는 방법 · 취소 기준, 90일 작가 취소 수, 고객 1년 노쇼 수, 확인 건 링크, 운영 취소
 * - 노쇼 판정 · 시술 완료 확인 · 예약금 반환은 「예약 확인 건」(AdminBookingChecksController), 판정 POST(decide)는 이 컨트롤러에 그대로 둔다
 * - 예약 제한 · 작가 취소 누적 처리(restrict · restrictDecide · restrictLift · artistCancel)는 「제재 현황」 화면이 같은 라우트를 쓴다
 */
class AdminDirectBookingsController extends AdminBaseController
{
    /** 상태 칩(디자인 순서) */
    private const STATES = ['전체', '확정 대기', '예약 확정', '변경 요청', '시술 완료 대기', '시술 완료', '취소', '거절', '요청 만료', '노쇼'];
    /** 직접 거래 예약 상태 라벨 · 색(회원 상세 「최근 예약」도 같은 기준으로 쓴다). 「확정」은 시술 완료와 헷갈려 「예약 확정」(12-16) */
    public const STATUS = ['pending' => ['확정 대기', 'amber'], 'confirmed' => ['예약 확정', 'green'], 'change_requested' => ['변경 요청', 'amber'],
        'completed' => ['시술 완료', 'green'], 'cancelled' => ['취소', 'gray'], 'rejected' => ['거절', 'gray'], 'expired' => ['요청 만료', 'gray'], 'no_show' => ['노쇼', 'red']];

    /** 화면 상태: 시술 시각이 지난 확정 예약은 「시술 완료 대기」(칩 필터와 같은 기준) */
    private static function state(object $b): array
    {
        if ($b->status === 'confirmed' && Carbon::parse($b->starts_at)->isPast()) return ['시술 완료 대기', 'blue'];
        return self::STATUS[$b->status] ?? [$b->status, 'gray'];
    }

    public function index(Request $request)
    {
        // 회원 필터(회원 상세 「예약」에서): 고객이나 작가로 그 회원이 낀 예약만
        $member = ctype_digit((string) $request->query('member', '')) ? (int) $request->query('member') : null;
        // 상태 칩(?st=). 예전 ?tab= 링크(대시보드 · 회원 상세 · 오픈견적)도 받는다: 칩에 있는 이름이면 그 칩, 아니면 「전체」
        $st = $request->query('st', $request->query('tab'));
        if ($st === '확정') $st = '예약 확정'; // 예전 이름으로 저장된 링크
        $st = is_string($st) && in_array($st, self::STATES, true) ? $st : '전체';
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 40);
        $db = $this->db();
        $q = $db->table('starttoo_bookings as b')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'b.artist_id');
        if ($member) $q->where(fn ($w) => $w->where('b.customer_id', $member)->orWhere('b.artist_id', $member));
        if ($term !== '') {
            // 「34」 · 「#34」 · 「예약 #34」 · 「B-34」는 예약 번호, 「회원 #12」 · 「U-12」는 그 회원(고객 · 작가)의 예약, 나머지는 상점 이름
            $bookingId = Ui::parseId($term, 'B');
            $userId = Ui::parseId($term, 'U');
            if ($bookingId !== null) $q->where('b.id', $bookingId);
            elseif ($userId !== null) $q->where(fn ($w) => $w->where('b.customer_id', $userId)->orWhere('b.artist_id', $userId));
            else {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('s.studio_name', 'like', $like)->orWhere('s.activity_name', 'like', $like));
            }
        }
        $now = now();
        match ($st) {
            '확정 대기' => $q->where('b.status', 'pending'),
            '예약 확정' => $q->where('b.status', 'confirmed')->where('b.starts_at', '>=', $now),
            '변경 요청' => $q->where('b.status', 'change_requested'),
            '시술 완료 대기' => $q->where('b.status', 'confirmed')->where('b.starts_at', '<', $now),
            '시술 완료' => $q->where('b.status', 'completed'),
            '취소' => $q->where('b.status', 'cancelled'),
            '거절' => $q->where('b.status', 'rejected'),
            '요청 만료' => $q->where('b.status', 'expired'),
            '노쇼' => $q->where('b.status', 'no_show'),
            default => null,
        };
        $page = $this->page($request);
        $rows = $q->orderByDesc('b.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)
            ->get(['b.id', 'b.status', 'b.starts_at', 'b.subject', 'b.customer_id', 'b.artist_id', 's.studio_name', 's.activity_name']);
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        // 「확인 건」 칸: 이 페이지 예약의 끝나지 않은 확인 건을 한 번에(결제를 끈 동안 예약금 건은 빼고)
        $openCases = $rows->isEmpty() ? collect() : $db->table('starttoo_booking_cases')->whereIn('booking_id', $rows->pluck('id')->all())
            ->whereIn('status', AdminBookingChecksController::OPEN)->when(!Ui::paymentsOn(), fn ($w) => $w->where('kind', '<>', 'deposit'))
            ->orderBy('id')->get(['id', 'booking_id', 'kind'])->keyBy('booking_id');
        $selId = (int) $request->query('sel', $rows->first()->id ?? 0);
        $list = $rows->map(function ($b) use ($selId, $openCases) {
            [$label, $color] = self::state($b);
            $case = $openCases->get($b->id);
            return ['id' => Ui::ref('B', $b->id), 'href' => Ui::url(['sel' => $b->id]), 'work' => $b->subject,
                'artist' => Ui::ref('U', $b->artist_id), 'shop' => $b->studio_name ?: ($b->activity_name ?: '-'), 'customer' => Ui::ref('U', $b->customer_id),
                'when' => Ui::date($b->starts_at, 'm.d H:i'), 'state' => $label, 'pill' => Ui::pill($color),
                'check' => $case ? '확인 #' . $case->id : null, 'checkHref' => $case ? AdminBookingChecksController::caseUrl((int) $case->id, $case->kind) : null,
                'rowStyle' => Ui::rowBg((int) $b->id === $selId)];
        })->values()->all();
        return view('admin.direct-bookings', [
            'states' => Ui::chips(self::STATES, $st, 'st', ['sel', 'page', 'tab']), 'st' => $st, 'q' => $term,
            'rows' => $list, 'sel' => $selId ? $this->detail($selId) : null,
            'canDecide' => $this->can($request, 'case.decide'), 'member' => $member,
            'pages' => Ui::pages($page, $more, $page + ($more ? 1 : 0)),
        ]);
    }

    private function detail(int $id): ?array
    {
        $db = $this->db();
        $b = $db->table('starttoo_bookings as b')->leftJoin('starttoo_users as c', 'c.id', '=', 'b.customer_id')->leftJoin('starttoo_users as a', 'a.id', '=', 'b.artist_id')
            ->leftJoin('starttoo_shops as s', 's.user_id', '=', 'b.artist_id')
            ->where('b.id', $id)->first(['b.*', 'c.nickname as customer', 'a.nickname as artist', 's.studio_name', 's.activity_name']);
        if (!$b) return null;
        $quote = $db->table('starttoo_quotes')->where('id', $b->quote_id)->first(['deposit', 'deposit_method', 'deposit_method_note', 'cancel_terms', 'total']);
        $cases = app(BookingCases::class);
        $s = self::state($b);
        return ['id' => Ui::ref('B', $b->id), 'rawId' => (int) $b->id, 'subject' => $b->subject, 'state' => $s[0], 'pill' => Ui::pill($s[1]),
            'shop' => $b->studio_name ?: ($b->activity_name ?: '-'),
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
            // 확인 건은 「예약 확인 건」에서 판정한다: 여기서는 번호 · 종류 · 상태와 그 건으로 가는 링크만(결제를 끈 동안 예약금 건은 빼고, R2)
            'cases' => $db->table('starttoo_booking_cases')->where('booking_id', $id)->when(!Ui::paymentsOn(), fn ($q) => $q->where('kind', '<>', 'deposit'))
                ->orderBy('id')->get(['id', 'kind', 'status', 'created_at'])->map(function ($c) {
                    [$label, $color] = AdminBookingChecksController::stateOf($c->status);
                    return ['id' => '확인 #' . $c->id, 'type' => array_search($c->kind, AdminBookingChecksController::TABS, true) ?: $c->kind,
                        'state' => $label, 'pill' => Ui::pill($color), 'at' => Ui::date($c->created_at, 'm.d H:i'),
                        'href' => AdminBookingChecksController::caseUrl((int) $c->id, $c->kind)];
                })->all()];
    }

    /**
     * 확인 건 판정(「예약 확인 건」 상세의 두 버튼). 처리 뒤 같은 탭 · 상태 · 페이지의 그 건으로 돌아간다.
     * 화면을 연 때의 상태(expect)와 지금 상태가 다르면 거절한다(다른 운영자 처리 · 소명 접수 · 기한 경과).
     * 판정은 운영 차례(DECIDABLE)일 때만, 실제 전이는 BookingCases::decide 가 건 행을 잠그고 다시 확인한다.
     */
    public function decide(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['verdict' => ['required', 'string', 'max:20'], 'memo' => ['required', 'string', 'max:500'],
            'expect' => ['required', 'string', 'max:12'], 'tab' => ['nullable', 'string', 'max:20'], 'st' => ['nullable', 'string', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1']]);
        $back = redirect()->route('admin.booking-checks', array_filter(['tab' => $data['tab'] ?? null, 'st' => $data['st'] ?? null,
            'page' => $data['page'] ?? null, 'sel' => $id], fn ($v) => $v !== null && $v !== ''));
        $c = $this->db()->table('starttoo_booking_cases')->where('id', $id)->first(['kind', 'status']);
        $error = match (true) {
            !$c => '확인 건을 찾을 수 없어요.',
            $c->status !== $data['expect'] => '그사이 상태가 바뀌었어요(다른 운영자 처리 · 소명 접수 · 기한 경과). 화면을 다시 확인해주세요.',
            $c->kind === 'deposit' && !Ui::paymentsOn() => '예약금 반환은 결제를 켜면 쓸 수 있어요.',
            !in_array($c->status, AdminBookingChecksController::DECIDABLE[$c->kind] ?? [], true) => '지금은 판정할 차례가 아니에요.',
            !isset(AdminBookingChecksController::VERDICTS[$c->kind][$data['verdict']]) => '판정을 확인해주세요.',
            default => null,
        };
        if ($error !== null) return $back->withErrors(['verdict' => $error]);
        try {
            app(BookingCases::class)->decide($id, $data['verdict'], trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return $back->withErrors(['verdict' => $e->getMessage()]);
        }
        $label = AdminBookingChecksController::VERDICTS[$c->kind][$data['verdict']];
        $this->audit($request, '제재', '직접 거래 확인 건 판정 · ' . $label . ' · ' . trim($data['memo']), "booking_case_{$id}");
        Ui::forgetBadges();
        return $back->with('status', $label . ' 처리했어요.');
    }

    /** 노쇼 예약 제한 「적용 예정」(30 · 90일, 소명 기간 뒤 확정) 또는 「적용 안 함」(0) — R1 · S1 */
    public function restrict(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'case.decide');
        $data = $request->validate(['days' => ['required', 'in:0,30,90'], 'memo' => ['required', 'string', 'max:300']]);
        try {
            $rid = app(BookingCases::class)->applyNoShowRestriction($id, (int) $data['days'], trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException | \DomainException $e) {
            return back()->withErrors(['tool' => $e->getMessage()])->withInput();
        }
        $label = (int) $data['days'] > 0 ? "예약 제한 {$data['days']}일 적용 예정(소명 대기)" : '예약 제한 제안 안 함';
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
        $data = $request->validate(['level' => ['required', 'in:warn,limit,skip'], 'memo' => ['required', 'string', 'max:300']]);
        try {
            $rid = app(BookingCases::class)->applyArtistCancel($id, $data['level'], trim($data['memo']), (int) $this->admin($request)->id);
        } catch (\DomainException $e) {
            return back()->withErrors(['act' => $e->getMessage()])->withInput();
        }
        $label = ['limit' => '노출 제한 적용 예정(소명 대기)', 'warn' => '경고', 'skip' => '제안 안 함'][$data['level']];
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
