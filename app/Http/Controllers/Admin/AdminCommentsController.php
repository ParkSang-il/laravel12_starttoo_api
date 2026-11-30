<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\Moderation;
use App\Services\Starttoo\Reports;
use App\Services\Starttoo\Sanctions;
use App\Support\AdminUi as Ui;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * M-05 게시물 · 작품 → 「댓글」 탭(디자인 AdminContentsComments).
 * 작품 · 도안 · 게시물 · 무빙 · 커뮤니티 댓글을 한 표로 보고 숨김 · 복구 · 삭제(작성자에게 알림)한다.
 * - 숨김 · 삭제는 그 댓글의 미처리 신고를 함께 「처리 완료」(Reports::moderate → 신고자에게 결과 알림)
 * - 삭제 = 복구 가능한 숨김(moderation_removed_at), 되돌리기는 최고 관리자만. 작성자에게 「댓글이 삭제됐어요」 안내
 * - 회원이 직접 지운 댓글(deleted_at)은 목록에 넣지 않는다
 * 금칙어 칸 · 카드는 검색 · 태그 관리(M-18) 기능이 생기면 붙인다.
 */
class AdminCommentsController extends AdminBaseController
{
    private const FILTERS = ['신고됨', '숨김', '전체'];
    private const PLACES = ['전체', '커뮤니티', '작품 · 도안', '게시물', '무빙'];
    private const PLACE_STYLE = ['커뮤니티' => 'background: #E3EEFF; color: #1F4F99', '작품 · 도안' => 'background: #ECEAE5; color: #55524C',
        '게시물' => 'background: #E3F4E9; color: #1D6B3A', '무빙' => 'background: #FDE4DE; color: #A3301A'];
    private const STATE_KIND = ['노출' => 'green', '검토 중' => 'amber', '숨김' => 'gray', '삭제됨' => 'gray'];
    /** 같은 작성자 댓글이 이만큼 숨김되면 회원 관리에서 경고 대상으로 표시 */
    public const WARN_HIDDEN = 3;

    private function operator(Request $request): string
    {
        $a = $this->admin($request);
        return mb_substr(preg_replace('/[^\p{L}\p{N}_.@-]+/u', '_', 'admin' . $a->id . '_' . $a->name), 0, 100);
    }

    private static function small(string $colors): string
    {
        return 'align-self: flex-start; display: inline-flex; align-items: center; height: 20px; padding: 0 7px; border-radius: 6px; font-size: 11px; font-weight: 700; ' . $colors;
    }

    /** 작성자가 쓴 댓글 중 운영자가 숨긴(삭제 포함) 수: [회원 번호 => 수] */
    public static function hiddenCounts(array $userIds): array
    {
        if (!$userIds) return [];
        $db = app(\App\Services\ProjectDatabase::class)->database();
        $out = [];
        foreach (['starttoo_artwork_comments', 'starttoo_post_comments', 'starttoo_community_comments'] as $table) {
            $rows = $db->table($table)->whereIn('user_id', $userIds)->where('moderation_hidden', true)
                ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->pluck('n', 'user_id');
            foreach ($rows as $uid => $n) $out[(int) $uid] = ($out[(int) $uid] ?? 0) + (int) $n;
        }
        return $out;
    }

