<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\MediaUrls;
use App\Services\Starttoo\Moderation;
use App\Services\Starttoo\UsedChats;
use App\Services\Starttoo\UsedOperations;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 운영 콘솔 「중고거래」(기획안 「추가 운영 관리 포인트」, 2026-12-08 결정).
 * - 검토 필요: 금지 품목 감지 단어 · 중복 글(자동 숨김 아님) → 문제없음 · 숨김
 * - 사기 의심: 판매자별 신호(30일 사기 신고 · 신규 작가 고가 글 · 선입금 · 계좌 문구)
 * - 거래 채팅: 모든 거래 채팅방. 열람 사유를 고르면 30분 동안 대화를 볼 수 있고, 열람마다 감사 로그 · 계좌 · 전화번호는 가린다
 * - 감지 단어: 금지 품목 감지 단어 더하기 · 빼기
 * - 판매 글: 전체 판매 글 카드 목록 · 숨김 · 다시 노출 · 삭제(게시물 · 작품에서 옮겨 옴)
 * 신고(글 · 거래 채팅, 금지 품목 · 사기 포함)는 신고함에서 처리하고 여기서는 「신고 N건 → 신고함」으로 잇는다(2026-12-16).
 * 이용 정지는 회원 상세 또는 신고함 「제재」에서 한다.
 */
