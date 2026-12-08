<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * 중고거래(작가 전용) — 판매 글 · 관심 · 키워드 알림 · 내 중고거래.
 * 기획: 중고거래 기획안 — 작가 전용(2026-12-07, 세부 운영 규칙 포함)
 * - 보는 것부터 승인 작가만. 아니면 403(USED_ARTIST_ONLY). 쓰기는 중고거래 이용 정지 중이면 403(USED_BANNED).
 * - 댓글 없음: 문의는 거래 채팅(UsedChats)으로만.
 * - 상태는 판매자만: 판매 중 · 예약 중 · 거래 완료(거래 완료 → 판매 중 되돌리기 가능).
 * - 끌어올리기: 글마다 마지막으로 끌어올린 지 24시간 뒤 다시.
 * - 0원 = 나눔(가격 제안 받기는 꺼짐).
 * - 삭제 대신 숨김(판매자 숨김 · 운영자 숨김). 운영자 숨김은 판매자에게 사유 없이 「숨김됨」.
 * - 작가 승인이 취소되면 판매 글을 숨김(판매자 숨김)으로 바꾸고, 다시 승인돼도 판매자가 직접 연다.
 */
class UsedTrades
{
    public const CATEGORIES = ['machine', 'power', 'grip', 'furniture', 'drawing', 'etc'];
    public const CONDITIONS = ['sealed', 'like_new', 'used', 'broken'];
    public const METHODS = ['direct', 'delivery', 'both'];
    public const STATUSES = ['selling', 'reserved', 'sold'];
    public const SORTS = ['latest', 'price_asc', 'price_desc', 'likes'];
    public const MAX_PHOTOS = 10;
    public const MAX_PRICE = 100000000;
    public const MAX_KEYWORDS = 10;
    public const OTHERS = 6;
    private const PAGE = 20;
    private const BUMP_HOURS = 24;
    /** 새 글 하나에 키워드 알림을 보낼 최대 회원 수 */
    private const KEYWORD_FANOUT = 500;

    private function db() { return app(ProjectDatabase::class)->database(); }

    // ── 권한 ─────────────────────────────────────

    /** 승인 작가만. [$write] 이면 중고거래 이용 정지도 확인한다. */
    public function assertArtist(int $viewer, bool $write = false): object
    {
        $u = $this->db()->table('starttoo_users')->where('id', $viewer)->first(['id', 'status', 'artist_status', 'moderation_hidden', 'used_banned_until']);
        if (!$u || $u->status !== 'active' || $u->artist_status !== 'approved') {
            $this->fail(403, 'USED_ARTIST_ONLY', '중고거래는 승인된 작가만 이용할 수 있어요.');
        }
        if ($write && $u->used_banned_until && Carbon::parse($u->used_banned_until)->isFuture()) {
            $until = Carbon::parse($u->used_banned_until);
            $this->fail(403, 'USED_BANNED', '중고거래 이용이 '.$until->format('n월 j일 H:i').'까지 제한됐어요.');
        }
        return $u;
    }

    // ── 목록 · 상세 ──────────────────────────────

