<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\BookingCases;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * 「예약 확인 건」(관리자 개편 2단계 · 디자인 M-28): 직접 거래 예약의 노쇼 판정 · 시술 완료 확인 · 예약금 반환(결제를 켠 때만).
 * 표 starttoo_booking_cases 를 종류(?tab=) · 상태(?st=)로 보고, 오른쪽 상세(?sel=)에서 판정한다.
 * 판정 · 운영 도구는 예전 「예약」 화면과 같은 동작(direct-bookings.decide · direct-bookings.tool)을 그대로 쓴다.
 * 앱 API 라벨(BookingCases::KIND_LABEL · STATUS_LABEL)은 그대로 두고 콘솔 용어만 여기서 덮어쓴다.
 */
class AdminBookingChecksController extends AdminBaseController
{
    /** 탭 이름 → 종류 */
    public const TABS = ['노쇼 판정' => 'noshow', '시술 완료 확인' => 'done_claim', '예약금 반환' => 'deposit'];
    /** 상태 칩(디자인 순서). 「처리 중」은 아직 끝나지 않은 건 전체 */
    private const STATES = ['처리 중', '작가 응답 대기', '고객 소명 대기', '판정 대기', '인정', '기각', '전체'];
    /** 끝나지 않은 상태(BookingCases 의 OPEN 과 같다) */
    public const OPEN = ['waiting', 'escalated', 'appeal', 'review', 'pending', 'requested'];
    /**
     * 실제 상태 → 콘솔 상태 [이름, 색]. 종류마다:
     * done_claim: waiting 작가 응답 대기 → escalated 판정 대기(작가 분쟁 · 7일 무응답) → completed 인정 · rejected 기각
     * noshow: appeal 고객 소명 대기 → review 판정 대기 → accepted 인정 · rejected 기각(소명 기한이 지나면 자동 인정)
     * deposit: pending 판정 대기 → requested 작가 응답 대기(반환 요청) → returned · unreturned 인정 · rejected 기각
     */
    private const STATE_OF = [
        'waiting' => ['작가 응답 대기', 'blue'], 'requested' => ['작가 응답 대기', 'blue'], 'appeal' => ['고객 소명 대기', 'amber'],
        'escalated' => ['판정 대기', 'red'], 'review' => ['판정 대기', 'red'], 'pending' => ['판정 대기', 'red'],
        'completed' => ['인정', 'green'], 'accepted' => ['인정', 'green'], 'returned' => ['인정', 'green'], 'unreturned' => ['인정', 'green'],
        'rejected' => ['기각', 'gray'],
    ];
    /** 운영이 판정할 수 있는 상태: 운영 차례일 때만(작가 응답 · 고객 소명 기한 중에는 판정하지 않는다) */
    public const DECIDABLE = ['done_claim' => ['escalated'], 'noshow' => ['review'], 'deposit' => ['pending', 'requested']];
    /** 판정 버튼(왼쪽 = 아니요, 오른쪽 = 예). 값은 BookingCases::decide 의 verdict 그대로 */
    public const VERDICTS = [
        'done_claim' => ['reject' => '완료 아님', 'complete' => '시술 완료 처리'],
        'noshow' => ['reject' => '기각(노쇼 아님)', 'accept' => '노쇼 인정'],
        'deposit' => ['reject' => '기각', 'request' => '작가에게 반환 요청', 'returned' => '반환 확인 · 종결', 'unreturned' => '미반환 · 작가 제재(경고)'],
    ];
    private const AFTER = [
        'noshow' => '1년 안 노쇼 인정 2회부터 제재 현황의 예약 제한 후보에 올라가요(2회 30일 · 3회 이상 90일).',
        'done_claim' => '시술 완료로 처리하면 고객이 리뷰를 쓸 수 있어요.',
        'deposit' => '미반환으로 처리하면 작가에게 경고가 기록되고 고객에게 한국소비자원 안내가 가요.',
    ];

