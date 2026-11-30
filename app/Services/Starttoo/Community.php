<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 5 커뮤니티(5-04 피드 · 5-05 게시판 · 5-06 상세 · 5-07 글쓰기).
 * - 카테고리: question 질문 · review 후기 · free 자유. 후기 글만 작가를 태그할 수 있다.
 * - 제목 필수(60자), 본문 5000자, 사진 10장. 본인이 수정 · 삭제.
 * - 좋아요는 회원당 1표, 댓글은 한 단계(답글 없음), 본인 댓글 삭제.
 * - 운영자가 숨긴 글 · 댓글, 차단 관계, 탈퇴/숨김 회원의 글은 목록 · 상세에서 뺀다.
 */
class Community
{
    public const CATEGORIES = ['question', 'review', 'free'];
    public const MAX_PHOTOS = 10;
    private const PAGE = 20;

    private function db() { return app(ProjectDatabase::class)->database(); }

    // ── 목록 ─────────────────────────────────────

    /**
     * 5-04 · 5-05 목록. category(없으면 전체) · sort: latest 최신순 · popular 인기순 · comments 댓글순
     * hot=1이면 첫 장에 「실시간 인기글」 1건을 같이 준다.
     */
    public function feed(?int $viewer, array $input): array
    {
        $category = in_array($input['category'] ?? null, self::CATEGORIES, true) ? $input['category'] : null;
        $sort = in_array($input['sort'] ?? 'latest', ['latest', 'popular', 'comments'], true) ? ($input['sort'] ?? 'latest') : 'latest';
        $page = max(1, (int) ($input['page'] ?? 1));
        $q = $this->listQuery($viewer);
        if ($category) $q->where('p.category', $category);
        if (filter_var($input['mine'] ?? false, FILTER_VALIDATE_BOOLEAN) && $viewer !== null) $q->where('p.user_id', $viewer);
        $total = (clone $q)->count();
        match ($sort) {
            'popular' => $q->orderByDesc('p.like_count')->orderByDesc('p.id'),
            'comments' => $q->orderByDesc('p.comment_count')->orderByDesc('p.id'),
            default => $q->orderByDesc('p.id'),
        };
        $rows = $q->select('p.*')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();
        $out = [
            'items' => $this->formatMany($rows->take(self::PAGE), $viewer),
            'has_more' => $rows->count() > self::PAGE, 'total' => $total,
        ];
        if ($page === 1 && filter_var($input['hot'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            // 실시간 인기글: 최근 24시간 동안 받은 좋아요 + 댓글×2가 가장 많은 글(언제 쓴 글이든)
            $since = now()->subDay()->toDateTimeString();
            $now = $this->listQuery($viewer)->select('p.*')
                ->selectRaw('((select count(*) from starttoo_community_likes l where l.post_id = p.id and l.created_at >= ?)'
                    .' + 2 * (select count(*) from starttoo_community_comments c where c.post_id = p.id and c.moderation_hidden = 0 and c.created_at >= ?)) as recent_score', [$since, $since])
                ->having('recent_score', '>', 0)->orderByDesc('recent_score')->orderByDesc('p.id')->first();
            $out['hot'] = $now ? $this->format($now, $viewer) : null;
        }
        return $out;
    }

    /** 5-06 상세 + 댓글. 열 때마다 조회 수 +1(본인 제외). */
    public function detail(int $id, ?int $viewer, bool $count = true): array
    {
        $p = $this->visible($id, $viewer);
        if ($count && ($viewer === null || (int) $p->user_id !== $viewer)) {
            $this->db()->table('starttoo_community_posts')->where('id', $id)->increment('view_count');
            $p->view_count++;
        }
        return $this->format($p, $viewer) + ['comments' => $this->comments($id, $viewer)];
    }

    // ── 글 쓰기 · 수정 · 삭제 ──────────────────

    public function create(int $viewer, array $input): array
    {
        app(SearchWords::class)->assertClean(['글' => [$input['title'] ?? null, $input['content'] ?? null]]);
        $in = $this->validate($input, true);
        $db = $this->db();
        if ($done = $db->table('starttoo_community_posts')->where('user_id', $viewer)->where('request_key', $in['request_key'])->first()) {
            return $this->format($done, $viewer);
        }
        $artist = $this->artistFor($viewer, $in);
        try {
            $id = $db->transaction(function () use ($db, $viewer, $in, $artist) {
                $paths = array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'] ?? [])));
                return $db->table('starttoo_community_posts')->insertGetId([
                    'user_id' => $viewer, 'request_key' => $in['request_key'], 'category' => $in['category'],
                    'title' => $in['title'], 'content' => $in['content'] ?? '', 'images' => json_encode($paths),
                    'artist_id' => $artist, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        } catch (QueryException $e) {
            // 동시에 두 번 눌렀을 때: 먼저 저장된 글을 돌려준다
            if ($done = $db->table('starttoo_community_posts')->where('user_id', $viewer)->where('request_key', $in['request_key'])->first()) return $this->format($done, $viewer);
            throw $e;
        }
        return $this->format($db->table('starttoo_community_posts')->where('id', $id)->first(), $viewer);
    }

    /** 수정: keep = 남길 기존 사진 순번, media_ids = 새 사진 */
    public function update(int $viewer, int $id, array $input): array
    {
        app(SearchWords::class)->assertClean(['글' => [$input['title'] ?? null, $input['content'] ?? null]]);
        $in = $this->validate($input, false);
        $p = $this->own($viewer, $id);
        $old = json_decode((string) $p->images, true) ?: [];
        $keep = [];
        foreach (array_unique(array_map('intval', $in['keep'] ?? [])) as $i) {
            if (isset($old[$i])) $keep[] = $old[$i];
        }
        if (count($keep) + count($in['media_ids'] ?? []) > self::MAX_PHOTOS) {
            $this->fail(422, 'INVALID_COMMUNITY', '사진은 '.self::MAX_PHOTOS.'장까지 넣을 수 있어요.');
        }
        $artist = $this->artistFor($viewer, $in);
        $removed = array_values(array_diff($old, $keep));
        $this->db()->transaction(function () use ($viewer, $id, $in, $keep, $artist) {
            $new = array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'] ?? [])));
            $this->db()->table('starttoo_community_posts')->where('id', $id)->update([
                'category' => $in['category'], 'title' => $in['title'], 'content' => $in['content'] ?? '',
                'images' => json_encode([...$keep, ...$new]), 'artist_id' => $artist, 'updated_at' => now(),
            ]);
        }, 3);
        $this->forget($removed);
        return $this->format($this->db()->table('starttoo_community_posts')->where('id', $id)->first(), $viewer);
    }

    public function delete(int $viewer, int $id): array
    {
        $p = $this->own($viewer, $id);
        $this->db()->table('starttoo_community_posts')->where('id', $id)->delete();
        $this->forget(json_decode((string) $p->images, true) ?: []);
        return ['deleted' => true];
    }

    // ── 좋아요 · 댓글 ────────────────────────────

    public function like(int $viewer, int $id, array $input): array
    {
        $this->visible($id, $viewer);
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->db()->transaction(function () use ($viewer, $id, $active) {
            $this->db()->table('starttoo_community_posts')->where('id', $id)->lockForUpdate()->first();
            if ($active) {
                $this->db()->table('starttoo_community_likes')->insertOrIgnore(['post_id' => $id, 'user_id' => $viewer, 'created_at' => now()]);
            } else {
                $this->db()->table('starttoo_community_likes')->where('post_id', $id)->where('user_id', $viewer)->delete();
            }
            $this->db()->table('starttoo_community_posts')->where('id', $id)->update([
                'like_count' => $this->db()->table('starttoo_community_likes')->where('post_id', $id)->count(),
            ]);
        }, 3);
        $p = $this->db()->table('starttoo_community_posts')->where('id', $id)->first();
        // 글쓴이에게 「새 좋아요」 알림. 좋아요를 취소하면 알림도 거둔다(실패해도 좋아요는 그대로).
        try {
            $active
                ? app(Notifications::class)->emit((int) $p->user_id, $viewer, 'comm_like', 'community', (string) $id)
                : app(Notifications::class)->withdraw($viewer, 'comm_like', 'community', (string) $id);
        } catch (\Throwable $e) {
            report($e);
        }
        return ['like_count' => (int) $p->like_count, 'liked' => $active];
    }

    /** 댓글 등록 → 그 글의 댓글 목록 전체를 돌려준다 */
    public function comment(int $viewer, int $id, array $input): array
    {
        $post = $this->visible($id, $viewer);
        $content = trim((string) ($input['content'] ?? ''));
        app(SearchWords::class)->assertClean(['댓글' => $content]);
        $key = (string) ($input['request_key'] ?? '');
        if ($content === '' || mb_strlen($content) > 1000 || Validator::make(['k' => $key], ['k' => ['required', 'uuid']])->fails()) {
            $this->fail(422, 'INVALID_COMMUNITY', '댓글은 1~1000자로 적어주세요.');
        }
        $db = $this->db();
        // 답글: parent_id = 답할 댓글. 답글에 답하면 맨 위 댓글 아래에 붙는다(한 단계만).
        $parent = null;
        if (($input['parent_id'] ?? null) !== null && $input['parent_id'] !== '') {
            $parent = $db->table('starttoo_community_comments')->where('id', (int) $input['parent_id'])
                ->where('post_id', $id)->where('moderation_hidden', false)->first();
            if ($parent && $parent->parent_id !== null) {
                $parent = $db->table('starttoo_community_comments')->where('id', $parent->parent_id)->where('moderation_hidden', false)->first();
            }
            if (!$parent || app(Blocks::class)->between($viewer, (int) $parent->user_id)) {
                $this->fail(404, 'COMMENT_NOT_FOUND', '답글을 달 댓글을 찾을 수 없어요.');
            }
        }
        if (!$db->table('starttoo_community_comments')->where('user_id', $viewer)->where('request_key', $key)->exists()) {
            try {
                $commentId = $db->transaction(function () use ($db, $viewer, $id, $content, $key, $parent) {
                    $db->table('starttoo_community_posts')->where('id', $id)->lockForUpdate()->first();
                    $commentId = $db->table('starttoo_community_comments')->insertGetId([
                        'post_id' => $id, 'user_id' => $viewer, 'parent_id' => $parent?->id, 'request_key' => $key, 'content' => $content,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->recount($id);
                    return $commentId;
                }, 3);
                // 알림(내가 나에게 쓴 것은 emit이 건너뛴다. 실패해도 댓글은 그대로)
                // - 답글이면 댓글 쓴 회원에게 「새 답글」
                // - 글쓴이에게 「새 댓글」(글쓴이가 방금 답글 알림을 받았으면 한 번만)
                try {
                    $notifications = app(Notifications::class);
                    if ($parent) $notifications->emit((int) $parent->user_id, $viewer, 'comm_reply', 'community', (string) $id, (int) $commentId);
                    if (!$parent || (int) $parent->user_id !== (int) $post->user_id) {
                        $notifications->emit((int) $post->user_id, $viewer, 'comm_comment', 'community', (string) $id, (int) $commentId);
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            } catch (QueryException $e) {
                if (!$db->table('starttoo_community_comments')->where('user_id', $viewer)->where('request_key', $key)->exists()) throw $e;
            }
        }
        return $this->commentState($id, $viewer);
    }

    /** 댓글 삭제(본인) */
    public function deleteComment(int $viewer, int $commentId): array
    {
        $c = $this->db()->table('starttoo_community_comments')->where('id', $commentId)->first();
        if (!$c || (int) $c->user_id !== $viewer) $this->fail(404, 'COMMENT_NOT_FOUND', '댓글을 찾을 수 없어요.');
        $this->db()->transaction(function () use ($c) {
            $this->db()->table('starttoo_community_posts')->where('id', $c->post_id)->lockForUpdate()->first();
            $this->db()->table('starttoo_community_comments')->where('id', $c->id)->delete();
            $this->recount((int) $c->post_id);
        }, 3);
        return $this->commentState((int) $c->post_id, $viewer);
    }

    /**
     * 5-07 작가 태그 고르기. 검색어가 없으면 내가 시술을 마친 작가, 있으면 닉네임 · 상점 이름 검색.
     */
    public function artists(int $viewer, array $input): array
    {
        $term = trim((string) ($input['q'] ?? ''));
        $db = $this->db();
        if ($term === '') {
            $ids = $db->table('starttoo_bookings')->where('customer_id', $viewer)->where('status', 'completed')
                ->orderByDesc('starts_at')->limit(50)->pluck('artist_id')->unique()->values()->all();
        } else {
            $like = '%'.addcslashes(mb_substr($term, 0, 40), '%_\\').'%';
            $q = $db->table('starttoo_users as u')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'u.id')
                ->where('u.artist_status', 'approved')->where('u.status', 'active')->where('u.moderation_hidden', false)
                ->where(fn ($w) => $w->where('u.nickname', 'like', $like)->orWhere('s.studio_name', 'like', $like));
            app(Blocks::class)->filter($q, 'u.id', $viewer);
            $ids = $q->orderBy('u.nickname')->limit(20)->pluck('u.id')->all();
        }
        $cards = $this->artistCards($ids, $viewer);
        $items = [];
        foreach ($ids as $id) {
            if (isset($cards[(int) $id])) $items[] = $cards[(int) $id];
        }
        return ['items' => $items];
    }

    // ── 내부 ─────────────────────────────────────

    private function listQuery(?int $viewer)
    {
        $q = $this->db()->table('starttoo_community_posts as p')->join('starttoo_users as u', 'u.id', '=', 'p.user_id')
            ->where('p.moderation_hidden', false)->whereIn('u.status', Reviews::LISTED_STATUSES)->where('u.moderation_hidden', false);
        app(Blocks::class)->filter($q, 'p.user_id', $viewer);
        return $q;
    }

    /** 볼 수 있는 글. 본인은 숨김이어도 본다. */
    private function visible(int $id, ?int $viewer): object
    {
        $p = $this->db()->table('starttoo_community_posts')->where('id', $id)->first();
        if (!$p) $this->fail(404, 'COMMUNITY_NOT_FOUND', '글을 찾을 수 없어요.');
        if ($viewer === null || (int) $p->user_id !== $viewer) {
            $author = $this->db()->table('starttoo_users')->where('id', $p->user_id)->first(['status', 'moderation_hidden']);
            if ($p->moderation_hidden || !$author || !in_array($author->status, Reviews::LISTED_STATUSES, true) || $author->moderation_hidden
                || app(Blocks::class)->between($viewer, (int) $p->user_id)) {
                $this->fail(404, 'COMMUNITY_NOT_FOUND', '글을 찾을 수 없어요.');
            }
        }
        return $p;
    }

    private function own(int $viewer, int $id): object
    {
        $p = $this->db()->table('starttoo_community_posts')->where('id', $id)->first();
        if (!$p || (int) $p->user_id !== $viewer) $this->fail(404, 'COMMUNITY_NOT_FOUND', '글을 찾을 수 없어요.');
        return $p;
    }

    private function validate(array $input, bool $creating): array
    {
        foreach (['title', 'content'] as $k) {
            if (is_string($input[$k] ?? null)) $input[$k] = trim($input[$k]);
        }
        $v = Validator::make($input, [
            'request_key' => [$creating ? 'required' : 'nullable', 'uuid'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'title' => ['required', 'string', 'min:1', 'max:60'],
            'content' => ['nullable', 'string', 'max:5000'],
            'artist_id' => ['nullable', 'integer', 'min:1'],
            'media_ids' => ['sometimes', 'array', 'max:'.self::MAX_PHOTOS],
            'media_ids.*' => ['uuid', 'distinct'],
            'keep' => ['sometimes', 'array', 'max:'.self::MAX_PHOTOS],
            'keep.*' => ['integer', 'min:0'],
        ]);
        if ($v->fails()) {
            $this->fail(422, 'INVALID_COMMUNITY', ($input['title'] ?? '') === '' ? '제목을 입력해주세요.' : '글 내용을 확인해주세요. (제목 60자 · 본문 5000자 · 사진 '.self::MAX_PHOTOS.'장까지)');
        }
        return $v->validated();
    }

    /** 작가 태그: 후기 글에서만 · 후기 글은 필수, 승인된 작가만(본인 제외) */
    private function artistFor(int $viewer, array $in): ?int
    {
        $id = (int) ($in['artist_id'] ?? 0);
        if ($in['category'] !== 'review') return null;
        if ($id < 1) $this->fail(422, 'INVALID_COMMUNITY', '후기 글은 태그할 작가를 골라주세요.');
        if ($id === $viewer || !$this->artistCard($id, $viewer)) $this->fail(422, 'INVALID_COMMUNITY', '태그할 수 없는 작가예요.');
        return $id;
    }

    private function artistCard(int $id, ?int $viewer): ?array
    {
        return $this->artistCards([$id], $viewer)[$id] ?? null;
    }

    /** 태그할 수 있는 작가 카드(승인 · 정상 · 차단 아님)를 한 번에: [작가 번호 => 카드] */
    private function artistCards(array $ids, ?int $viewer): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if (!$ids) return [];
        $db = $this->db();
        $blocked = array_flip(app(Blocks::class)->blockedAmong($viewer, $ids));
        $shops = $db->table('starttoo_shops')->whereIn('user_id', $ids)->pluck('studio_name', 'user_id')->all();
        $out = [];
        foreach ($db->table('starttoo_users')->whereIn('id', $ids)->get(['id', 'nickname', 'avatar_path', 'status', 'moderation_hidden', 'artist_status']) as $u) {
            $id = (int) $u->id;
            if ($u->status !== 'active' || $u->moderation_hidden || $u->artist_status !== 'approved' || isset($blocked[$id])) continue;
            $out[$id] = [
                'id' => $id, 'nickname' => $u->nickname, 'studio_name' => $shops[$id] ?? null,
                'avatar_url' => app(MediaUrls::class)->url($u->avatar_path, 300),
            ];
        }
        return $out;
    }

    private function recount(int $postId): void
    {
        $this->db()->table('starttoo_community_posts')->where('id', $postId)->update([
            'comment_count' => $this->db()->table('starttoo_community_comments')->where('post_id', $postId)->where('moderation_hidden', false)->count(),
        ]);
    }

    private function commentState(int $postId, int $viewer): array
    {
        return [
            'comment_count' => (int) $this->db()->table('starttoo_community_posts')->where('id', $postId)->value('comment_count'),
            'comments' => $this->comments($postId, $viewer),
        ];
    }

    /** 댓글(오래된 순, 최근 300개까지) */
    private function comments(int $postId, ?int $viewer): array
    {
        $q = $this->db()->table('starttoo_community_comments as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
            ->where('c.post_id', $postId)->where('c.moderation_hidden', false)
            ->whereIn('u.status', Reviews::LISTED_STATUSES)->where('u.moderation_hidden', false);
        app(Blocks::class)->filter($q, 'c.user_id', $viewer);
        $urls = app(MediaUrls::class);
        $rows = $q->orderByDesc('c.id')->limit(300)
            ->get(['c.id', 'c.user_id', 'c.parent_id', 'c.content', 'c.created_at', 'u.nickname', 'u.avatar_path', 'u.artist_status', 'u.status as user_status'])
            ->reverse()->values();
        // 답글은 맨 위 댓글이 보일 때만 준다(댓글이 숨김 · 차단이면 그 답글도 뺀다)
        $roots = $rows->whereNull('parent_id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        return $rows->filter(fn ($c) => $c->parent_id === null || in_array((int) $c->parent_id, $roots, true))
            ->values()->map(fn ($c) => [
                'id' => (int) $c->id, 'content' => $c->content,
                'parent_id' => $c->parent_id === null ? null : (int) $c->parent_id,
                'author' => $c->user_status !== 'active'
                    ? ['id' => (int) $c->user_id, 'nickname' => '탈퇴한 회원', 'avatar_url' => null, 'is_artist' => false]
                    : ['id' => (int) $c->user_id, 'nickname' => $c->nickname,
                        'avatar_url' => $urls->url($c->avatar_path, 300), 'is_artist' => $c->artist_status === 'approved'],
                'mine' => $viewer !== null && (int) $c->user_id === $viewer,
                'created_at' => Carbon::parse($c->created_at)->toIso8601String(),
            ])->all();
    }

    private function forget(array $paths): void
    {
        if (!$paths) return;
        try {
            app(ArtworkUploads::class)->forget($paths);
            app(ArtworkPhotos::class)->delete($paths);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** 목록용 format: 작성자 · 내 좋아요 · 태그 작가를 목록 전체에서 한 번씩만 조회한다. */
    private function formatMany(iterable $rows, ?int $viewer): array
    {
        $rows = collect($rows)->values();
        if ($rows->isEmpty()) return [];
        $db = $this->db();
        $ctx = [
            'users' => $db->table('starttoo_users')->whereIn('id', $rows->pluck('user_id')->unique()->all())
                ->get(['id', 'nickname', 'avatar_path', 'status', 'artist_status'])->keyBy('id')->all(),
            'liked' => $viewer === null ? [] : array_flip($db->table('starttoo_community_likes')->where('user_id', $viewer)
                ->whereIn('post_id', $rows->pluck('id')->all())->pluck('post_id')->map(fn ($v) => (int) $v)->all()),
            'artists' => $this->artistCards($rows->pluck('artist_id')->filter()->all(), $viewer),
        ];
        return $rows->map(fn ($p) => $this->format($p, $viewer, $ctx))->all();
    }

    /** $ctx: formatMany 가 미리 모은 작성자(users) · 내 좋아요(liked) · 태그 작가(artists). 없으면 한 건씩 조회. */
    public function format(object $p, ?int $viewer, ?array $ctx = null): array
    {
        $db = $this->db();
        $author = $ctx ? ($ctx['users'][(int) $p->user_id] ?? null)
            : $db->table('starttoo_users')->where('id', $p->user_id)->first(['nickname', 'avatar_path', 'status', 'artist_status']);
        $withdrawn = ($author->status ?? null) !== 'active';
        $urls = app(MediaUrls::class);
        $images = json_decode((string) $p->images, true) ?: [];
        return [
            'id' => (int) $p->id, 'category' => $p->category, 'title' => $p->title, 'content' => (string) $p->content,
            'images' => array_map(fn ($x) => $urls->url($x, 1200), $images),
            'thumbs' => array_map(fn ($x) => $urls->url($x, 600), $images),
            'author' => ['id' => (int) $p->user_id, 'nickname' => $withdrawn ? '탈퇴한 회원' : ($author->nickname ?? ''),
                'avatar_url' => $withdrawn ? null : $urls->url($author->avatar_path ?? null, 300),
                'is_artist' => !$withdrawn && ($author->artist_status ?? null) === 'approved'],
            'artist' => !$p->artist_id ? null
                : ($ctx ? ($ctx['artists'][(int) $p->artist_id] ?? null) : $this->artistCard((int) $p->artist_id, $viewer)),
            'like_count' => (int) $p->like_count, 'comment_count' => (int) $p->comment_count, 'view_count' => (int) $p->view_count,
            'liked' => $viewer !== null && ($ctx ? isset($ctx['liked'][(int) $p->id])
                : $db->table('starttoo_community_likes')->where('post_id', $p->id)->where('user_id', $viewer)->exists()),
            'mine' => $viewer !== null && (int) $p->user_id === $viewer,
            'hidden' => (bool) $p->moderation_hidden,
            'edited' => Carbon::parse($p->updated_at)->gt(Carbon::parse($p->created_at)->addSeconds(5)),
            'created_at' => Carbon::parse($p->created_at)->toIso8601String(),
        ];
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
