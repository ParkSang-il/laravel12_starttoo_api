<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\OpenRequests;
use App\Services\Starttoo\Profiles;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * M-OQ-01 「오픈견적」 메뉴(디자인 AdminOpenQuotes): 지표 · 지역별 공급 · 목록(탭 6개) · 상세 · 조치.
 * 사진 · 고객 원문은 사유를 입력한 뒤 30분만 볼 수 있고 감사 로그에 남는다(채팅 열람과 같은 방식).
 * 조치(커버업 판정 · 숨김 · 해제 · 강제 마감 · 사진 삭제 · 견적 숨김)는 처리 사유와 함께 고객 · 작가에게 알림, 감사 로그.
 */
class AdminOpenQuotesController extends AdminBaseController
{
    private const TABS = ['신고 있음', '견적 0건', '진행 중', '마감', '숨김', '전체'];
    private const VIEW_REASONS = ['신고 처리', '커버업 판정', '분쟁 조정'];
    private const OPEN_MINUTES = 30;
    private const ACTIONS = ['cover_ok' => '커버업 판정 · 문제없음', 'cover_reject' => '커버업 판정 · 수정 → 숨김', 'hide' => '요청 숨김',
        'unhide' => '숨김 해제', 'dismiss' => '신고 문제없음(자동 숨김이면 해제)', 'close' => '강제 마감', 'photos' => '사진 삭제'];

    private function reportCounts()
    {
        // 요청 신고 + 그 요청의 견적 신고(미처리)
        return $this->db()->table('starttoo_reports as rp')->where('rp.status', 'pending')
            ->leftJoin('starttoo_open_quotes as rq', fn ($j) => $j->on('rq.id', '=', $this->db()->raw('cast(rp.target_id as unsigned)'))->where('rp.target_type', '=', 'open_quote'))
            ->whereIn('rp.target_type', ['open_request', 'open_quote'])
            ->selectRaw("case when rp.target_type = 'open_request' then cast(rp.target_id as unsigned) else rq.request_id end as request_id, count(*) as n, max(rp.reason) as reason")
            ->groupBy('request_id');
    }

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : '신고 있음';
        $days = (int) $request->query('days', 7) === 30 ? 30 : 7;
        $since = now()->subDays($days);
        $db = $this->db();
        $regions = collect(app(Profiles::class)->options()['regions'])->pluck('label', 'id');
        $reports = $this->reportCounts()->get()->keyBy('request_id');
        $quoteCount = '(select count(*) from starttoo_open_quotes q where q.request_id = r.id and q.status in (\'sent\', \'reacted\') and q.hidden_at is null)';

        $q = $db->table('starttoo_open_requests as r')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.customer_id');
        match ($tab) {
            '신고 있음' => $q->whereIn('r.id', $reports->keys()->filter()->all() ?: [0])->where(fn ($w) => $w->whereNull('r.hidden_at')->orWhere('r.hide_auto', true)),
            '견적 0건' => $q->where('r.status', 'open')->whereNull('r.hidden_at')->whereRaw("$quoteCount = 0"),
            '진행 중' => $q->where('r.status', 'open')->whereNull('r.hidden_at'),
            '마감' => $q->where('r.status', 'closed')->whereNull('r.hidden_at'),
            '숨김' => $q->whereNotNull('r.hidden_at'),
            default => null,
        };
        $page = max(1, (int) $request->query('page', 1));
        // 미성년자 · 사진 · 개인정보 신고(목표 24시간)는 「신고 있음」 맨 위, 오래 기다린 순
        $urgent = app(OpenRequests::class)->urgentReports();
        if ($tab === '신고 있음' && $urgent) {
            $q->orderByRaw('case when r.id in (' . implode(',', array_map('intval', array_keys($urgent))) . ') then 0 else 1 end');
            asort($urgent);
            $q->orderByRaw('field(r.id, ' . implode(',', array_map('intval', array_keys($urgent))) . ')');
        }
        $rows = $q->orderByDesc('r.created_at')->offset(($page - 1) * 30)->limit(31)
            ->get(['r.*', 'u.nickname', $db->raw("$quoteCount as quotes"),
                $db->raw("(select count(*) from starttoo_open_quotes q2 where q2.request_id = r.id and q2.status = 'reacted') as reacted")]);
        $selId = (int) $request->query('sel', $rows->first()->id ?? 0);
        $list = $rows->take(30)->map(fn ($r) => $this->row($r, $regions, $reports, $selId, $urgent))->values()->all();