class AdminUsedController extends AdminBaseController
{
    // 판매 글: 게시물 · 작품의 「중고거래」 탭을 옮겨 왔다(2026-12-08)
    private const TABS = ['판매 글', '검토 필요', '사기 의심', '거래 채팅', '감지 단어'];
    private const ITEM_STATES = ['전체', '판매 중', '예약 중', '거래 완료', '숨김', '삭제됨'];
    private const ITEM_SORTS = ['최신 등록순', '신고 많은순'];
    private const ITEM_PAGE = 24;
    private const CHAT_REASONS = ['신고 처리', '분쟁 조정', '사기 의심 확인'];
    private const CHAT_OPEN_MINUTES = 30;
    private const CATEGORY = ['machine' => '머신', 'power' => '파워', 'grip' => '그립·튜브', 'furniture' => '가구·조명', 'drawing' => '드로잉 도구', 'etc' => '기타'];
    private const STATUS = ['selling' => '판매 중', 'reserved' => '예약 중', 'sold' => '거래 완료'];

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : '판매 글';
        $badges = Ui::navBadges();
        $tabs = Ui::tabs(self::TABS, $tab, 'tab', ['sel', 'page', 'q', 'state', 'sort', 'author', 'reason']);
        $data = match ($tab) {
            '판매 글' => $this->items($request),
            '사기 의심' => ['signals' => $this->signals()],
            '거래 채팅' => $this->chats($request),
            '감지 단어' => ['words' => $this->db()->table('starttoo_used_watch_words')->orderBy('word')->get(['id', 'word', 'created_at'])
                ->map(fn ($w) => ['id' => $w->id, 'word' => $w->word, 'at' => Ui::date($w->created_at, 'Y.m.d'),
                    'deleteAction' => route('admin.used.words.delete', $w->id)])->all()],
            default => ['review' => $this->review()],
        };
        return view('admin.used', $data + [
            'tab' => $tab, 'tabs' => $tabs, 'pending' => (int) ($badges['used'] ?? 0),
            'canReview' => $this->can($request, 'used.review'), 'canChat' => $this->can($request, 'used.chat'),
            'canBan' => $this->can($request, 'used.ban'),
            'wordAction' => route('admin.used.words.add'),
        ]);
    }

    /**
     * 판매 글 목록(카드): 거래 상태 · 노출 상태 · 정렬 · 검색(제목 · 판매자 · 글 번호) · 회원 필터.
     * 숨김 · 다시 노출 · 삭제는 게시물 · 작품과 같은 일괄 처리(contents.bulk, 키 used:번호)
     */
    private function items(Request $request): array
    {
        $state = in_array($request->query('state'), self::ITEM_STATES, true) ? (string) $request->query('state') : '전체';
        $sort = in_array($request->query('sort'), self::ITEM_SORTS, true) ? (string) $request->query('sort') : '최신 등록순';
        $term = trim((string) $request->query('q', ''));
        $author = ctype_digit((string) $request->query('author', '')) ? (int) $request->query('author') : null;
        $page = $this->page($request);
        $q = $this->db()->table('starttoo_used_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.user_id')
            ->selectRaw("i.*, u.nickname,"
                . " (select count(*) from starttoo_reports r where r.target_type = 'used' and r.target_id = i.id) as reports,"
                . " (select count(*) from starttoo_reports r where r.target_type = 'used' and r.target_id = i.id and r.status = 'pending') as pending,"
                . " (select min(r.id) from starttoo_reports r where r.target_type = 'used' and r.target_id = i.id and r.status = 'pending') as first_pending");
        if ($author) $q->where('i.user_id', $author);
        if ($term !== '') {
            $like = '%' . addcslashes(mb_substr($term, 0, 40), '%_\\') . '%';
            $id = ltrim($term, '#');
            $q->where(function ($w) use ($like, $id) {
                $w->where('i.title', 'like', $like)->orWhere('u.nickname', 'like', $like);
                if (ctype_digit($id)) $w->orWhere('i.id', (int) $id);
            });
        }
        match ($state) {
            '판매 중' => $q->where('i.status', 'selling')->where('i.moderation_hidden', false),
            '예약 중' => $q->where('i.status', 'reserved')->where('i.moderation_hidden', false),
            '거래 완료' => $q->where('i.status', 'sold')->where('i.moderation_hidden', false),
            '숨김' => $q->where('i.moderation_hidden', true)->whereNull('i.moderation_removed_at'),
            '삭제됨' => $q->whereNotNull('i.moderation_removed_at'),
            default => null,
        };
        $total = (clone $q)->count();
        $sort === '신고 많은순' ? $q->orderByDesc('reports')->orderByDesc('i.id') : $q->orderByDesc('i.id');
        $rows = $q->offset(($page - 1) * self::ITEM_PAGE)->limit(self::ITEM_PAGE)->get();

        $urls = app(MediaUrls::class);
        $tones = ['#D9D4CB', '#CFCAC1', '#E4E0D8', '#C9C4BA'];
        $kinds = ['노출' => 'green', '검토 중' => 'amber', '숨김' => 'gray', '삭제됨' => 'gray', '판매자 숨김' => 'gray', '정지로 숨김' => 'gray'];
        $items = [];
        foreach ($rows->values() as $n => $i) {
            $label = match (true) {
                $i->moderation_removed_at !== null => '삭제됨',
                (bool) $i->moderation_hidden => '숨김',
                (int) $i->pending > 0 => '검토 중',
                (bool) ($i->ban_hidden ?? false) => '정지로 숨김',
                (bool) $i->owner_hidden => '판매자 숨김',
                default => '노출',
            };
            $title = trim(preg_replace('/\s+/u', ' ', (string) $i->title)) ?: '(제목 없음)';
            $items[] = [
                'id' => "used:{$i->id}", 'code' => '#' . $i->id,
                'kind' => '중고거래 · ' . (self::CATEGORY[$i->item_category] ?? $i->item_category),
                'title' => mb_strimwidth($title, 0, 80, '…'), 'href' => Ui::contentUrl('used', $i->id),
                'author' => $i->nickname ?? '-', 'authorHref' => Ui::memberUrl($i->user_id), 'date' => Ui::date($i->created_at, 'm.d'),
                'state' => $label, 'pill' => Ui::pill($kinds[$label] ?? 'gray'),
                'meta' => ((int) $i->price === 0 ? '나눔' : number_format((int) $i->price) . '원') . ' · ' . (self::STATUS[$i->status] ?? $i->status)
                    . ' · 채팅 ' . number_format((int) $i->chat_count) . ' · 관심 ' . number_format((int) $i->like_count),
                'reports' => number_format((int) $i->reports),
                // 미처리 신고는 신고함에서 처리: 「신고 N건 → 신고함」(첫 미처리 신고를 연다), 처리된 신고만 있으면 그 글의 신고 기록
                'report' => (int) $i->pending > 0 ? ['label' => '신고 ' . (int) $i->pending . '건 → 신고함', 'href' => route('admin.reports', ['tg' => '중고거래', 'sel' => (int) $i->first_pending])] : null,
                'reportsHref' => (int) $i->reports > 0 ? route('admin.reports', ['st' => '전체', 'target' => "used:{$i->id}"]) : null,
                'aria' => mb_strimwidth($title, 0, 40, '…') . ' 선택',
                'image' => $urls->url((json_decode((string) $i->images, true) ?: [])[0] ?? null, 600),
                'thumb' => 'position: relative; aspect-ratio: 4 / 3; overflow: hidden; background: ' . $tones[$n % 4],
            ];
        }
        $cycle = fn (array $list, string $cur) => $list[(array_search($cur, $list, true) + 1) % count($list)];
        return [
            'items' => $items, 'q' => $term, 'author' => $author,
            'stateLabel' => '상태: ' . $state,
            'stateHref' => Ui::url(['state' => ($s = $cycle(self::ITEM_STATES, $state)) === '전체' ? null : $s, 'page' => null]),
            'sortLabel' => $sort,
            'sortHref' => Ui::url(['sort' => ($s = $cycle(self::ITEM_SORTS, $sort)) === '최신 등록순' ? null : $s, 'page' => null]),
            'authorClearHref' => Ui::url(['author' => null, 'page' => null]),
            'pages' => Ui::pages($page, false, (int) ceil($total / self::ITEM_PAGE)),
            'totalLabel' => '총 ' . number_format($total) . '개',
            'bulkAction' => route('admin.contents.bulk'),
            'canHide' => $this->can($request, 'content.hide'), 'canDelete' => $this->can($request, 'content.delete'),
        ];
    }

    /** 검토 필요 글(감지 단어 · 중복). 숨겨진 글은 빼고 최근 순 100개 */
    private function review(): array
    {
        $urls = app(MediaUrls::class);
        return $this->db()->table('starttoo_used_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.user_id')
            ->whereIn('i.review_flag', ['banned_word', 'duplicate'])->where('i.moderation_hidden', false)
            ->orderByDesc('i.id')->limit(100)
            ->get(['i.id', 'i.title', 'i.content', 'i.images', 'i.price', 'i.status', 'i.item_category', 'i.review_flag', 'i.review_note', 'i.created_at', 'i.user_id', 'u.nickname'])
            ->map(fn ($i) => [
                'id' => $i->id, 'title' => $i->title, 'excerpt' => mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $i->content), 0, 140, '…'),
                'image' => $urls->url((json_decode((string) $i->images, true) ?: [])[0] ?? null, 300),
                'meta' => (self::CATEGORY[$i->item_category] ?? $i->item_category) . ' · ' . ((int) $i->price === 0 ? '나눔' : number_format((int) $i->price) . '원')
                    . ' · ' . (self::STATUS[$i->status] ?? $i->status) . ' · ' . Ui::date($i->created_at, 'm.d H:i'),
                'flag' => $i->review_flag === 'banned_word' ? '금지 품목 단어' : '중복 글', 'note' => (string) $i->review_note,
                'pill' => Ui::pill($i->review_flag === 'banned_word' ? 'red' : 'amber'),
                'seller' => $i->nickname ?? '-', 'sellerHref' => Ui::memberUrl($i->user_id),
                'contentHref' => Ui::contentUrl('used', $i->id),
                'action' => route('admin.used.review', $i->id),
            ])->all();
    }

    private function signals(): array
    {
        return array_map(fn ($s) => $s + [
            'href' => Ui::memberUrl($s['user_id']) . '#used-ban',
            'itemsHref' => route('admin.used', ['author' => $s['user_id']]),
            'reportsHref' => Ui::memberReportsUrl($s['user_id']),
            'chatsHref' => route('admin.used', ['tab' => '거래 채팅', 'q' => Ui::ref('U', $s['user_id'])]),
        ], app(UsedOperations::class)->fraudSignals());
    }

    /** 모든 거래 채팅(최근 메시지 순). q = 닉네임 · 「회원 #번호」(옛 표기 U-번호도) · 「#글번호」 */
    private function chats(Request $request): array
    {
        $db = $this->db();
        $term = trim((string) $request->query('q', ''));
        $q = $db->table('starttoo_used_rooms as r')->join('starttoo_used_items as i', 'i.id', '=', 'r.item_id')
            ->leftJoin('starttoo_users as s', 's.id', '=', 'r.seller_id')->leftJoin('starttoo_users as b', 'b.id', '=', 'r.buyer_id');
        if ($term !== '') {
            // 「회원」 · 「U」로 시작할 때만 회원 번호(「#12」 · 「12」만 쓰면 지금처럼 글 번호)
            $userId = preg_match('/^(?:U|회원)/iu', $term) ? Ui::parseId($term, 'U') : null;
            if ($userId !== null) $q->where(fn ($w) => $w->where('r.seller_id', $userId)->orWhere('r.buyer_id', $userId));
            elseif (preg_match('/^#?(\d+)$/', $term, $m)) $q->where('r.item_id', (int) $m[1]);
            else {
                $like = '%' . addcslashes(mb_substr($term, 0, 40), '%_\\') . '%';
                $q->where(fn ($w) => $w->where('s.nickname', 'like', $like)->orWhere('b.nickname', 'like', $like)->orWhere('i.title', 'like', $like));
            }
        }
        $page = $this->page($request);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('r.last_message_at')->orderByDesc('r.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)
            ->get(['r.id', 'r.item_id', 'r.seller_id', 'r.buyer_id', 'r.last_message_at', 'i.title', 'i.status', 's.nickname as seller', 'b.nickname as buyer']);
        // 신고된 방(그 방 메시지 신고): 미처리 건수 · 첫 미처리 신고 → 「신고 N건 → 신고함」(쿼리 1번 · 처리는 신고함에서)
        $reported = $rows->isEmpty() ? collect() : $db->table('starttoo_reports as rp')->join('starttoo_used_messages as m', 'm.id', '=', 'rp.target_id')
            ->where('rp.target_type', 'used_message')->where('rp.status', 'pending')->whereIn('m.room_id', $rows->pluck('id')->all())
            ->groupBy('m.room_id')->selectRaw('m.room_id as room_no, count(*) as n, min(rp.id) as first_id')->get()->keyBy('room_no');
        $selId = (int) $request->query('sel', 0);
        if (!$selId || !$db->table('starttoo_used_rooms')->where('id', $selId)->exists()) $selId = (int) ($rows->first()->id ?? 0);
        $list = $rows->map(fn ($r) => [
            'id' => Ui::ref('T', $r->id), 'title' => mb_strimwidth((string) $r->title, 0, 40, '…'), 'itemHref' => Ui::contentUrl('used', $r->item_id),
            'seller' => $r->seller ?? '-', 'buyer' => $r->buyer ?? '-', 'sellerHref' => Ui::memberUrl($r->seller_id), 'buyerHref' => Ui::memberUrl($r->buyer_id),
            'status' => self::STATUS[$r->status] ?? $r->status, 'last' => Ui::date($r->last_message_at, 'm.d H:i'),
            'report' => ($rep = $reported->get($r->id)) ? ['label' => '신고 ' . (int) $rep->n . '건 → 신고함', 'href' => route('admin.reports', ['tg' => '중고거래', 'sel' => (int) $rep->first_id])] : null,
            'rowStyle' => Ui::rowBg((int) $r->id === $selId), 'href' => Ui::url(['sel' => $r->id]),
        ])->all();

        $sel = null;
        $msgs = [];
        $grant = $request->session()->get('admin_used_chat_open.' . $selId);
        $opened = $grant && time() - (int) $grant['at'] <= self::CHAT_OPEN_MINUTES * 60;
        if ($selId && ($room = $db->table('starttoo_used_rooms as r')->join('starttoo_used_items as i', 'i.id', '=', 'r.item_id')
                ->leftJoin('starttoo_users as s', 's.id', '=', 'r.seller_id')->leftJoin('starttoo_users as b', 'b.id', '=', 'r.buyer_id')
                ->where('r.id', $selId)->first(['r.*', 'i.title', 's.nickname as seller', 'b.nickname as buyer']))) {
            $counts = $db->table('starttoo_used_messages')->where('room_id', $selId)->groupBy('kind')->selectRaw('kind, COUNT(*) as n')->pluck('n', 'kind');
            $sel = [
                'id' => Ui::ref('T', $selId), 'title' => (string) $room->title, 'seller' => $room->seller ?? '-', 'buyer' => $room->buyer ?? '-',
                'msgs' => number_format((int) $counts->sum()), 'files' => number_format((int) ($counts['image'] ?? 0)),
                'openAction' => route('admin.used.chats.open', $selId),
                'grantText' => $opened ? '열람 사유: ' . $grant['reason'] . ' · ' . date('m.d H:i', (int) $grant['at']) . ' · ' . $this->admin($request)->name
                    . ' · ' . self::CHAT_OPEN_MINUTES . '분 동안 · 계좌 · 전화번호는 가려져요' : null,
            ];
            if ($opened) {
                $reportedIds = $db->table('starttoo_reports as rp')->join('starttoo_used_messages as m', 'm.id', '=', 'rp.target_id')
                    ->where('rp.target_type', 'used_message')->where('m.room_id', $selId)->pluck('m.id')->map(fn ($v) => (int) $v)->all();
                $bubble = fn ($bg, $c) => "max-width: 82%; padding: 10px 12px; border-radius: 14px; font-size: 13px; line-height: 1.5; white-space: pre-line; overflow-wrap: anywhere; background: $bg; color: $c";
                foreach ($db->table('starttoo_used_messages')->where('room_id', $selId)->orderByDesc('id')->limit(500)->get()->reverse() as $m) {
                    $isSeller = (int) $m->sender_id === (int) $room->seller_id;
                    $text = match ($m->kind) { 'image' => '(사진 ' . count((json_decode((string) $m->payload, true) ?: [])['images'] ?? []) . '장)', default => (string) ($m->body ?? '') };
                    $text = UsedOperations::maskContacts($text);
                    if ($m->moderation_hidden) $text = '[운영자가 가림] ' . $text;
                    $flagged = in_array((int) $m->id, $reportedIds, true);
                    $prepay = $m->kind === 'text' && UsedOperations::mentionsPrepay((string) $m->body);
                    $msgs[] = [
                        'who' => $m->sender_id === null ? '안내' : (($isSeller ? '판매자 ' . ($room->seller ?? '') : '문의자 ' . ($room->buyer ?? ''))
                            . ($flagged ? ' · 신고된 메시지' : '') . ($prepay ? ' · 선입금 · 계좌 언급' : '')),
                        't' => Ui::date($m->created_at, 'm.d H:i'), 'text' => $text,
                        'wrap' => 'display: flex; flex-direction: column; gap: 4px; align-items: ' . ($m->sender_id === null ? 'center' : ($isSeller ? 'flex-end' : 'flex-start')),
                        'bubble' => $flagged ? $bubble('#FDE4DE', '#6E2111') : ($m->sender_id === null ? $bubble('#E3EEFF', '#1F4F99')
                            : ($isSeller ? $bubble('#141413', '#F2EFEA') : $bubble('#FFFFFF; border: 1px solid #E4E0D8', '#141413'))),
                    ];
                }
            }
        }
        return [
            'rooms' => $list, 'sel' => $sel, 'msgs' => $msgs, 'opened' => $opened, 'q' => $term,
            'reason' => in_array($request->query('reason'), self::CHAT_REASONS, true) ? (string) $request->query('reason') : self::CHAT_REASONS[0],
            'reasons' => Ui::chips(self::CHAT_REASONS, in_array($request->query('reason'), self::CHAT_REASONS, true) ? (string) $request->query('reason') : self::CHAT_REASONS[0], 'reason'),
            'pages' => Ui::pages($page, false, (int) ceil($total / self::PER_PAGE)),
            'totalLabel' => '거래 채팅 ' . number_format($total) . '개',
        ];
    }

    /** 검토 처리: ok = 문제없음(다시 걸리기 전까지 목록에서 빠짐) · hide = 운영자 숨김 */
    public function decide(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'used.review');
        $data = $request->validate(['decision' => ['required', 'in:ok,hide']]);
        $item = $this->db()->table('starttoo_used_items')->where('id', $id)->first(['id', 'title', 'user_id']);
        abort_unless($item, 404);
        if ($data['decision'] === 'hide') {
            $this->need($request, 'content.hide');
            $a = $this->admin($request);
            // 게시물 · 작품 일괄 처리와 같은 처리자 표기
            $operator = mb_substr(preg_replace('/[^\p{L}\p{N}_.@-]+/u', '_', 'admin' . $a->id . '_' . $a->name), 0, 100);
            app(Moderation::class)->apply('used', $id, 'hide', $operator, false);
        }
        $this->db()->table('starttoo_used_items')->where('id', $id)->update(['review_flag' => 'reviewed']);
        Ui::forgetBadges();
        $what = $data['decision'] === 'hide' ? '중고거래 검토 · 숨김' : '중고거래 검토 · 문제없음';
        $this->audit($request, '콘텐츠', $what, "중고거래 #{$id} · " . mb_strimwidth((string) $item->title, 0, 40, '…'));
        return back()->with('status', "#{$id} · " . ($data['decision'] === 'hide' ? '숨겼어요' : '문제없음으로 넘겼어요'));
    }

    /** 거래 채팅 열람: 사유를 고르면 30분 동안 그 방 대화를 볼 수 있다(감사 로그) */
    public function openChat(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'used.chat');
        $data = $request->validate(['reason' => ['required', 'in:' . implode(',', self::CHAT_REASONS)]]);
        abort_unless($this->db()->table('starttoo_used_rooms')->where('id', $id)->exists(), 404);
        $request->session()->put('admin_used_chat_open.' . $id, ['reason' => $data['reason'], 'at' => time()]);
        $this->audit($request, '접속', '거래 채팅 열람 · ' . $data['reason'], "T-{$id}");
        return back();
    }

    public function addWord(Request $request): RedirectResponse
    {
        $this->need($request, 'used.review');
        $data = $request->validate(['word' => ['required', 'string', 'min:1', 'max:30']], ['word.required' => '단어를 입력해주세요.']);
        $word = trim(preg_replace('/\s+/u', ' ', $data['word']));
        $this->db()->table('starttoo_used_watch_words')->insertOrIgnore(['word' => $word, 'admin_id' => (int) $this->admin($request)->id, 'created_at' => now()]);
        $this->audit($request, '콘텐츠', '중고거래 감지 단어 추가', $word);
        return back()->with('status', "「{$word}」을(를) 감지 단어에 넣었어요. 앞으로 올라오거나 고친 글부터 적용돼요.");
    }

    public function deleteWord(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'used.review');
        $word = $this->db()->table('starttoo_used_watch_words')->where('id', $id)->value('word');
        abort_unless($word !== null, 404);
        $this->db()->table('starttoo_used_watch_words')->where('id', $id)->delete();
        $this->audit($request, '콘텐츠', '중고거래 감지 단어 삭제', (string) $word);
        return back()->with('status', "「{$word}」을(를) 감지 단어에서 뺐어요");
    }
}