    /**
     * 목록 · 검색. q(제목 · 설명) · category · conditions(쉼표) · price_min · price_max
     * · method(direct · delivery) · region · selling(판매 중만) · seller · sort · page
     */
    public function feed(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        if (Validator::make($input, [
            'q' => ['nullable', 'string', 'max:40'], 'category' => ['nullable', Rule::in(self::CATEGORIES)],
            'conditions' => ['nullable', 'string', 'max:60'], 'price_min' => ['nullable', 'integer', 'min:0'], 'price_max' => ['nullable', 'integer', 'min:0'],
            'method' => ['nullable', Rule::in(['direct', 'delivery'])], 'region' => ['nullable', 'string', 'max:40'],
            'seller' => ['nullable', 'integer', 'min:1'], 'sort' => ['nullable', Rule::in(self::SORTS)], 'page' => ['nullable', 'integer', 'min:1'],
        ])->fails()) $this->fail(422, 'INVALID_USED_QUERY', '검색 조건을 확인해주세요.');
        $term = trim((string) ($input['q'] ?? ''));
        if ($term !== '') app(SearchWords::class)->assertClean(['검색어' => $term]);
        $page = max(1, (int) ($input['page'] ?? 1));
        $q = $this->listQuery($viewer);
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('i.title', 'like', $like)->orWhere('i.content', 'like', $like));
        }
        if (!empty($input['category'])) $q->where('i.item_category', $input['category']);
        $conditions = array_values(array_intersect(explode(',', (string) ($input['conditions'] ?? '')), self::CONDITIONS));
        if ($conditions) $q->whereIn('i.condition', $conditions);
        if (isset($input['price_min']) && $input['price_min'] !== '') $q->where('i.price', '>=', (int) $input['price_min']);
        if (isset($input['price_max']) && $input['price_max'] !== '') $q->where('i.price', '<=', (int) $input['price_max']);
        if (($input['method'] ?? null) === 'direct') $q->whereIn('i.trade_method', ['direct', 'both']);
        if (($input['method'] ?? null) === 'delivery') $q->whereIn('i.trade_method', ['delivery', 'both']);
        $region = (string) ($input['region'] ?? '');
        if ($region !== '' && $region !== 'all') $q->where('i.region', $region);
        if (filter_var($input['selling'] ?? false, FILTER_VALIDATE_BOOLEAN)) $q->where('i.status', 'selling');
        if (!empty($input['seller'])) $q->where('i.user_id', (int) $input['seller']);
        $total = (clone $q)->count();
        match ($input['sort'] ?? 'latest') {
            'price_asc' => $q->orderBy('i.price')->orderByDesc('i.id'),
            'price_desc' => $q->orderByDesc('i.price')->orderByDesc('i.id'),
            'likes' => $q->orderByDesc('i.like_count')->orderByDesc('i.id'),
            default => $q->orderByDesc('i.bumped_at')->orderByDesc('i.id'),
        };
        $rows = $q->select('i.*')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();
        return ['items' => $this->formatMany($rows->take(self::PAGE), $viewer), 'has_more' => $rows->count() > self::PAGE, 'total' => $total];
    }

    /** 상세. 열 때마다 조회 수 +1(본인 제외). 판매자의 다른 판매 중 글 6개, 내가 연 거래 채팅방 번호. */
    public function detail(int $viewer, int $id): array
    {
        $this->assertArtist($viewer);
        $item = $this->visible($viewer, $id);
        $mine = (int) $item->user_id === $viewer;
        if (!$mine) {
            $this->db()->table('starttoo_used_items')->where('id', $id)->increment('view_count');
            $item->view_count++;
        }
        $others = $this->listQuery($viewer)->where('i.user_id', $item->user_id)->where('i.id', '<>', $id)->where('i.status', 'selling')
            ->orderByDesc('i.bumped_at')->orderByDesc('i.id')->limit(self::OTHERS)->select('i.*')->get();
        $room = $mine ? null : $this->db()->table('starttoo_used_rooms')->where('item_id', $id)->where('buyer_id', $viewer)->value('id');
        return $this->format($item, $viewer) + [
            'others' => $this->formatMany($others, $viewer),
            'room_id' => $room ? (int) $room : null,
        ];
    }

    // ── 쓰기 · 수정 · 상태 ───────────────────────

    public function create(int $viewer, array $input): array
    {
        $this->assertArtist($viewer, true);
        app(SearchWords::class)->assertClean(['글' => [$input['title'] ?? null, $input['content'] ?? null]]);
        $in = $this->validate($viewer, $input, true);
        $db = $this->db();
        if ($done = $db->table('starttoo_used_items')->where('user_id', $viewer)->where('request_key', $in['request_key'])->first()) {
            return $this->format($done, $viewer);
        }
        // 도배 방지: 하루에 올릴 수 있는 글 수
        app(UsedOperations::class)->assertDailyLimit($viewer);
        try {
            $id = $db->transaction(function () use ($db, $viewer, $in) {
                $paths = array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'])));
                $now = now();
                return $db->table('starttoo_used_items')->insertGetId([
                    'user_id' => $viewer, 'request_key' => $in['request_key'], 'title' => $in['title'], 'content' => $in['content'] ?? null,
                    'images' => json_encode($paths), 'item_category' => $in['item_category'], 'condition' => $in['condition'],
                    'price' => $in['price'], 'offer' => $in['offer'], 'trade_method' => $in['trade_method'], 'region' => $in['region'],
                    'bumped_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }, 3);
        } catch (QueryException $e) {
            if ($done = $db->table('starttoo_used_items')->where('user_id', $viewer)->where('request_key', $in['request_key'])->first()) return $this->format($done, $viewer);
            throw $e;
        }
        // 검토 필요 표시(금지 품목 단어 · 중복 글). 숨기지 않고 운영 콘솔에만 보인다
        try { app(UsedOperations::class)->flag($id); } catch (\Throwable $e) { report($e); }
        $item = $db->table('starttoo_used_items')->where('id', $id)->first();
        // 키워드 알림(실패해도 글은 그대로)
        try { $this->keywordAlerts($item); } catch (\Throwable $e) { report($e); }
        return $this->format($item, $viewer);
    }

    /** 수정: keep = 남길 기존 사진 순번, media_ids = 새 사진. 가격이 내려가면 관심 누른 작가에게 알림. */
    public function update(int $viewer, int $id, array $input): array
    {
        $this->assertArtist($viewer, true);
        app(SearchWords::class)->assertClean(['글' => [$input['title'] ?? null, $input['content'] ?? null]]);
        $in = $this->validate($viewer, $input, false);
        $item = $this->own($viewer, $id);
        $old = json_decode((string) $item->images, true) ?: [];
        $keep = [];
        foreach (array_unique(array_map('intval', $in['keep'] ?? [])) as $i) {
            if (isset($old[$i])) $keep[] = $old[$i];
        }
        $count = count($keep) + count($in['media_ids'] ?? []);
        if ($count < 1 || $count > self::MAX_PHOTOS) $this->fail(422, 'INVALID_USED', '사진은 1~'.self::MAX_PHOTOS.'장 넣어주세요.');
        $removed = array_values(array_diff($old, $keep));
        $this->db()->transaction(function () use ($viewer, $id, $in, $keep) {
            $new = array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'] ?? [])));
            $this->db()->table('starttoo_used_items')->where('id', $id)->update([
                'title' => $in['title'], 'content' => $in['content'] ?? null, 'images' => json_encode([...$keep, ...$new]),
                'item_category' => $in['item_category'], 'condition' => $in['condition'], 'price' => $in['price'], 'offer' => $in['offer'],
                'trade_method' => $in['trade_method'], 'region' => $in['region'], 'updated_at' => now(),
                // 판매자가 손봤으니 오래된 글 정리 대상에서 다시 센다
                'stale_notified_at' => null,
            ]);
        }, 3);
        $this->forget($removed);
        try { app(UsedOperations::class)->flag($id); } catch (\Throwable $e) { report($e); }
        $fresh = $this->db()->table('starttoo_used_items')->where('id', $id)->first();
        // 가격 내림 알림: 조금이라도 낮아지면(하한선 없음), 거래 완료 글은 빼고
        if ((int) $fresh->price < (int) $item->price && $fresh->status !== 'sold') {
            try { $this->notifyLikers($fresh, 'used_price', 'p'.$fresh->price); } catch (\Throwable $e) { report($e); }
        }
        return $this->format($fresh, $viewer);
    }

    /** 거래 상태 변경(판매자만). 예약 중 → 판매 중이면 관심 누른 작가에게 알림. */
    public function setStatus(int $viewer, int $id, array $input): array
    {
        $this->assertArtist($viewer, true);
        if (Validator::make($input, ['status' => ['required', Rule::in(self::STATUSES)]])->fails()) $this->fail(422, 'INVALID_USED', '거래 상태를 확인해주세요.');
        $item = $this->own($viewer, $id);
        $status = $input['status'];
        if ($status === $item->status) return $this->format($item, $viewer);
        $values = ['status' => $status, 'updated_at' => now(), 'stale_notified_at' => null];
        if ($item->status === 'reserved' && $status === 'selling') $values['reopened_at'] = now();
        $this->db()->table('starttoo_used_items')->where('id', $id)->update($values);
        $fresh = $this->db()->table('starttoo_used_items')->where('id', $id)->first();
        if ($item->status === 'reserved' && $status === 'selling') {
            try { $this->notifyLikers($fresh, 'used_back', (string) now()->timestamp); } catch (\Throwable $e) { report($e); }
        }
        // 거래 채팅방마다 상태 변경 안내 메시지(참여자에게 실시간으로 가서 상단 카드도 바로 바뀐다)
        try { app(UsedChats::class)->statusChanged($id, $status); } catch (\Throwable $e) { report($e); }
        return $this->format($fresh, $viewer);
    }

    /** 끌어올리기: 글마다 마지막으로 끌어올린 지 24시간 뒤 다시. 키워드 알림은 다시 보내지 않는다. */
    public function bump(int $viewer, int $id): array
    {
        $this->assertArtist($viewer, true);
        $item = $this->own($viewer, $id);
        if ($item->owner_hidden || $item->moderation_hidden || $item->status === 'sold') {
            $this->fail(422, 'USED_BUMP_UNAVAILABLE', '판매 중이거나 예약 중인 글만 끌어올릴 수 있어요.');
        }
        $next = $this->nextBumpAt($item);
        if ($next && $next->isFuture()) {
            $this->fail(429, 'USED_BUMP_WAIT', $next->format('n월 j일 H:i').' 이후에 다시 끌어올릴 수 있어요.');
        }
        $this->db()->table('starttoo_used_items')->where('id', $id)->update(['bumped_at' => now(), 'bump_count' => $item->bump_count + 1, 'stale_notified_at' => null]);
        return $this->format($this->db()->table('starttoo_used_items')->where('id', $id)->first(), $viewer);
    }

    /** 판매자 숨김 · 다시 공개 */
    public function hide(int $viewer, int $id, array $input): array
    {
        $this->assertArtist($viewer, true);
        $item = $this->own($viewer, $id);
        $hidden = filter_var($input['hidden'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->db()->table('starttoo_used_items')->where('id', $id)->update(['owner_hidden' => $hidden, 'updated_at' => now()]);
        try { app(UsedChats::class)->itemChanged($id); } catch (\Throwable $e) { report($e); }
        return $this->format($this->db()->table('starttoo_used_items')->where('id', $id)->first(), $viewer);
    }

    // ── 관심 ─────────────────────────────────────

    public function like(int $viewer, int $id, array $input): array
    {
        $this->assertArtist($viewer);
        $item = $this->visible($viewer, $id);
        if ((int) $item->user_id === $viewer) $this->fail(422, 'USED_LIKE_SELF', '내 글에는 관심을 누를 수 없어요.');
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->db()->transaction(function () use ($viewer, $id, $active, $item) {
            $this->db()->table('starttoo_used_items')->where('id', $id)->lockForUpdate()->first();
            if ($active) {
                $this->db()->table('starttoo_used_likes')->insertOrIgnore(['item_id' => $id, 'user_id' => $viewer, 'liked_price' => $item->price, 'created_at' => now()]);
            } else {
                $this->db()->table('starttoo_used_likes')->where('item_id', $id)->where('user_id', $viewer)->delete();
            }
            $this->db()->table('starttoo_used_items')->where('id', $id)->update([
                'like_count' => $this->db()->table('starttoo_used_likes')->where('item_id', $id)->count(),
            ]);
        }, 3);
        return ['like_count' => (int) $this->db()->table('starttoo_used_items')->where('id', $id)->value('like_count'), 'liked' => $active];
    }

    /** MY 「관심 중고거래」: 관심 누른 최근 순. 가격 내림 · 다시 판매 중 표시. */
    public function likes(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        $page = max(1, (int) ($input['page'] ?? 1));
        $q = $this->listQuery($viewer)->join('starttoo_used_likes as l', fn ($j) => $j->on('l.item_id', '=', 'i.id')->where('l.user_id', '=', $viewer));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('l.id')->select('i.*', 'l.liked_price', 'l.created_at as liked_at')
            ->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();
        $items = [];
        foreach ($this->formatMany($rows->take(self::PAGE), $viewer) as $i => $row) {
            $r = $rows[$i];
            $items[] = $row + [
                'price_dropped' => (int) $r->price < (int) $r->liked_price ? (int) $r->liked_price : null,
                'back_selling' => $r->status === 'selling' && $r->reopened_at && Carbon::parse($r->reopened_at)->gt(Carbon::parse($r->liked_at)),
            ];
        }
        return ['items' => $items, 'has_more' => $rows->count() > self::PAGE, 'total' => $total];
    }

    // ── 내 중고거래 ──────────────────────────────

    /**
     * MY 「내 중고거래」: status 탭(selling · reserved · sold).
     * 내가 숨긴 글은 탭에서 빼고 개수만(hidden=1 이면 숨긴 글만). 운영자가 숨긴 글은 해당 탭에 「숨김됨」으로 보인다.
     */
    public function mine(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        $status = in_array($input['status'] ?? 'selling', self::STATUSES, true) ? ($input['status'] ?? 'selling') : 'selling';
        $hiddenOnly = filter_var($input['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $page = max(1, (int) ($input['page'] ?? 1));
        $db = $this->db();
        $counts = $db->table('starttoo_used_items')->where('user_id', $viewer)->where('owner_hidden', false)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $q = $db->table('starttoo_used_items')->where('user_id', $viewer);
        $hiddenOnly ? $q->where('owner_hidden', true) : $q->where('status', $status)->where('owner_hidden', false);
        $rows = $q->orderByDesc('bumped_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();
        return [
            'items' => $this->formatMany($rows->take(self::PAGE), $viewer), 'has_more' => $rows->count() > self::PAGE,
            'counts' => ['selling' => (int) ($counts['selling'] ?? 0), 'reserved' => (int) ($counts['reserved'] ?? 0), 'sold' => (int) ($counts['sold'] ?? 0),
                'hidden' => (int) $db->table('starttoo_used_items')->where('user_id', $viewer)->where('owner_hidden', true)->count()],
        ];
    }

    // ── 키워드 알림 ──────────────────────────────

    public function keywords(int $viewer): array
    {
        $this->assertArtist($viewer);
        $rows = $this->db()->table('starttoo_used_keywords')->where('user_id', $viewer)->orderByDesc('id')->get();
        return ['items' => $rows->map(fn ($k) => [
            'id' => (int) $k->id, 'keyword' => $k->keyword, 'item_category' => $k->item_category, 'enabled' => (bool) $k->enabled,
        ])->all(), 'max' => self::MAX_KEYWORDS, 'push' => (bool) app(UserPreferences::class)->get($viewer)['values']['used']];
    }

    public function addKeyword(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        if (is_string($input['keyword'] ?? null)) $input['keyword'] = preg_replace('/\s+/u', ' ', trim($input['keyword']));
        if (Validator::make($input, [
            'keyword' => ['required', 'string', 'min:1', 'max:20', 'regex:/^[^%_\\\\]+$/u'],
            'item_category' => ['nullable', Rule::in(self::CATEGORIES)],
        ])->fails()) $this->fail(422, 'INVALID_USED_KEYWORD', '키워드는 1~20자로 적어주세요.');
        app(SearchWords::class)->assertClean(['키워드' => $input['keyword']]);
        $db = $this->db();
        $db->transaction(function () use ($db, $viewer, $input) {
            $db->table('starttoo_users')->where('id', $viewer)->lockForUpdate()->first();
            $exists = $db->table('starttoo_used_keywords')->where('user_id', $viewer)->where('keyword', $input['keyword'])
                ->where('item_category', $input['item_category'] ?? null)->exists();
            if ($exists) return;
            if ($db->table('starttoo_used_keywords')->where('user_id', $viewer)->count() >= self::MAX_KEYWORDS) {
                $this->fail(422, 'USED_KEYWORD_LIMIT', '키워드는 '.self::MAX_KEYWORDS.'개까지 등록할 수 있어요.');
            }
            $db->table('starttoo_used_keywords')->insert(['user_id' => $viewer, 'keyword' => $input['keyword'],
                'item_category' => $input['item_category'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
        return $this->keywords($viewer);
    }

    public function updateKeyword(int $viewer, int $id, array $input): array
    {
        $this->assertArtist($viewer);
        $enabled = filter_var($input['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->db()->table('starttoo_used_keywords')->where('id', $id)->where('user_id', $viewer)->update(['enabled' => $enabled, 'updated_at' => now()]);
        return $this->keywords($viewer);
    }

    public function deleteKeyword(int $viewer, int $id): array
    {
        $this->assertArtist($viewer);
        $this->db()->table('starttoo_used_keywords')->where('id', $id)->where('user_id', $viewer)->delete();
        return $this->keywords($viewer);
    }

    // ── 작가 승인 취소 ───────────────────────────

    /** 작가 승인이 취소되면 판매 글을 숨김(판매자 숨김)으로 바꾼다. 다시 승인돼도 판매자가 직접 연다. */
    public function hideForRevokedArtist(int $artist): int
    {
        return $this->db()->table('starttoo_used_items')->where('user_id', $artist)->where('owner_hidden', false)
            ->update(['owner_hidden' => true, 'updated_at' => now()]);
    }

    // ── 내부 ─────────────────────────────────────

    /** 목록에 나오는 글: 숨김 아님 · 판매자가 정상 승인 작가 · 차단 관계 아님 */
    public function listQuery(int $viewer)
    {
        $q = $this->db()->table('starttoo_used_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.user_id')
            ->where('i.moderation_hidden', false)->where('i.owner_hidden', false)->where('i.ban_hidden', false)
            ->where('u.status', 'active')->where('u.moderation_hidden', false)->where('u.artist_status', 'approved');
        app(Blocks::class)->filter($q, 'i.user_id', $viewer);
        return $q;
    }

    /** 볼 수 있는 글. 본인은 숨김이어도 본다. */
    public function visible(int $viewer, int $id): object
    {
        $item = $this->db()->table('starttoo_used_items')->where('id', $id)->first();
        if (!$item) $this->fail(404, 'USED_NOT_FOUND', '글을 찾을 수 없어요.');
        if ((int) $item->user_id !== $viewer && !$this->listQuery($viewer)->where('i.id', $id)->exists()) {
            $this->fail(404, 'USED_NOT_FOUND', '글을 찾을 수 없어요.');
        }
        return $item;
    }

    private function own(int $viewer, int $id): object
    {
        $item = $this->db()->table('starttoo_used_items')->where('id', $id)->first();
        if (!$item || (int) $item->user_id !== $viewer) $this->fail(404, 'USED_NOT_FOUND', '글을 찾을 수 없어요.');
        return $item;
    }

    private function validate(int $viewer, array $input, bool $creating): array
    {
        foreach (['title', 'content'] as $k) {
            if (is_string($input[$k] ?? null)) $input[$k] = trim($input[$k]);
        }
        if (($input['content'] ?? null) === '') $input['content'] = null;
        $regions = $this->regionIds();
        $v = Validator::make($input, [
            'request_key' => [$creating ? 'required' : 'nullable', 'uuid'],
            'title' => ['required', 'string', 'min:1', 'max:60'],
            'content' => ['nullable', 'string', 'max:2000'],
            'item_category' => ['required', Rule::in(self::CATEGORIES)],
            'condition' => ['required', Rule::in(self::CONDITIONS)],
            'price' => ['required', 'integer', 'min:0', 'max:'.self::MAX_PRICE],
            'offer' => ['sometimes', 'boolean'],
            'trade_method' => ['required', Rule::in(self::METHODS)],
            'region' => ['nullable', 'string', Rule::in($regions)],
            // 등록 화면 확인 체크 「올릴 수 없는 물품이 아님을 확인했어요」(등록할 때 필수)
            'agree' => [$creating ? 'accepted' : 'nullable'],
            'media_ids' => [$creating ? 'required' : 'sometimes', 'array', $creating ? 'min:1' : 'min:0', 'max:'.self::MAX_PHOTOS],
            'media_ids.*' => ['uuid', 'distinct'],
            'keep' => ['sometimes', 'array', 'max:'.self::MAX_PHOTOS],
            'keep.*' => ['integer', 'min:0'],
        ]);
        if ($v->fails()) {
            $errors = $v->errors();
            $message = match (true) {
                $errors->has('agree') => '올릴 수 없는 물품이 아님을 확인해주세요.',
                $errors->has('media_ids') => '사진을 1~'.self::MAX_PHOTOS.'장 넣어주세요.',
                $errors->has('title') => '제목을 1~60자로 적어주세요.',
                $errors->has('price') => '가격을 확인해주세요.',
                default => '글 내용을 확인해주세요.',
            };
            $this->fail(422, 'INVALID_USED', $message);
        }
        $in = $v->validated();
        $in['price'] = (int) $in['price'];
        // 나눔(0원) 글은 가격 제안을 받지 않는다
        $in['offer'] = $in['price'] > 0 && filter_var($in['offer'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // 직거래 지역: 직거래 · 둘 다일 때. 비우면 상점 지역, 상점 지역도 없으면 다시 묻는다.
        if ($in['trade_method'] === 'delivery') {
            $in['region'] = null;
        } else {
            $region = ($in['region'] ?? null) ?: $this->shopRegion($viewer);
            if (!$region || $region === 'all') $this->fail(422, 'INVALID_USED', '직거래 지역을 골라주세요.');
            $in['region'] = $region;
        }
        return $in;
    }

    private function regionIds(): array
    {
        return array_values(array_filter(array_column(app(Profiles::class)->options()['regions'], 'id'), fn ($id) => $id !== 'all'));
    }

    private function regionLabels(): array
    {
        static $labels = null;
        return $labels ??= array_column(app(Profiles::class)->options()['regions'], 'label', 'id');
    }

    /** 내 상점 지역(직거래 지역 · 지역 필터 기본값). 없거나 「전체」면 null. */
    public function shopRegion(int $viewer): ?string
    {
        $region = $this->db()->table('starttoo_shops')->where('user_id', $viewer)->value('region');
        return $region && $region !== 'all' ? (string) $region : null;
    }

    private function nextBumpAt(object $item): ?Carbon
    {
        if ((int) $item->bump_count < 1 || !$item->bumped_at) return null;
        return Carbon::parse($item->bumped_at)->addHours(self::BUMP_HOURS);
    }

    /** 새 글 키워드 알림: 제목 · 설명이 맞는 키워드를 켠 승인 작가(내 글 제외, 품목 지정이면 같은 품목만). 회원당 한 번. */
    private function keywordAlerts(object $item): void
    {
        if ($item->status !== 'selling') return;
        $text = mb_strtolower($item->title.' '.($item->content ?? ''));
        $rows = $this->db()->table('starttoo_used_keywords as k')->join('starttoo_users as u', 'u.id', '=', 'k.user_id')
            ->where('k.enabled', true)->where('k.user_id', '<>', $item->user_id)
            ->where('u.status', 'active')->where('u.artist_status', 'approved')
            ->where(fn ($w) => $w->whereNull('k.item_category')->orWhere('k.item_category', $item->item_category))
            ->whereRaw("? LIKE CONCAT('%', LOWER(k.keyword), '%')", [$text])
            ->orderBy('k.user_id')->limit(self::KEYWORD_FANOUT * 3)->get(['k.user_id', 'k.keyword']);
        $sent = [];
        $notifications = app(Notifications::class);
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            if (isset($sent[$uid])) continue;
            if (count($sent) >= self::KEYWORD_FANOUT) break;
            $sent[$uid] = true;
            $notifications->emit($uid, (int) $item->user_id, 'used_keyword', 'used', (string) $item->id, null, null, mb_substr($r->keyword, 0, 20));
        }
    }

    /** 관심 누른 작가에게 알림(used_price 가격 내림 · used_back 다시 판매 중). [$extra] 같은 글에 여러 번 보낼 수 있게. */
    private function notifyLikers(object $item, string $kind, string $extra): void
    {
        $users = $this->db()->table('starttoo_used_likes')->where('item_id', $item->id)->pluck('user_id');
        $notifications = app(Notifications::class);
        foreach ($users as $uid) {
            $notifications->emit((int) $uid, (int) $item->user_id, $kind, 'used', (string) $item->id, null, null, null, true, $extra);
        }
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

    private function formatMany(iterable $rows, int $viewer): array
    {
        $rows = collect($rows)->values();
        if ($rows->isEmpty()) return [];
        $db = $this->db();
        $sellerIds = $rows->pluck('user_id')->unique()->all();
        $ctx = [
            'users' => $db->table('starttoo_users')->whereIn('id', $sellerIds)->get(['id', 'nickname', 'avatar_path', 'artist_approved_at'])->keyBy('id')->all(),
            'shops' => $db->table('starttoo_shops')->whereIn('user_id', $sellerIds)->get(['user_id', 'studio_name', 'region'])->keyBy('user_id')->all(),
            'liked' => array_flip($db->table('starttoo_used_likes')->where('user_id', $viewer)->whereIn('item_id', $rows->pluck('id')->all())
                ->pluck('item_id')->map(fn ($v) => (int) $v)->all()),
        ];
        return $rows->map(fn ($r) => $this->format($r, $viewer, $ctx))->all();
    }

    public function format(object $i, int $viewer, ?array $ctx = null): array
    {
        $db = $this->db();
        $uid = (int) $i->user_id;
        $user = $ctx ? ($ctx['users'][$uid] ?? null) : $db->table('starttoo_users')->where('id', $uid)->first(['nickname', 'avatar_path', 'artist_approved_at']);
        $shop = $ctx ? ($ctx['shops'][$uid] ?? null) : $db->table('starttoo_shops')->where('user_id', $uid)->first(['studio_name', 'region']);
        $liked = $ctx ? isset($ctx['liked'][(int) $i->id])
            : $db->table('starttoo_used_likes')->where('item_id', $i->id)->where('user_id', $viewer)->exists();
        $urls = app(MediaUrls::class);
        $images = json_decode((string) $i->images, true) ?: [];
        $labels = $this->regionLabels();
        $mine = $uid === $viewer;
        $next = $this->nextBumpAt($i);
        $years = $user && $user->artist_approved_at ? max(1, (int) Carbon::parse($user->artist_approved_at)->diffInYears(now()) + 1) : null;
        return [
            'id' => (int) $i->id, 'title' => $i->title, 'content' => (string) ($i->content ?? ''),
            'images' => array_map(fn ($x) => $urls->url($x, 1200), $images),
            'thumbs' => array_map(fn ($x) => $urls->url($x, 600), $images),
            'item_category' => $i->item_category, 'condition' => $i->condition,
            'price' => (int) $i->price, 'offer' => (bool) $i->offer, 'trade_method' => $i->trade_method,
            'region' => $i->region, 'region_label' => $i->region ? ($labels[$i->region] ?? null) : null,
            'status' => $i->status, 'like_count' => (int) $i->like_count, 'chat_count' => (int) $i->chat_count,
            'view_count' => (int) $i->view_count, 'bump_count' => (int) $i->bump_count,
            'next_bump_at' => $mine && $next ? $next->toIso8601String() : null,
            'liked' => $liked, 'mine' => $mine,
            // 판매자에게만: 내가 숨김 · 운영자 숨김(사유 없이 「숨김됨」)
            'hidden' => $mine && (bool) $i->owner_hidden,
            'moderated' => $mine && (bool) $i->moderation_hidden,
            // 판매자에게만: 중고거래 이용 정지 동안 숨김(정지가 끝나면 다시 보인다)
            'ban_hidden' => $mine && (bool) ($i->ban_hidden ?? false),
            'seller' => [
                'id' => $uid, 'nickname' => $user->nickname ?? '', 'studio_name' => $shop->studio_name ?? null,
                'avatar_url' => $urls->url($user->avatar_path ?? null, 300),
                'region_label' => ($shop->region ?? null) ? ($labels[$shop->region] ?? null) : null,
                'artist_years' => $years,
            ],
            'edited' => Carbon::parse($i->updated_at)->gt(Carbon::parse($i->created_at)->addSeconds(5)),
            'bumped_at' => Carbon::parse($i->bumped_at ?? $i->created_at)->toIso8601String(),
            'created_at' => Carbon::parse($i->created_at)->toIso8601String(),
        ];
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