    /** 세 댓글 표를 같은 열로 맞춘 조회(UNION) */
    private function union(string $place, string $term, ?array $target, ?int $author)
    {
        $db = $this->db();
        $reports = fn (string $type, string $col, bool $pending) => "(select count(*) from starttoo_reports r where r.target_type = '{$type}' and r.target_id = CAST({$col} AS CHAR)"
            . ($pending ? " and r.status = 'pending'" : '') . ')';
        $video = fn (string $type, string $col) => "exists(select 1 from starttoo_videos vd where vd.published_type = '{$type}' and vd.published_id = {$col} and vd.status = 'published')";
        $parts = [];
        if (in_array($place, ['전체', '작품 · 도안', '무빙'], true)) {
            $q = $db->table('starttoo_artwork_comments as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
                ->join('starttoo_artworks as a', 'a.id', '=', 'c.artwork_id')->leftJoin('starttoo_users as o', 'o.id', '=', 'a.user_id')
                ->selectRaw("'comment' as ctype, c.id as cid, c.content, c.mentions, c.parent_id, c.user_id as author_id, u.nickname as author, u.status as author_status, u.created_at as joined_at,"
                    . " c.created_at, c.moderation_hidden as hidden, c.moderation_removed_at as removed_at, CAST(a.id AS CHAR(36)) as post_id, a.title as post_title, o.nickname as post_owner,"
                    . " {$video('artwork', 'a.id')} as has_video, {$reports('comment', 'c.id', false)} as reports, {$reports('comment', 'c.id', true)} as pending");
            if ($place === '작품 · 도안') $q->whereRaw("not {$video('artwork', 'a.id')}");
            if ($place === '무빙') $q->whereRaw($video('artwork', 'a.id'));
            $parts['comment'] = $q;
        }
        if (in_array($place, ['전체', '게시물', '무빙'], true)) {
            $q = $db->table('starttoo_post_comments as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
                ->join('starttoo_posts as p', 'p.id', '=', 'c.post_id')->leftJoin('starttoo_users as o', 'o.id', '=', 'p.user_id')
                ->selectRaw("'post_comment' as ctype, c.id as cid, c.content, c.mentions, c.parent_id, c.user_id as author_id, u.nickname as author, u.status as author_status, u.created_at as joined_at,"
                    . " c.created_at, c.moderation_hidden as hidden, c.moderation_removed_at as removed_at, CAST(p.id AS CHAR(36)) as post_id, SUBSTRING(p.content, 1, 60) as post_title, o.nickname as post_owner,"
                    . " {$video('post', 'p.id')} as has_video, {$reports('post_comment', 'c.id', false)} as reports, {$reports('post_comment', 'c.id', true)} as pending");
            if ($place === '게시물') $q->whereRaw("not {$video('post', 'p.id')}");
            if ($place === '무빙') $q->whereRaw($video('post', 'p.id'));
            $parts['post_comment'] = $q;
        }
        if (in_array($place, ['전체', '커뮤니티'], true)) {
            $q = $db->table('starttoo_community_comments as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
                ->join('starttoo_community_posts as p', 'p.id', '=', 'c.post_id')->leftJoin('starttoo_users as o', 'o.id', '=', 'p.user_id')
                ->selectRaw("'community_comment' as ctype, c.id as cid, c.content, NULL as mentions, c.parent_id, c.user_id as author_id, u.nickname as author, u.status as author_status, u.created_at as joined_at,"
                    . " c.created_at, c.moderation_hidden as hidden, c.moderation_removed_at as removed_at, CAST(p.id AS CHAR(36)) as post_id, p.title as post_title, o.nickname as post_owner,"
                    . " 0 as has_video, {$reports('community_comment', 'c.id', false)} as reports, {$reports('community_comment', 'c.id', true)} as pending");
            $parts['community_comment'] = $q;
        }
        if ($target) $parts = array_intersect_key($parts, [$target[0] => true]);
        if (!$parts) return null;

        $like = $term !== '' ? '%' . addcslashes(mb_substr(ltrim($term, '@'), 0, 40), '%_\\') . '%' : null;
        $id = ltrim($term, '#');
        foreach ($parts as $type => $q) {
            // 회원이 직접 지운 댓글은 빼고 본다
            if ($type !== 'community_comment') $q->whereNull('c.deleted_at');
            if ($target) $q->where('c.id', (int) $target[1]);
            if ($author) $q->where('c.user_id', $author);
            if ($like) {
                $q->where(function ($w) use ($like, $type, $id, $term) {
                    $w->where('c.content', 'like', $like)->orWhere('u.nickname', 'like', $like);
                    if ($type !== 'community_comment') $w->orWhere('c.mentions', 'like', $like);
                    if (str_starts_with($term, '#') && ctype_digit($id)) $w->orWhere('c.id', (int) $id);
                });
            }
        }
        $list = array_values($parts);
        $union = array_shift($list);
        foreach ($list as $q) $union->unionAll($q);
        return $this->db()->query()->fromSub($union, 'x');
    }

    public function index(Request $request): View
    {
        $f = in_array($request->query('f'), self::FILTERS, true) ? $request->query('f') : '신고됨';
        $place = in_array($request->query('place'), self::PLACES, true) ? $request->query('place') : '전체';
        $term = trim((string) $request->query('q', ''));
        $page = $this->page($request);
        $moderation = app(Moderation::class);
        $target = $moderation->parseKey((string) $request->query('target', ''));
        if ($target && !in_array($target[0], Moderation::COMMENT_TYPES, true)) $target = null;
        // 신고 화면 · 회원 관리에서 특정 댓글 · 회원으로 오면 상태 필터 없이 다 보여 준다
        if (($target || $request->query('author')) && !$request->has('f')) $f = '전체';
        $author = ctype_digit((string) $request->query('author', '')) ? (int) $request->query('author') : null;

        $base = $this->union($place, $term, $target, $author);
        $rows = collect();
        $total = 0;
        if ($base) {
            match ($f) {
                '신고됨' => $base->where('x.pending', '>', 0),
                '숨김' => $base->where('x.hidden', 1),
                default => null,
            };
            $total = (clone $base)->count();
            $rows = $base->orderByDesc('x.created_at')->orderByDesc('x.cid')
                ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();
        }

        // 신고 사유(미처리) · 앞 댓글(답글이면) · 작성자 숨김 누적
        $reasons = [];
        $parents = [];
        $db = $this->db();
        foreach (Moderation::COMMENT_TYPES as $type) {
            $ids = $rows->where('ctype', $type)->pluck('cid')->map(fn ($v) => (string) $v)->all();
            if ($ids) {
                foreach ($db->table('starttoo_reports')->where('target_type', $type)->whereIn('target_id', $ids)->where('status', 'pending')
                    ->select('target_id', 'reason')->distinct()->get() as $r) {
                    $reasons["{$type}:{$r->target_id}"][] = AdminModerationController::REASON_LABEL[$r->reason] ?? $r->reason;
                }
            }
            $parentIds = $rows->where('ctype', $type)->pluck('parent_id')->filter()->unique()->all();
            if ($parentIds) {
                foreach ($db->table(Moderation::TYPES[$type]['table'] . ' as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
                    ->whereIn('c.id', $parentIds)->get(['c.id', 'c.content', 'c.moderation_hidden', 'u.nickname', 'u.status']) as $p) {
                    $parents["{$type}:{$p->id}"] = $p;
                }
            }
        }
        $hiddenBy = self::hiddenCounts($rows->pluck('author_id')->map(fn ($v) => (int) $v)->unique()->values()->all());

        $canHide = $this->can($request, 'content.hide');
        $canDelete = $this->can($request, 'content.delete');
        $canRestore = $this->can($request, 'content.restore');
        $items = $rows->map(function ($r) use ($reasons, $parents, $hiddenBy, $canHide, $canDelete, $canRestore) {
            $key = "{$r->ctype}:{$r->cid}";
            $removed = $r->removed_at !== null;
            $state = match (true) {
                $removed => '삭제됨',
                (bool) $r->hidden => '숨김',
                (int) $r->pending > 0 => '검토 중',
                default => '노출',
            };
            $place = $r->ctype === 'community_comment' ? '커뮤니티' : ($r->has_video ? '무빙' : ($r->ctype === 'comment' ? '작품 · 도안' : '게시물'));
            $text = trim(preg_replace('/\s+/u', ' ', (string) $r->content)) ?: '(내용 없음)';
            // 멘션: 본문 앞에 이미 「@닉네임」이 없을 때만 앞에 붙여 보여 준다
            $mention = (json_decode((string) $r->mentions, true) ?: [])[0]['nickname'] ?? null;
            if ($mention !== null && str_starts_with($text, '@' . $mention)) $mention = null;
            $withdrawn = $r->author_status === 'withdrawn';
            $hiddenN = $hiddenBy[(int) $r->author_id] ?? 0;
            $joined = $r->joined_at ? Carbon::parse($r->joined_at) : null;
            $age = !$joined ? null : (($d = (int) $joined->diffInDays(now())) < 30 ? "가입 {$d}일" : ($d < 365 ? '가입 ' . intdiv($d, 30) . '개월' : '가입 ' . intdiv($d, 365) . '년'));
            $owner = $r->post_owner ?? '-';
            $postTitle = trim(preg_replace('/\s+/u', ' ', (string) $r->post_title)) ?: '(내용 없음)';
            $ctx = [['who' => $owner, 'text' => mb_strimwidth($postTitle, 0, 80, '…'), 'style' => '']];
            if ($r->parent_id && ($p = $parents["{$r->ctype}:{$r->parent_id}"] ?? null)) {
                $ctx[] = ['who' => $p->status === 'withdrawn' ? '탈퇴한 회원' : ($p->nickname ?? '-'),
                    'text' => $p->moderation_hidden ? '(숨김 처리된 댓글)' : mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string) $p->content)) ?: '(내용 없음)', 0, 120, '…'),
                    'style' => 'padding-left: 12px; border-left: 2px solid #D9D4CB'];
            }
            $reportN = (int) $r->reports;
            return [
                'key' => $key,
                'text' => mb_strimwidth($text, 0, 300, '…'),
                'mention' => $mention,
                'textStyle' => $r->hidden ? 'color: #77736B; text-decoration: line-through' : '',
                'flags' => array_map(fn ($x) => ['label' => '신고 · ' . $x, 'style' => self::small('background: #FDE4DE; color: #A3301A')], array_values(array_unique($reasons[$key] ?? []))),
                'ctx' => $ctx,
                'ctxLabel' => '앞뒤 대화 보기 (' . count($ctx) . ')',
                'author' => $withdrawn ? '(탈퇴 회원)' : ($r->author ?? '-'),
                'authorHref' => Ui::memberUrl($r->author_id),
                'authorSub' => implode(' · ', array_filter([$age, $hiddenN > 0 ? "숨김 {$hiddenN}회" : '제재 없음'])),
                'authorSubStyle' => $hiddenN >= self::WARN_HIDDEN ? 'font-size: 12px; color: #A3301A; font-weight: 700' : 'font-size: 12px; color: #77736B',
                'place' => $place, 'placeStyle' => self::small(self::PLACE_STYLE[$place]),
                'post' => mb_strimwidth($postTitle, 0, 40, '…') . ' · ' . $owner,
                'postHref' => in_array($r->ctype, ['comment', 'post_comment'], true)
                    ? Ui::contentUrl($r->ctype === 'comment' ? 'artwork' : 'post', $r->post_id) : Ui::contentUrl('community', $r->post_id),
                'reports' => $reportN ? number_format($reportN) . '건' : '—',
                'reportsHref' => $reportN ? route('admin.reports', ['tab' => '전체', 'target' => $key]) : null,
                'repColor' => $reportN >= 3 ? '#A3301A' : '#141413',
                'state' => $state, 'pill' => Ui::pill(self::STATE_KIND[$state]),
                'date' => Ui::date($r->created_at, 'm.d'),
                'aria' => ($r->author ?? '회원') . ' 댓글 선택',
                // 줄마다 처리: 숨김 ↔ 복구, 삭제
                'flip' => $r->hidden ? (($removed && !$canRestore) || !$canHide ? null : ['action' => 'show', 'label' => '복구'])
                    : ($canHide ? ['action' => 'hide', 'label' => '숨김'] : null),
                'canDelete' => $canDelete && !$removed,
                'delAria' => ($r->author ?? '회원') . ' 댓글 삭제',
            ];
        })->all();

        // 카드 숫자(위치 · 검색과 무관한 전체 기준)
        $counts = Cache::remember('starttoo:admin:comment-stats', 60, function () use ($db) {
            $pending = 0; $hidden = 0; $all = 0; $week = 0;
            foreach (Moderation::COMMENT_TYPES as $type) {
                $table = Moderation::TYPES[$type]['table'];
                $live = $db->table($table);
                if ($type !== 'community_comment') $live->whereNull('deleted_at');
                $pending += $db->table('starttoo_reports')->where('target_type', $type)->where('status', 'pending')->distinct()->count('target_id');
                $hidden += (clone $live)->where('moderation_hidden', true)->count();
                $all += (clone $live)->count();
                $week += (clone $live)->where('created_at', '>=', now()->subDays(7))->count();
            }
            return compact('pending', 'hidden', 'all', 'week');
        });
        $stats = array_map(fn ($s) => [
            'label' => $s[1], 'n' => number_format($s[2]), 'sub' => $s[3], 'color' => $s[4],
            'href' => Ui::url(['f' => $s[0], 'page' => null, 'target' => null]),
            'style' => 'text-align: left; padding: 14px 16px; border-radius: 14px; display: flex; flex-direction: column; gap: 4px; text-decoration: none; '
                . ($f === $s[0] ? 'background: #FFFFFF; border: 2px solid #141413' : 'background: #FFFFFF; border: 1px solid #E4E0D8; margin: 1px'),
        ], [
            ['신고됨', '신고됨', $counts['pending'], '처리 필요', '#A3301A'],
            ['숨김', '숨김', $counts['hidden'], '숨김 · 삭제됨', '#55524C'],
            ['전체', '전체 댓글', $counts['all'], '최근 7일 댓글 ' . number_format($counts['week']), '#141413'],
        ]);
        $places = array_map(fn ($p) => [
            'label' => $p, 'href' => Ui::url(['place' => $p === '전체' ? null : $p, 'page' => null]),
            'style' => 'height: 34px; padding: 0 12px; border-radius: 17px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; '
                . ($p === $place ? 'background: #141413; color: #FFFFFF; border: 1px solid #141413' : 'background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8'),
        ], self::PLACES);

        return view('admin.comments', [
            'contentTabs' => array_map(fn ($t) => ['label' => $t, 'href' => route('admin.contents', $t === '전체' ? [] : ['tab' => $t])],
                ['전체', '작품', '도안', '피팅 도안', '무빙', '게시물', '리뷰', '커뮤니티']),
            'badge' => $counts['pending'],
            'stats' => $stats, 'places' => $places, 'items' => $items, 'q' => $term,
            'target' => $target ? implode(':', $target) : null, 'author' => $author,
            'can' => ['hide' => $canHide, 'delete' => $canDelete, 'any' => $canHide || $canDelete],
            'pages' => Ui::pages($page, false, (int) ceil($total / self::PER_PAGE)),
            'totalLabel' => '총 ' . number_format($total) . '개',
            'bulkAction' => route('admin.contents.comments.bulk'),
        ]);
    }