    /** 콘솔 상태 [이름, 색](예약 화면 「확인 건」 칸 · 예약 상세도 같은 기준) */
    public static function stateOf(string $status): array
    {
        return self::STATE_OF[$status] ?? [$status, 'gray'];
    }

    /** 확인 건 하나로 가는 주소(끝난 건도 보이게 상태는 「전체」) */
    public static function caseUrl(int $id, string $kind): string
    {
        return route('admin.booking-checks', ['tab' => array_search($kind, self::TABS, true) ?: '노쇼 판정', 'st' => '전체', 'sel' => $id]);
    }

    public function index(Request $request)
    {
        $payOn = Ui::paymentsOn();
        $tab = $request->query('tab');
        $tab = is_string($tab) && isset(self::TABS[$tab]) ? $tab : '노쇼 판정';
        // 결제를 끈 동안 예약금 반환 탭은 회색 · 누를 수 없다(주소로 와도 노쇼 판정으로)
        if ($tab === '예약금 반환' && !$payOn) $tab = '노쇼 판정';
        $kind = self::TABS[$tab];
        $st = in_array($request->query('st'), self::STATES, true) ? $request->query('st') : '처리 중';
        $statuses = match ($st) {
            '처리 중' => self::OPEN,
            '전체' => null,
            default => array_keys(array_filter(self::STATE_OF, fn ($s) => $s[0] === $st)),
        };
        $page = $this->page($request);
        $db = $this->db();
        // 목록 한 번: 확인 건 + 예약(작업 · 시술 일시)
        $rows = $db->table('starttoo_booking_cases as k')->join('starttoo_bookings as b', 'b.id', '=', 'k.booking_id')
            ->where('k.kind', $kind)->when($statuses !== null, fn ($q) => $q->whereIn('k.status', $statuses))
            ->orderByDesc('k.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)
            ->get(['k.id', 'k.kind', 'k.status', 'k.booking_id', 'k.customer_id', 'k.artist_id', 'k.due_at', 'k.decided_at', 'k.updated_at', 'b.subject']);
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $selId = (int) $request->query('sel', $rows->first()->id ?? 0);
        $list = $rows->map(function ($c) use ($selId) {
            [$label, $color] = self::stateOf($c->status);
            return ['id' => '확인 #' . $c->id, 'href' => Ui::url(['sel' => $c->id]), 'booking' => Ui::ref('B', $c->booking_id) . ' · ' . $c->subject,
                'people' => '작가 ' . Ui::ref('U', $c->artist_id) . ' · 고객 ' . Ui::ref('U', $c->customer_id),
                'state' => $label, 'pill' => Ui::pill($color), 'due' => $this->due($c), 'dueColor' => $this->late($c) ? '#A3301A' : '#55524C',
                'rowStyle' => Ui::rowBg((int) $c->id === $selId)];
        })->values()->all();

        $tabs = array_map(fn (string $t) => ['label' => $t, 'off' => $t === '예약금 반환' && !$payOn,
            'href' => Ui::url(['tab' => $t, 'st' => null, 'sel' => null, 'page' => null]),
            'style' => $t === '예약금 반환' && !$payOn ? 'height: 36px; padding: 0 14px; border-radius: 18px; font-size: 13px; font-weight: 700; background: #ECEAE5; color: #A8A39A; border: 1px solid #E4E0D8; display: inline-flex; align-items: center; cursor: not-allowed'
                : Ui::tab($t === $tab)], array_keys(self::TABS));

        return view('admin.booking-checks', [
            'tabs' => $tabs, 'payOn' => $payOn, 'tab' => $tab, 'st' => $st,
            // 상태 칩: 종류에 없는 상태는 빼고(노쇼에는 작가 응답 대기가 없고, 시술 완료 확인 · 예약금에는 고객 소명 대기가 없다)
            'states' => Ui::chips(array_values(array_filter(self::STATES, fn ($s) => !($kind === 'noshow' && $s === '작가 응답 대기')
                && !($kind !== 'noshow' && $s === '고객 소명 대기'))), $st, 'st', ['sel', 'page']),
            'rows' => $list, 'sel' => $selId ? $this->detail($selId, $kind) : null,
            'canDecide' => $this->can($request, 'case.decide'), 'page' => $page,
            'pages' => Ui::pages($page, $more, $page + ($more ? 1 : 0)),
        ]);
    }

    /** 기한 칸: 기한이 있으면 그때까지, 끝났으면 처리일, 운영 차례(기한 없음)면 기다린 시간 */
    private function due(object $c): string
    {
        if (!in_array($c->status, self::OPEN, true)) return Ui::date($c->decided_at ?? $c->updated_at, 'm.d') . ' 처리';
        if ($c->due_at) return Ui::date($c->due_at, 'm.d H:i') . '까지';
        return Ui::ago($c->updated_at) . '부터 판정 대기';
    }

    /** 운영 차례이거나 기한이 지난 건은 빨갛게 */
    private function late(object $c): bool
    {
        if (!in_array($c->status, self::OPEN, true)) return false;
        return in_array($c->status, self::DECIDABLE[$c->kind] ?? [], true) || ($c->due_at && Carbon::parse($c->due_at)->isPast());
    }

    private function detail(int $id, string $kind): ?array
    {
        $db = $this->db();
        $cases = app(BookingCases::class);
        // 다른 탭의 번호가 오면 보이지 않는다(탭과 상세가 어긋나지 않게)
        $c = $db->table('starttoo_booking_cases')->where('id', $id)->where('kind', $kind)->first();
        if (!$c) return null;
        $b = $db->table('starttoo_bookings as b')->leftJoin('starttoo_users as cu', 'cu.id', '=', 'b.customer_id')
            ->leftJoin('starttoo_users as a', 'a.id', '=', 'b.artist_id')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'b.artist_id')
            ->where('b.id', $c->booking_id)->first(['b.id', 'b.subject', 'b.starts_at', 'b.consultation_id', 'cu.nickname as customer', 'a.nickname as artist',
                's.studio_name', 's.activity_name']);
        $v = $cases->view($c);
        [$label, $color] = self::stateOf($c->status);
        $open = in_array($c->status, self::OPEN, true);
        $at = fn ($t) => $t ? Ui::date($t, 'm.d H:i') : null;
        // 작가가 「시술 완료」로 닫은 건은 운영 판정이 아니다(decided_by 없음)
        $decided = $c->decided_at ? $at($c->decided_at) . ($v['by_operator'] ? ' · 운영 판정' : ($c->status === 'completed' ? ' · 작가 시술 완료' : '')) : null;
        // 타임라인: [단계, 내용, 0 아직 · 1 지남 · 2 지금]
        $tl = match ($kind) {
            'noshow' => [
                ['작가 노쇼 신고', $at($c->created_at) . ' · 증빙 ' . count($v['evidence_urls']) . '장', 1],
                ['고객 소명', $c->appealed_at ? $at($c->appealed_at) . ' · 소명 있음'
                    : ($c->status === 'appeal' ? $at($c->due_at) . '까지 소명 대기' : '소명 없음'), $c->appealed_at ? 1 : ($c->status === 'appeal' ? 2 : 1)],
            ],
            'done_claim' => [
                ['고객 「시술 받았어요」', $at($c->created_at), 1],
                ['작가 응답', match (true) {
                    !empty($c->replied_at) => $at($c->replied_at) . ' · 분쟁 접수(사유 · 증빙)',
                    $c->status === 'waiting' => $at($c->due_at) . '까지 응답 대기',
                    $c->status === 'escalated' => '응답 기한이 지나 운영 확인으로',
                    default => '응답 없음',
                }, $c->status === 'waiting' ? 2 : 1],
            ],
            default => [
                ['고객 예약금 미반환 신고', $at($c->created_at), 1],
                ['작가에게 반환 요청', $c->status === 'requested' ? '반환 확인 대기' : (in_array($c->status, ['returned', 'unreturned'], true) ? '요청함' : '아직'),
                    $c->status === 'requested' ? 2 : (in_array($c->status, ['returned', 'unreturned'], true) ? 1 : 0)],
            ],
        };
        $tl[] = ['판정', $open ? (in_array($c->status, self::DECIDABLE[$kind], true) ? '운영 판정 대기' : '아직') : $label . ($decided ? ' · ' . $decided : ''),
            $open ? (in_array($c->status, self::DECIDABLE[$kind], true) ? 2 : 0) : 1];

        // 증빙 · 소명: 노쇼는 작가 신고 · 고객 소명, 시술 완료 확인은 작가 분쟁 사유 · 고객 메모, 예약금은 고객 신고
        [$proofLabel, $proofText, $proofImages, $replyLabel, $replyText, $replyImages] = match ($kind) {
            'noshow' => ['작가 증빙', $c->note, $v['evidence_urls'], '고객 소명', $c->appeal_note, $v['appeal_evidence_urls']],
            'done_claim' => ['작가 분쟁 사유 · 증빙', $c->reply_note ?? null, $v['evidence_urls'], '고객 「시술 받았어요」 메모', $c->note, []],
            default => ['고객 신고 내용', $c->note, [], null, null, []],
        };
        $decidable = in_array($c->status, self::DECIDABLE[$kind], true) && ($kind !== 'deposit' || Ui::paymentsOn());

        return ['rawId' => (int) $c->id, 'id' => '확인 #' . $c->id, 'type' => array_search($kind, self::TABS, true), 'kind' => $kind,
            'status' => $c->status, 'state' => $label, 'pill' => Ui::pill($color),
            'booking' => Ui::ref('B', $c->booking_id) . ' · ' . ($b->subject ?? '-'),
            'bookingHref' => route('admin.direct-bookings', ['sel' => $c->booking_id]),
            'artist' => ($b->artist ?? '-') . ' (' . Ui::ref('U', $c->artist_id) . ')' . (($shop = $b->studio_name ?? $b->activity_name ?? null) ? ' · ' . $shop : ''),
            'artistHref' => Ui::memberUrl((int) $c->artist_id),
            'customer' => ($b->customer ?? '-') . ' (' . Ui::ref('U', $c->customer_id) . ')', 'customerHref' => Ui::memberUrl((int) $c->customer_id),
            'customerNoShows' => $kind === 'noshow' ? $cases->customerNoShowCount((int) $c->customer_id) . '회(최근 1년, 인정만)' : null,
            'when' => $b ? Ui::date($b->starts_at, 'Y.m.d H:i') : '-',
            'due' => $open && $c->due_at ? $at($c->due_at) . '까지' : ($open ? '기한 없음(운영 차례)' : $decided),
            'tl' => array_map(fn ($t) => ['k' => $t[0], 'v' => $t[1], 'step' => $t[2]], $tl),
            'proofLabel' => $proofLabel, 'proofText' => $proofText, 'proofImages' => $proofImages,
            'replyLabel' => $replyLabel, 'replyText' => $replyText, 'replyImages' => $replyImages,
            'decisionMemo' => $c->decision_memo,
            'chatHref' => $b && Route::has('admin.chats') ? route('admin.chats', ['sel' => $b->consultation_id]) : null,
            'verdicts' => $decidable ? self::VERDICTS[$kind] : [], 'after' => self::AFTER[$kind],
            'decideAction' => route('admin.direct-bookings.decide', $c->id), 'toolAction' => route('admin.direct-bookings.tool', $c->booking_id),
            // 운영 도구(F13): 인정된 노쇼 취소 · 작가 응답 / 고객 소명 기한 변경
            'canUndoNoShow' => $kind === 'noshow' && $c->status === 'accepted',
            'canChangeDue' => in_array($c->status, ['waiting', 'appeal'], true),
            'dueInput' => $c->due_at ? Carbon::parse($c->due_at)->timezone('Asia/Seoul')->format('Y-m-d\TH:i') : null,
        ];
    }
}