        // 지표(최근 N일)
        $base = $db->table('starttoo_open_requests')->where('created_at', '>=', $since);
        $total = (clone $base)->count();
        $withQuote = (clone $base)->whereExists(fn ($e) => $e->selectRaw('1')->from('starttoo_open_quotes as q')->whereColumn('q.request_id', 'starttoo_open_requests.id'))->count();
        $quotes = $db->table('starttoo_open_quotes as q')->join('starttoo_open_requests as r', 'r.id', '=', 'q.request_id')->where('r.created_at', '>=', $since)->count();
        $firsts = $db->table('starttoo_open_requests as r')->where('r.created_at', '>=', $since)
            ->joinSub($db->table('starttoo_open_quotes')->groupBy('request_id')->selectRaw('request_id, min(created_at) as first_at'), 'f', 'f.request_id', '=', 'r.id')
            ->get(['r.created_at', 'f.first_at'])->map(fn ($x) => Carbon::parse($x->created_at)->diffInMinutes(Carbon::parse($x->first_at)))->sort()->values();
        $booked = $db->table('starttoo_open_quotes as q')->join('starttoo_open_requests as r', 'r.id', '=', 'q.request_id')->where('r.created_at', '>=', $since)
            ->where('q.reaction', 'book')->distinct()->count('q.request_id');
        $today = $db->table('starttoo_open_requests')->where('created_at', '>=', today())->count();
        $yesterday = $db->table('starttoo_open_requests')->whereBetween('created_at', [today()->subDay(), today()])->count();
        $kpis = [
            ['오늘 올라온 오픈견적', number_format($today), "어제 {$yesterday}"],
            ['견적 1건 이상 받은 비율', $total ? round($withQuote / $total * 100).'%' : '-', "최근 {$days}일"],
            ['요청당 평균 견적', $total ? round($quotes / $total, 1).'건' : '-', "최근 {$days}일"],
            ['첫 견적까지', $firsts->count() ? '평균 '.round($firsts->avg()).'분' : '-', $firsts->count() ? '중앙값 '.$firsts[intdiv($firsts->count(), 2)].'분' : ''],
            ['예약 요청 전환', $withQuote ? round($booked / $withQuote * 100).'%' : '-', '견적 받은 요청 중'],
        ];

        // 지역별 공급: 최근 N일 요청 수 · 활동 작가 수 · 견적 받은 비율
        $supply = app(OpenRequests::class)->supply();
        $reqBy = $db->table('starttoo_open_requests')->where('created_at', '>=', $since)->groupBy('region')
            ->selectRaw('region, count(*) as n, sum(exists(select 1 from starttoo_open_quotes q where q.request_id = starttoo_open_requests.id)) as got')->get();
        $regionCards = $reqBy->sortByDesc('n')->take(12)->map(function ($g) use ($supply, $regions) {
            $rate = $g->n ? round($g->got / $g->n * 100) : 0;
            return ['name' => $regions[$g->region] ?? $g->region, 'req' => (int) $g->n, 'artists' => $supply[$g->region] ?? 0, 'rate' => $rate.'%',
                'style' => 'padding: 8px 12px; border-radius: 10px; display: flex; flex-direction: column; gap: 2px; ' . Ui::pillColors($rate >= 80 ? 'green' : ($rate >= 50 ? 'amber' : 'red'))];
        })->values()->all();