    public function bulk(Request $request): RedirectResponse
    {
        // 줄 버튼(row = "hide|comment:12")은 체크한 것과 상관없이 그 한 줄만 처리한다
        $row = (string) $request->input('row', '');
        if ($row !== '') {
            [$action, $key] = array_pad(explode('|', $row, 2), 2, '');
            $request->merge(['action' => $action, 'ids' => [$key]]);
        }
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['string', 'max:40'],
            'action' => ['required', 'in:hide,show,delete'],
        ], ['ids.required' => '처리할 댓글을 선택해주세요.']);
        $this->need($request, $data['action'] === 'delete' ? 'content.delete' : 'content.hide');

        $moderation = app(Moderation::class);
        $canRestore = $this->can($request, 'content.restore');
        $operator = $this->operator($request);
        $adminId = (int) $this->admin($request)->id;
        $db = $this->db();
        $changed = [];
        $resolved = 0;
        $removedBy = [];
        foreach (array_unique($data['ids']) as $key) {
            $parsed = $moderation->parseKey($key);
            if (!$parsed || !in_array($parsed[0], Moderation::COMMENT_TYPES, true)) continue;
            [$type, $id] = $parsed;
            try {
                $done = $moderation->apply($type, $id, $data['action'], $operator, $canRestore);
                // 숨김 · 삭제: 이 댓글의 미처리 신고를 함께 「처리 완료」(신고한 회원마다 결과 알림).
                // 신고 누적 자동 숨김으로 이미 가려진 댓글도 여기서 신고가 정리된다.
                $closed = 0;
                $alive = $db->table(Moderation::TYPES[$type]['table'])->where('id', $id)
                    ->when($type !== 'community_comment', fn ($w) => $w->whereNull('deleted_at'))->exists();
                if ($data['action'] !== 'show' && $alive) {
                    $reportIds = $db->table('starttoo_reports')->where('target_type', $type)->where('target_id', (string) $id)
                        ->where('status', 'pending')->orderBy('id')->pluck('id');
                    foreach ($reportIds as $rid) {
                        app(Reports::class)->moderate((int) $rid, 'hide', $operator, '운영 콘솔 · 댓글 ' . ($data['action'] === 'delete' ? '삭제' : '숨김'));
                        $closed++;
                    }
                }
                $resolved += $closed;
                if (!$done && $closed === 0) continue;
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $changed[] = $key;
            if ($data['action'] === 'delete' && $done) {
                $uid = (int) $db->table(Moderation::TYPES[$type]['table'])->where('id', $id)->value('user_id');
                if ($uid) $removedBy[$uid][] = $key;
            }
        }
        // 삭제한 댓글의 작성자에게 안내(같은 회원은 한 번)
        foreach ($removedBy as $uid => $keys) {
            app(Sanctions::class)->noticeRemoval($uid, '운영 콘솔 · 댓글 삭제 ' . implode(', ', $keys), $adminId);
        }

        $what = ['hide' => '댓글 숨김', 'show' => '댓글 복구', 'delete' => '댓글 삭제'][$data['action']];
        if ($changed) {
            Cache::forget('starttoo:admin:dashboard');
            Cache::forget('starttoo:admin:comment-stats');
            Ui::forgetBadges();
            $this->audit($request, '콘텐츠', $what, mb_strimwidth(implode(', ', $changed), 0, 200, '…'),
                ['ids' => $changed, 'reports_resolved' => $resolved, 'notified' => array_keys($removedBy)]);
        }
        $skipped = count(array_unique($data['ids'])) - count($changed);
        $msg = count($changed) . "개 · {$what} 처리했어요";
        if ($resolved > 0) $msg .= " (미처리 신고 {$resolved}건 처리 완료)";
        if ($removedBy) $msg .= ' · 작성자 ' . count($removedBy) . '명에게 알렸어요';
        if ($skipped > 0) {
            $msg .= " · 바뀌지 않은 {$skipped}개" . ($data['action'] === 'show' && !$canRestore ? '(삭제된 댓글은 최고 관리자만 복구할 수 있어요)' : '');
        }
        return back()->with('status', $msg);
    }
}