        $sel = $selId ? $this->detail($request, $selId, $regions, $reports) : null;
        return view('admin.open-quotes', [
            'tabs' => Ui::tabs(self::TABS, $tab), 'rows' => $list, 'kpis' => $kpis, 'regions' => $regionCards, 'days' => $days, 'sel' => $sel,
            'actions' => self::ACTIONS, 'viewReasons' => self::VIEW_REASONS,
            'canAct' => $this->can($request, 'report.hide'), 'canOpen' => $this->can($request, 'chat.view'),
            'pages' => Ui::pages($page, $rows->count() > 30, $page + ($rows->count() > 30 ? 1 : 0)),
        ]);
    }

    private function row(object $r, $regions, $reports, int $selId, array $urgent = []): array
    {
        $state = $r->hidden_at ? ($r->hide_auto ? ['자동 숨김(24시간 미처리)', 'red'] : ['숨김', 'red']) : ($r->status === 'open' ? ['진행 중', 'green'] : ['마감', 'gray']);
        $first = $urgent[$r->id] ?? null;
        $late = $first && Carbon::parse($first)->lte(now()->subHours(OpenRequests::URGENT_REPORT_HOURS));
        $left = $r->status === 'open' ? max(0, (int) ceil(now()->diffInMinutes(Carbon::parse($r->closes_at), false) / 1440)).'일' : '—';
        return ['id' => Ui::ref('OQ', $r->id), 'date' => Ui::date($r->created_at, 'm.d H:i'), 'title' => $this->title($r),
            'region' => $regions[$r->region] ?? $r->region, 'customer' => Ui::maskName($r->nickname), 'quotes' => (int) $r->quotes . '건',
            'reacted' => (int) $r->reacted . '건', 'left' => $left, 'state' => $state[0], 'pill' => Ui::pill($state[1]),
            'report' => isset($reports[$r->id]) ? '신고 ' . $reports[$r->id]->n : '',
            'urgent' => $first ? '미성년자 · 사진 · 개인정보 · ' . ($late ? '기한 지남' : Ui::date(Carbon::parse($first)->addHours(OpenRequests::URGENT_REPORT_HOURS), 'm.d H:i') . '까지') : '',
            'urgentPill' => Ui::pill($late ? 'ink' : 'amber'),
            'href' => Ui::url(['sel' => $r->id]), 'rowStyle' => (int) $r->id === $selId ? 'background: #F4F2EE' : 'background: #FFFFFF'];
    }

    private function title(object $r): string
    {
        $parts = collect(app(\App\Services\Starttoo\Artworks::class)->options()['body_parts'])->pluck('label', 'id');
        return implode(' · ', array_filter([$parts[$r->body_part] ?? $r->body_part, $r->size, OpenRequests::KINDS[$r->kind] ?? $r->kind]));
    }

    private function detail(Request $request, int $id, $regions, $reports): ?array
    {
        $r = $this->db()->table('starttoo_open_requests as r')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.customer_id')->where('r.id', $id)->first(['r.*', 'u.nickname']);
        if (!$r) return null;
        $grant = $request->session()->get('admin_openq_open.' . $id);
        $opened = $grant && time() - (int) $grant['at'] <= self::OPEN_MINUTES * 60;
        $quotes = $this->db()->table('starttoo_open_quotes as q')->leftJoin('starttoo_users as a', 'a.id', '=', 'q.artist_id')
            ->leftJoin('starttoo_shops as s', 's.user_id', '=', 'q.artist_id')->where('q.request_id', $id)->orderBy('q.sent_at')
            ->get(['q.*', 'a.nickname', 's.studio_name']);
        // 반응한 견적의 예약을 한 번에(견적마다 조회하지 않는다)
        $rooms = $quotes->pluck('consultation_id')->filter()->map(fn ($v) => (int) $v)->all();
        $bookings = $rooms ? $this->db()->table('starttoo_bookings')->whereIn('consultation_id', $rooms)->groupBy('consultation_id')
            ->selectRaw('consultation_id, max(id) as id')->pluck('id', 'consultation_id') : collect();
        $quotes = $quotes->map(function ($q) use ($bookings) {
                $state = $q->hidden_at ? ['숨김', 'red'] : match ($q->status) {
                    'reacted' => ['고객 반응 · ' . ($q->reaction === 'book' ? '예약 요청' : '문의'), 'green'], 'withdrawn' => ['거둠', 'gray'], default => ['보냄', 'blue'] };
                // 고객이 반응한 견적: 연결된 상담(채팅) · 직접 거래 예약으로 가는 링크
                $room = $q->consultation_id ? (int) $q->consultation_id : null;
                $booking = $room ? ($bookings[$room] ?? null) : null;
                return ['id' => (int) $q->id, 'artist' => trim(($q->studio_name ?? '') . ' · ' . ($q->nickname ?? ''), ' ·'),
                    'chatHref' => $room && \Illuminate\Support\Facades\Route::has('admin.chats') ? route('admin.chats', ['sel' => $room]) : null,
                    'bookingHref' => $booking ? route('admin.direct-bookings', ['tab' => '전체', 'sel' => $booking]) : null,
                    'detail' => '총 ' . Ui::won((int) $q->total) . ' · 예약금 ' . Ui::won((int) $q->deposit) . ' · ' . ($q->deposit_method === 'transfer' ? '계좌이체' : ($q->deposit_method === 'onsite' ? '현장 결제' : '기타')) . ((int) $q->version > 1 ? ' · v' . $q->version : ''),
                    'state' => $state[0], 'pill' => Ui::pill($state[1]), 'hidden' => $q->hidden_at !== null,
                    'action' => route('admin.open-quotes.act', $q->request_id)];
            })->all();
        $state = $r->hidden_at ? ['숨김', 'red'] : ($r->status === 'open' ? ['진행 중', 'green'] : ['마감', 'gray']);
        $rep = $reports[$id] ?? null;
        $photos = [...(json_decode($r->ref_images ?? '[]', true) ?: []), ...(json_decode($r->body_images ?? '[]', true) ?: [])];
        return ['id' => Ui::ref('OQ', $r->id), 'rawId' => (int) $r->id, 'title' => $this->title($r), 'state' => $state[0], 'pill' => Ui::pill($state[1]),
            'region' => $regions[$r->region] ?? $r->region,
            'budget' => app(OpenRequests::class)->budgetLabel($r),
            'customer' => $opened ? ($r->nickname ?? '-') . ' (' . Ui::ref('U', $r->customer_id) . ')' : Ui::maskName($r->nickname),
            'customerHref' => $opened ? Ui::memberUrl((int) $r->customer_id) : null,
            'period' => Ui::date($r->created_at, 'm.d H:i') . ' 올림 · ' . ($r->status === 'open' ? Ui::date($r->closes_at, 'm.d H:i') . ' 마감 예정' : '마감(' . ($r->close_reason === 'admin' ? '운영' : ($r->close_reason === 'self' ? '고객' : '기간')) . ')'),
            'cover' => $r->kind === 'cover' ? ($r->cover_verdict === 'ok' ? '문제없음' : ($r->cover_verdict === 'reject' ? '수정 요청 → 숨김' : '판정 전')) : null,
            'report' => $rep ? '미처리 신고 ' . $rep->n . '건' : '없음', 'reportColor' => $rep ? '#A3301A' : '#66625B',
            'reportsHref' => $rep ? route('admin.reports') : null,
            'opened' => $opened, 'grantText' => $opened ? '열람 사유: ' . $grant['reason'] . ' · ' . date('H:i', (int) $grant['at'] + self::OPEN_MINUTES * 60) . '까지' : '',
            'memo' => $opened ? ($r->memo ?: '(내용 없음)') : null,
            'photos' => $opened ? array_map(fn ($p) => app(\App\Services\Starttoo\MediaUrls::class)->url($p, 300), $photos) : [],
            'photoCount' => count($photos), 'photosDeleted' => $r->photos_deleted_at !== null, 'hiddenReason' => $r->hidden_reason,
            'quotes' => $quotes, 'openAction' => route('admin.open-quotes.open', $r->id), 'actAction' => route('admin.open-quotes.act', $r->id)];
    }

    /** 사진 · 고객 원문 열람: 사유 입력 → 30분, 감사 로그 */
    public function open(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'chat.view');
        $data = $request->validate(['reason' => ['required', 'in:' . implode(',', self::VIEW_REASONS)]]);
        abort_unless($this->db()->table('starttoo_open_requests')->where('id', $id)->exists(), 404);
        $request->session()->put('admin_openq_open.' . $id, ['reason' => $data['reason'], 'at' => time()]);
        $this->audit($request, '접속', '오픈견적 원문 열람 · ' . $data['reason'], "OQ-{$id}");
        return back();
    }

    /** 조치 적용(사유 필수 → 고객 · 작가 알림, 감사 로그) */
    public function act(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'report.hide');
        $data = $request->validate([
            'action' => ['required', 'in:' . implode(',', [...array_keys(self::ACTIONS), 'quote_hide', 'quote_unhide'])],
            'reason' => ['required', 'string', 'max:300'], 'quote_id' => ['nullable', 'integer'],
        ]);
        try {
            app(OpenRequests::class)->moderate($id, $data['action'], trim($data['reason']), isset($data['quote_id']) ? (int) $data['quote_id'] : null);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['action' => $e->getMessage()]);
        }
        // 이 요청 · 견적의 미처리 신고는 처리 완료로
        $quoteIds = $this->db()->table('starttoo_open_quotes')->where('request_id', $id)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $this->db()->table('starttoo_reports')->where('status', 'pending')
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('target_type', 'open_request')->where('target_id', (string) $id))
                ->orWhere(fn ($x) => $x->where('target_type', 'open_quote')->whereIn('target_id', $quoteIds ?: ['-'])))
            ->update(['status' => in_array($data['action'], ['cover_ok', 'unhide', 'dismiss', 'quote_unhide'], true) ? 'dismissed' : 'resolved', 'updated_at' => now()]);
        $label = self::ACTIONS[$data['action']] ?? ($data['action'] === 'quote_hide' ? '견적 숨김' : '견적 숨김 해제');
        $this->audit($request, '콘텐츠', "오픈견적 {$label} · " . trim($data['reason']), "OQ-{$id}" . (isset($data['quote_id']) ? " · 견적 {$data['quote_id']}" : ''));
        Ui::forgetBadges();
        return back()->with('status', "{$label} 처리했어요.");
    }
}
