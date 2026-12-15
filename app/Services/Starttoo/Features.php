<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * 특집(큐레이션) 1차 — 기획서 「STARTTOO 특집(큐레이션) 기획서」.
 * 특집 = 블록 쌓기. 작품 · 도안 · 무빙은 원본을 참조하고, 작가가 수락(accepted)한 항목만 앱에 보인다.
 * 원본을 숨기거나 지우면 조회 때 자동으로 빠진다(복사본이 없다).
 */
class Features
{
    public const KINDS = ['theme' => '테마', 'artist' => '작가', 'guide' => '가이드', 'region' => '지역'];

    /** 블록 종류: [이름, 최소, 최대, 담는 항목] — 담는 항목이 없으면 설정만 있는 블록 */
    public const BLOCKS = [
        'hero' => ['히어로', 0, 0, null],
        'text' => ['글', 0, 0, null],
        // 1명이면 앱이 한 작가를 크게 보여 준다(FEAT-02C)
        'artists' => ['작가 목록', 1, 12, 'artist'],
        // 1개면 앱이 작품 하나를 크게 보여 준다
        'works' => ['작품 그리드', 1, 30, 'artwork'],
        'stencils' => ['도안 (피팅 가능)', 2, 20, 'artwork'],
        'shorts' => ['무빙 줄', 2, 12, 'video'],
        'faq' => ['체크리스트 · FAQ', 0, 0, null],
        'button' => ['버튼', 0, 0, null],
        'related' => ['관련 특집', 0, 0, null],
    ];

    /** 관리자가 고르는 배치. 발견 캐러셀(discover)은 앱 1.1.0 부터 없어 고르지 않는다(이전 앱 요청은 받아 준다: ALL_PLACEMENTS) */
    public const PLACEMENTS = ['feed' => '홈 피드 카드'];
    public const ALL_PLACEMENTS = ['discover', 'feed'];

    public const INVITE_LABELS = ['pending' => '대기', 'accepted' => '수락', 'declined' => '거절', 'expired' => '빠짐', 'withdrawn' => '빠짐', 'dropped' => '빠짐'];

    /** 섭외 답변 기한(일) */
    private const DUE_DAYS = 5;

    private function db() { return app(ProjectDatabase::class)->database(); }

    // ───────────────────────── 앱(공개) ─────────────────────────

    /** 게시 중인 특집 조건(기간 안) */
    private function liveQuery()
    {
        return $this->db()->table('starttoo_features as f')->where('f.status', 'live')
            ->where(fn ($q) => $q->whereNull('f.starts_at')->orWhere('f.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('f.ends_at')->orWhere('f.ends_at', '>', now()));
    }

    /**
     * FEAT-01 목록 · 발견 캐러셀 · 홈 피드 카드.
     * placement 없음: live(게시 중 전체) + past(지난 특집 30개) / discover: 캐러셀 최대 5개(관리자 순서) / feed: 홈 피드 카드 후보
     */
    public function listing(?int $viewer, array $in): array
    {
        if (Validator::make($in, ['placement' => ['nullable', Rule::in(self::ALL_PLACEMENTS)]])->fails()) {
            $this->fail(422, 'INVALID_FEATURE_FILTER', '특집 조회 조건을 확인해주세요.');
        }
        $placement = $in['placement'] ?? null;
        $q = $this->liveQuery()->select('f.*');
        // 홈 피드 카드는 앱이 「오늘 게시된 특집」만 쓴다 → 최근 게시 순(캐러셀 순서로 자르면 새 특집이 10개 밖으로 밀린다)
        if ($placement === 'feed') $q->orderByDesc('f.published_at')->orderByDesc('f.id');
        else $q->orderByRaw('f.discover_order is null')->orderBy('f.discover_order')->orderByDesc('f.starts_at')->orderByDesc('f.id');
        if ($placement) $q->whereJsonContains('f.placements', $placement)->limit($placement === 'discover' ? 5 : 10);
        $live = $q->get();
        $past = $placement ? collect() : $this->db()->table('starttoo_features as f')->where('f.status', 'ended')
            ->orderByDesc('f.ends_at')->limit(30)->get(['f.*']);
        $counts = $this->counts([...$live->pluck('id'), ...$past->pluck('id')]);
        return ['live' => $live->map(fn ($f) => $this->card($f, $counts))->all(),
            'past' => $past->map(fn ($f) => $this->card($f, $counts))->all()];
    }

    /** 특집별 수락한 작가 수 · 작품 수 */
    private function counts(array $ids): array
    {
        if (!$ids) return [];
        $rows = $this->db()->table('starttoo_feature_items as i')
            ->join('starttoo_feature_invites as v', fn ($j) => $j->on('v.feature_id', '=', 'i.feature_id')->on('v.artist_id', '=', 'i.artist_id'))
            ->where('v.status', 'accepted')->whereIn('i.feature_id', $ids)
            ->groupBy('i.feature_id')
            ->selectRaw("i.feature_id, count(distinct i.artist_id) as artists, sum(case when i.item_type = 'artwork' then 1 else 0 end) as works")
            ->get();
        return $rows->keyBy('feature_id')->map(fn ($r) => ['artists' => (int) $r->artists, 'works' => (int) $r->works])->all();
    }

    public function card(object $f, array $counts = []): array
    {
        $c = $counts[$f->id] ?? ['artists' => 0, 'works' => 0];
        return [
            'slug' => $f->slug, 'kind' => $f->kind, 'kind_label' => self::KINDS[$f->kind] ?? $f->kind,
            'title' => $f->title, 'subtitle' => (string) $f->subtitle, 'badge' => $f->badge,
            'cover_url' => app(MediaUrls::class)->url($f->cover_path, 1080),
            'starts_at' => $f->starts_at ? Carbon::parse($f->starts_at)->toIso8601String() : null,
            'ends_at' => $f->ends_at ? Carbon::parse($f->ends_at)->toIso8601String() : null,
            // 실제로 게시된 시각(예약이면 시작 시각에 게시 중이 된 때). 홈 피드는 오늘 게시된 특집만 보여 준다
            'published_at' => ($f->published_at ?? null) ? Carbon::parse($f->published_at)->toIso8601String() : null,
            'period' => self::period($f), 'ended' => $f->status === 'ended',
            'artist_count' => $c['artists'], 'work_count' => $c['works'],
            'tags' => json_decode((string) $f->tags, true) ?: [],
        ];
    }

    /** 「12.1 – 12.28」 · 「상시」 · 「~ 12.28」 */
    public static function period(object $f): string
    {
        $fmt = fn ($at) => Carbon::parse($at)->timezone('Asia/Seoul')->format('n.j');
        if (!$f->ends_at) return '상시';
        if (!$f->starts_at) return '~ '.$fmt($f->ends_at);
        return $fmt($f->starts_at).' – '.$fmt($f->ends_at);
    }

    /** FEAT-02 상세. 게시 중 · 종료(링크로만 남은 보관) 특집만 연다. */
    public function detail(string $slug, ?int $viewer): array
    {
        $f = $this->db()->table('starttoo_features')->where('slug', $slug)->whereIn('status', ['live', 'ended'])->first();
        if (!$f || ($f->status === 'live' && $f->starts_at && Carbon::parse($f->starts_at)->isFuture())) {
            $this->fail(404, 'FEATURE_NOT_FOUND', '지금은 볼 수 없는 특집이에요.');
        }
        $counts = $this->counts([$f->id]);
        $saved = $viewer !== null && $this->db()->table('starttoo_feature_saves')->where('user_id', $viewer)->where('feature_id', $f->id)->exists();
        return ['feature' => [...$this->card($f, $counts), 'saved' => $saved], 'viewer_id' => $viewer, 'blocks' => $this->blocks($f, $viewer, true)];
    }

    /**
     * 블록과 보이는 항목. $public = true 면 작가가 수락한 항목 · 볼 수 있는 원본만, false(관리자 미리보기)면 대기 항목도 넣는다.
     */
    public function blocks(object $f, ?int $viewer, bool $public): array
    {
        $blocks = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $f->id)
            ->when($public, fn ($q) => $q->where('is_hidden', false))->orderBy('position')->orderBy('id')->get();
        $items = $this->db()->table('starttoo_feature_items as i')
            ->join('starttoo_users as u', 'u.id', '=', 'i.artist_id')
            ->leftJoin('starttoo_feature_invites as v', fn ($j) => $j->on('v.feature_id', '=', 'i.feature_id')->on('v.artist_id', '=', 'i.artist_id'))
            ->where('i.feature_id', $f->id)->where('u.status', 'active')->where('u.moderation_hidden', false)
            // 앱: 작가가 수락했고, 최종 보내기로 작가에게 보낸 항목만(담기만 한 항목은 미리보기에만)
            ->when($public, fn ($q) => $q->where('v.status', 'accepted')->where('i.staged', false))
            ->when(!$public, fn ($q) => $q->whereIn('v.status', ['pending', 'accepted']))
            ->orderBy('i.position')->orderBy('i.id')->get(['i.*', 'v.status as consent']);
        // 미리보기: 아직 보내지 않은 항목은 「대기」처럼 흐리게
        if (!$public) $items = $items->map(function ($i) { if ($i->staged) $i->consent = 'pending'; return $i; });
        if ($viewer !== null) {
            $blocked = app(Blocks::class)->filter($this->db()->table('starttoo_users as bu')->whereIn('bu.id', $items->pluck('artist_id')->unique()->all()), 'bu.id', $viewer)->pluck('bu.id')->all();
            $items = $items->whereIn('artist_id', $blocked)->values();
        }
        $byType = $items->groupBy('item_type');
        $artists = $this->artistCards($byType->get('artist', collect())->pluck('item_id')->map(fn ($v) => (int) $v)->unique()->all(), $viewer);
        $artworks = $this->artworkCards($byType->get('artwork', collect())->pluck('item_id')->unique()->all(), $viewer);
        $videos = $this->videoCards($byType->get('video', collect())->pluck('item_id')->unique()->all(), $viewer);
        $out = [];
        foreach ($blocks as $b) {
            $settings = json_decode((string) $b->settings, true) ?: [];
            $row = ['id' => (int) $b->id, 'type' => $b->type, 'title' => (string) ($settings['title'] ?? ''), 'hidden' => (bool) $b->is_hidden];
            $mine = $items->where('block_id', $b->id);
            switch ($b->type) {
                case 'hero': $row['badge'] = $f->badge; break;
                case 'text': $row['body'] = (string) ($settings['body'] ?? ''); break;
                case 'faq': $row['items'] = array_values(array_filter($settings['items'] ?? [], fn ($v) => is_array($v) && trim((string) ($v['q'] ?? '')) !== '')); break;
                case 'button':
                    $row += ['body' => (string) ($settings['body'] ?? ''), 'label' => (string) ($settings['label'] ?? '상담 요청하기'),
                        'action' => in_array($settings['action'] ?? 'consult', ['consult', 'features'], true) ? ($settings['action'] ?? 'consult') : 'consult'];
                    break;
                case 'artists':
                    $row['items'] = $mine->map(fn ($i) => isset($artists[(int) $i->item_id]) ? [...$artists[(int) $i->item_id], 'note' => $i->note, 'consent' => $i->consent] : null)->filter()->values()->all();
                    break;
                case 'works': case 'stencils':
                    $row['columns'] = (int) ($settings['columns'] ?? 2) === 3 ? 3 : 2;
                    $row['items'] = $mine->map(function ($i) use ($artworks, $b) {
                        $a = $artworks[$i->item_id] ?? null;
                        if (!$a || ($b->type === 'stencils' && $a['kind'] !== 'design')) return null;
                        return [...$a, 'consent' => $i->consent];
                    })->filter()->values()->all();
                    break;
                case 'shorts':
                    $row['items'] = $mine->map(fn ($i) => isset($videos[$i->item_id]) ? [...$videos[$i->item_id], 'consent' => $i->consent] : null)->filter()->values()->all();
                    break;
                case 'related':
                    $row['items'] = $this->related($f, $settings);
                    break;
            }
            if (isset($row['items']) && $row['items'] === [] && $public) continue;
            $out[] = $row;
        }
        return $out;
    }

    /** 작가 카드: 닉네임 · 아바타 · 지역 · 리뷰 · 대표 작품 3장 · 팔로우 여부 */
    private function artistCards(array $ids, ?int $viewer): array
    {
        if (!$ids) return [];
        $rows = $this->db()->table('starttoo_users as u')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'u.id')
            ->whereIn('u.id', $ids)->where('u.artist_status', 'approved')
            ->get(['u.id', 'u.nickname', 'u.avatar_path', 's.studio_name', 's.region', 's.area']);
        $regions = collect(app(Profiles::class)->options()['regions'])->keyBy('id');
        $reviews = $this->db()->table('starttoo_reviews')->whereIn('artist_id', $ids)->where('moderation_hidden', false)
            ->groupBy('artist_id')->selectRaw('artist_id, avg(rating) as avg, count(*) as n')->get()->keyBy('artist_id');
        $follows = $viewer === null ? collect() : $this->db()->table('starttoo_follows')->where('user_id', $viewer)->whereIn('target_user_id', $ids)->pluck('target_user_id')->flip();
        $works = app(Artworks::class)->feedQuery($viewer, 'public')->whereIn('a.user_id', $ids)
            ->orderByDesc('a.created_at')->limit(count($ids) * 12)->get(['a.id', 'a.user_id'])->groupBy('user_id')->map(fn ($g) => $g->take(3)->pluck('id')->all());
        $images = $this->firstImages($works->flatten()->all(), 500);
        // 공개 작품 수(작가 1명 카드의 「작품 48」)
        $workCounts = app(Artworks::class)->feedQuery($viewer, 'public')->whereIn('a.user_id', $ids)
            ->reorder()->groupBy('a.user_id')->select('a.user_id')->selectRaw('count(*) as n')->pluck('n', 'a.user_id');
        $out = [];
        foreach ($rows as $r) {
            $region = $r->region ? (string) str_replace(' 전체', '', $regions->get($r->region)['label'] ?? '') : '';
            $rv = $reviews->get($r->id);
            $out[(int) $r->id] = [
                'user_id' => (int) $r->id, 'nickname' => $r->nickname, 'studio_name' => $r->studio_name,
                'avatar_url' => app(MediaUrls::class)->url($r->avatar_path, 300),
                'place' => trim($region.' '.($r->area ?? '')),
                'rating' => $rv ? round((float) $rv->avg, 1) : null, 'review_count' => $rv ? (int) $rv->n : 0,
                'following' => $follows->has($r->id), 'work_count' => (int) ($workCounts[$r->id] ?? 0),
                'works' => array_values(array_filter(array_map(fn ($id) => isset($images[$id]) ? ['id' => $id, 'image_url' => $images[$id]] : null, $works->get($r->id, [])))),
            ];
        }
        return $out;
    }

    private function firstImages(array $artworkIds, int $width): array
    {
        if (!$artworkIds) return [];
        return $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $artworkIds)->orderBy('position')->get(['artwork_id', 'path'])
            ->groupBy('artwork_id')->map(fn ($g) => app(MediaUrls::class)->url($g->first()->path, $width))->all();
    }

    /** 작품 · 도안 카드(공개 · 숨기지 않은 원본만) */
    private function artworkCards(array $ids, ?int $viewer): array
    {
        if (!$ids) return [];
        $rows = app(Artworks::class)->feedQuery($viewer, 'public')->whereIn('a.id', $ids)->get();
        $images = $this->firstImages($rows->pluck('id')->all(), 500);
        return $rows->mapWithKeys(fn ($a) => [$a->id => [
            'id' => $a->id, 'kind' => $a->kind, 'title' => (string) $a->title,
            'image_url' => $images[$a->id] ?? null, 'artist_id' => (int) $a->user_id,
            'artist_name' => $a->author_nickname ?: $a->author_display_name,
            'price' => $a->price === null ? null : (int) $a->price,
        ]])->all();
    }

    /** 무빙 카드(게시된 영상만) */
    private function videoCards(array $ids, ?int $viewer): array
    {
        if (!$ids) return [];
        $rows = app(Videos::class)->feedBase($viewer)->whereIn('v.id', $ids)->get(['v.*', 'u.nickname']);
        return $rows->mapWithKeys(function ($v) {
            $payload = json_decode((string) $v->payload, true) ?: [];
            $caption = (string) ($v->target === 'artwork' ? ($payload['title'] ?? $payload['description'] ?? '') : ($payload['content'] ?? ''));
            return [$v->id => [
                'id' => $v->id, 'artist_id' => (int) $v->user_id, 'artist_name' => $v->nickname,
                'title' => Str::limit(trim(preg_replace('/\s+/u', ' ', $caption)), 40, '…'),
                'poster_url' => $v->poster_path ? app(MediaUrls::class)->url($v->poster_path, 500) : null,
                'duration_ms' => $v->duration_ms === null ? null : (int) $v->duration_ms,
            ]];
        })->all();
    }

    /** 관련 특집: 직접 고른 주소(settings.slugs) 또는 같은 종류 · 겹치는 태그의 게시 중 특집 2~4개 */
    private function related(object $f, array $settings): array
    {
        $q = $this->liveQuery()->where('f.id', '<>', $f->id)->select('f.*');
        $slugs = array_values(array_filter((array) ($settings['slugs'] ?? []), 'is_string'));
        if ($slugs) {
            $rows = $q->whereIn('f.slug', $slugs)->get()->sortBy(fn ($r) => array_search($r->slug, $slugs, true))->values();
        } else {
            $tags = json_decode((string) $f->tags, true) ?: [];
            $rows = $q->where(function ($w) use ($f, $tags) {
                $w->where('f.kind', $f->kind);
                foreach (array_slice($tags, 0, 5) as $tag) $w->orWhereJsonContains('f.tags', $tag);
            })->orderByDesc('f.starts_at')->limit(4)->get();
            if ($rows->count() < 2) {
                $more = $this->liveQuery()->where('f.id', '<>', $f->id)->whereNotIn('f.id', $rows->pluck('id'))->orderByDesc('f.starts_at')->limit(4 - $rows->count())->get(['f.*']);
                $rows = $rows->concat($more);
            }
        }
        $counts = $this->counts($rows->pluck('id')->all());
        return $rows->take(4)->map(fn ($r) => $this->card($r, $counts))->values()->all();
    }

    /** 특집 저장 · 저장 취소 */
    public function save(string $slug, int $viewer, bool $saved): array
    {
        $f = $this->db()->table('starttoo_features')->where('slug', $slug)->whereIn('status', ['live', 'ended'])->first();
        if (!$f) $this->fail(404, 'FEATURE_NOT_FOUND', '지금은 볼 수 없는 특집이에요.');
        if ($saved) {
            if ($this->db()->table('starttoo_feature_saves')->insertOrIgnore(['user_id' => $viewer, 'feature_id' => $f->id, 'created_at' => now()])) {
                $this->bump($f->id, 'saves');
            }
        } else {
            $this->db()->table('starttoo_feature_saves')->where('user_id', $viewer)->where('feature_id', $f->id)->delete();
        }
        return ['saved' => $saved];
    }

    public const EVENT_TYPES = ['view', 'complete', 'click', 'shop', 'fit', 'share'];
    public const SOURCES = ['discover', 'feed', 'list', 'push', 'link', 'related', 'studio'];

    /** 조회 · 끝까지 · 블록 클릭 · 상점 방문 · 피팅 · 공유(앱이 모아서 보낸다) */
    public function events(string $slug, ?int $viewer, string $deviceKey, array $in): array
    {
        if (Validator::make($in, [
            'events' => ['required', 'array', 'max:50'],
            'events.*.type' => ['required', Rule::in(self::EVENT_TYPES)],
            'events.*.block' => ['nullable', Rule::in(array_keys(self::BLOCKS))],
            'events.*.source' => ['nullable', Rule::in(self::SOURCES)],
        ])->fails()) $this->fail(422, 'INVALID_FEATURE_EVENTS', '기록 형식을 확인해주세요.');
        $f = $this->db()->table('starttoo_features')->where('slug', $slug)->whereIn('status', ['live', 'ended'])->first(['id']);
        if (!$f) return ['accepted' => 0];
        $day = now('Asia/Seoul')->toDateString();
        $key = $viewer !== null ? 'u:'.$viewer : 'd:'.substr(hash('sha256', $deviceKey), 0, 40);
        $n = 0;
        foreach ($in['events'] as $e) {
            $n++;
            switch ($e['type']) {
                case 'view':
                    $this->db()->table('starttoo_feature_views')->insertOrIgnore(['feature_id' => $f->id, 'day' => $day, 'viewer_key' => $key,
                        'user_id' => $viewer, 'source' => $e['source'] ?? null, 'created_at' => now()]);
                    $this->bump($f->id, 'views');
                    break;
                case 'complete':
                    $changed = $this->db()->table('starttoo_feature_views')->where('feature_id', $f->id)->where('day', $day)
                        ->where('viewer_key', $key)->where('completed', false)->update(['completed' => true]);
                    if ($changed) $this->bump($f->id, 'completes');
                    break;
                case 'click':
                    if (!empty($e['block'])) $this->click($f->id, $e['block']);
                    break;
                case 'shop': $this->bump($f->id, 'shop_visits'); break;
                case 'fit': $this->bump($f->id, 'fittings'); break;
                case 'share': $this->bump($f->id, 'shares'); break;
            }
        }
        return ['accepted' => $n];
    }

    private function bump(int $featureId, string $column): void
    {
        $day = now('Asia/Seoul')->toDateString();
        $t = $this->db()->table('starttoo_feature_stats_daily');
        $t->insertOrIgnore(['feature_id' => $featureId, 'day' => $day]);
        $this->db()->table('starttoo_feature_stats_daily')->where('feature_id', $featureId)->where('day', $day)->increment($column);
    }

    private function click(int $featureId, string $block): void
    {
        $day = now('Asia/Seoul')->toDateString();
        $this->db()->table('starttoo_feature_stats_daily')->insertOrIgnore(['feature_id' => $featureId, 'day' => $day]);
        // $block 은 BLOCKS 키로 검증된 값만 들어온다
        $path = '$.'.$block;
        $this->db()->table('starttoo_feature_stats_daily')->where('feature_id', $featureId)->where('day', $day)->update([
            'block_clicks' => DB::raw("JSON_SET(COALESCE(block_clicks, JSON_OBJECT()), '{$path}', COALESCE(JSON_EXTRACT(block_clicks, '{$path}'), 0) + 1)"),
        ]);
    }

    // ───────────────────────── 작가(스튜디오) 섭외 ─────────────────────────

    /** 2-14 특집 제안: 답할 섭외 + 최근 30일 안에 답한 섭외 */
    public function invites(int $artist): array
    {
        $rows = $this->db()->table('starttoo_feature_invites as v')->join('starttoo_features as f', 'f.id', '=', 'v.feature_id')
            ->where('v.artist_id', $artist)->whereNotNull('v.sent_at')->where('f.status', '<>', 'ended')
            ->where(fn ($w) => $w->where('v.status', 'pending')->orWhere('v.updated_at', '>=', now()->subDays(30)))
            ->whereNotIn('v.status', ['dropped'])
            ->orderByRaw("v.status = 'pending' desc")->orderByDesc('v.sent_at')->limit(20)
            ->get(['v.*', 'f.slug', 'f.kind', 'f.title', 'f.subtitle', 'f.badge', 'f.cover_path', 'f.status as feature_status',
                'f.starts_at', 'f.ends_at', 'f.placements', 'f.tags']);
        return ['items' => $rows->map(fn ($v) => $this->inviteView($v))->all()];
    }

    private function inviteView(object $v): array
    {
        $items = $this->db()->table('starttoo_feature_items as i')->join('starttoo_feature_blocks as b', 'b.id', '=', 'i.block_id')
            ->where('i.feature_id', $v->feature_id)->where('i.artist_id', $v->artist_id)->where('i.staged', false) // 보낸 항목만
            ->orderBy('b.position')->orderBy('i.position')
            ->get(['i.item_type', 'i.item_id', 'b.type as block']);
        $artworks = $this->artworkCards($items->where('item_type', 'artwork')->pluck('item_id')->all(), null);
        $videos = $this->videoCards($items->where('item_type', 'video')->pluck('item_id')->all(), null);
        $placements = json_decode((string) $v->placements, true) ?: [];
        $f = (object) ['starts_at' => $v->starts_at, 'ends_at' => $v->ends_at];
        $due = $v->due_at ? Carbon::parse($v->due_at) : null;
        return [
            'id' => (int) $v->id, 'status' => $v->status, 'sns' => (bool) $v->sns, 'message' => (string) $v->message,
            'due_at' => $due?->toIso8601String(), 'can_answer' => $v->status === 'pending' && (!$due || $due->isFuture()),
            'feature' => ['slug' => $v->slug, 'kind' => $v->kind, 'kind_label' => self::KINDS[$v->kind] ?? $v->kind, 'title' => $v->title,
                'subtitle' => (string) $v->subtitle, 'cover_url' => app(MediaUrls::class)->url($v->cover_path, 600),
                'period' => self::period($f), 'live' => $v->feature_status === 'live',
                'starts_at' => $v->starts_at ? Carbon::parse($v->starts_at)->toIso8601String() : null,
                'ends_at' => $v->ends_at ? Carbon::parse($v->ends_at)->toIso8601String() : null,
                // 앱(2-14) 문구: 「발견 상단 · 홈 피드」
                'placements' => array_values(array_map(fn ($p) => ['discover' => '발견 상단', 'feed' => '홈 피드'][$p] ?? $p, $placements))],
            'artist_included' => $items->contains('item_type', 'artist'),
            'artworks' => $items->where('item_type', 'artwork')->map(fn ($i) => isset($artworks[$i->item_id]) ? [...$artworks[$i->item_id], 'block' => $i->block] : null)->filter()->values()->all(),
            'videos' => $items->where('item_type', 'video')->map(fn ($i) => $videos[$i->item_id] ?? null)->filter()->values()->all(),
        ];
    }

    /** 섭외 답하기: accept(작품 바꾸기 · SNS 동의) · decline · withdraw(수락 뒤 특집에서 빼기) */
    public function respond(int $artist, int $id, array $in): array
    {
        if (Validator::make($in, [
            'action' => ['required', Rule::in(['accept', 'decline', 'withdraw'])],
            'sns' => ['nullable', 'boolean'],
            'artworks' => ['nullable', 'array', 'max:12'], 'artworks.*' => ['uuid'],
        ])->fails()) $this->fail(422, 'INVALID_FEATURE_INVITE', '답변 내용을 확인해주세요.');
        return $this->db()->transaction(function () use ($artist, $id, $in) {
            $v = $this->db()->table('starttoo_feature_invites')->where('id', $id)->where('artist_id', $artist)->whereNotNull('sent_at')->lockForUpdate()->first();
            if (!$v) $this->fail(404, 'FEATURE_INVITE_NOT_FOUND', '더 이상 답할 수 없는 제안이에요.');
            $feature = $this->db()->table('starttoo_features')->where('id', $v->feature_id)->first();
            if (!$feature || $feature->status === 'ended') $this->fail(409, 'FEATURE_ENDED', '이미 끝난 특집이에요.');
            $action = $in['action'];
            $overdue = $v->due_at && Carbon::parse($v->due_at)->isPast();
            if ($action === 'accept') {
                // 거절한 뒤에도 기한 안이면 「다시 생각하기」로 수락할 수 있다(디자인 2-14)
                if (!in_array($v->status, ['pending', 'declined'], true) || $overdue) $this->fail(409, 'FEATURE_INVITE_CLOSED', '답변 기한이 지났거나 이미 답한 제안이에요.');
                if (isset($in['artworks'])) $this->swapArtworks($v, $in['artworks']);
                $this->db()->table('starttoo_feature_invites')->where('id', $v->id)->update(['status' => 'accepted', 'sns' => (bool) ($in['sns'] ?? false),
                    'responded_at' => now(), 'updated_at' => now()]);
            } elseif ($action === 'decline') {
                if ($v->status !== 'pending' || $overdue) $this->fail(409, 'FEATURE_INVITE_CLOSED', '답변 기한이 지났거나 이미 답한 제안이에요.');
                $this->db()->table('starttoo_feature_invites')->where('id', $v->id)->update(['status' => 'declined', 'responded_at' => now(), 'updated_at' => now()]);
            } else {
                if ($v->status !== 'accepted') $this->fail(409, 'FEATURE_INVITE_CLOSED', '수락한 특집만 뺄 수 있어요.');
                $this->db()->table('starttoo_feature_invites')->where('id', $v->id)->update(['status' => 'withdrawn', 'responded_at' => now(), 'updated_at' => now()]);
            }
            Cache::forget('starttoo:admin:feature-alerts');
            $fresh = $this->db()->table('starttoo_feature_invites as v')->join('starttoo_features as f', 'f.id', '=', 'v.feature_id')->where('v.id', $v->id)
                ->first(['v.*', 'f.slug', 'f.kind', 'f.title', 'f.subtitle', 'f.badge', 'f.cover_path', 'f.status as feature_status', 'f.starts_at', 'f.ends_at', 'f.placements', 'f.tags']);
            return $this->inviteView($fresh);
        });
    }

    /** 작가가 「작품 바꾸기」로 고른 작품만 남긴다. 새로 고른 작품은 같은 종류 블록(도안 → 도안 블록)에 넣는다. */
    private function swapArtworks(object $v, array $ids): void
    {
        $ids = array_values(array_unique($ids));
        $current = $this->db()->table('starttoo_feature_items as i')->join('starttoo_feature_blocks as b', 'b.id', '=', 'i.block_id')
            ->where('i.feature_id', $v->feature_id)->where('i.artist_id', $v->artist_id)->where('i.item_type', 'artwork')
            ->where('i.staged', false) // 작가에게 보낸 작품만 바꾼다(보내기 전 항목은 그대로)
            ->get(['i.id', 'i.item_id', 'i.block_id', 'b.type']);
        if ($current->isEmpty()) return; // 작가 카드만 담긴 제안은 바꿀 작품이 없다
        if (!$ids) $this->fail(422, 'FEATURE_INVITE_EMPTY', '작품을 1개 이상 골라주세요.');
        $valid = app(Artworks::class)->feedQuery(null, 'public')->where('a.user_id', $v->artist_id)->whereIn('a.id', $ids)->get(['a.id', 'a.kind'])->keyBy('id');
        if ($valid->count() !== count($ids)) $this->fail(422, 'FEATURE_INVITE_ARTWORK', '고를 수 없는 작품이 있어요. 공개 작품만 고를 수 있어요.');
        $this->db()->table('starttoo_feature_items')->whereIn('id', $current->whereNotIn('item_id', $ids)->pluck('id'))->delete();
        $blocks = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $v->feature_id)->whereIn('type', ['works', 'stencils'])->orderBy('position')->get(['id', 'type']);
        foreach ($ids as $artworkId) {
            if ($current->contains('item_id', $artworkId)) continue;
            $kind = $valid[$artworkId]->kind;
            $block = $current->firstWhere('type', $kind === 'design' ? 'stencils' : 'works')
                ?? $blocks->firstWhere('type', $kind === 'design' ? 'stencils' : 'works') ?? $blocks->firstWhere('type', 'works');
            if (!$block) continue;
            $blockId = $block->block_id ?? $block->id;
            $this->db()->table('starttoo_feature_items')->insertOrIgnore(['feature_id' => $v->feature_id, 'block_id' => $blockId, 'item_type' => 'artwork',
                'item_id' => $artworkId, 'artist_id' => $v->artist_id,
                'position' => (int) $this->db()->table('starttoo_feature_items')->where('block_id', $blockId)->max('position') + 1,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    // ───────────────────────── 운영 콘솔(M-23) ─────────────────────────

    /** 새 특집: 기본 블록(히어로 · 글 · 작가 · 작품 · 버튼 · 관련 특집)과 함께 만든다 */
    public function create(array $in, ?int $adminId): int
    {
        $v = $this->validMeta($in, null);
        return $this->db()->transaction(function () use ($v, $adminId) {
            $id = $this->db()->table('starttoo_features')->insertGetId([...$v, 'status' => 'draft', 'created_by' => $adminId,
                'placements' => json_encode(['feed']), 'created_at' => now(), 'updated_at' => now()]);
            $defaults = ['hero' => [], 'text' => ['body' => ''], 'artists' => ['title' => '이번 특집의 작가'], 'works' => ['title' => '작품', 'columns' => 2],
                'button' => ['title' => '마음에 드는 작가가 있나요?', 'body' => '작품을 고르고 바로 상담을 남겨보세요.', 'label' => '상담 요청하기', 'action' => 'consult'],
                'related' => ['title' => '다른 특집']];
            $p = 0;
            foreach ($defaults as $type => $settings) {
                $this->db()->table('starttoo_feature_blocks')->insert(['feature_id' => $id, 'position' => $p++, 'type' => $type,
                    'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
            }
            return $id;
        });
    }

    /** 제목 · 주소 · 종류(새로 만들 때) / + 소개 · 보조 표시 · 태그 · 기간 · 노출 위치(편집) */
    private function validMeta(array $in, ?object $before): array
    {
        $in['slug'] = Str::lower(trim((string) ($in['slug'] ?? '')));
        $rules = [
            'title' => ['required', 'string', 'max:60'],
            'slug' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
        ];
        if ($before) $rules += [
            'subtitle' => ['nullable', 'string', 'max:120'], 'badge' => ['nullable', 'string', 'max:20'],
            'tags' => ['nullable', 'string', 'max:200'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'placements' => ['nullable', 'array'], 'placements.*' => [Rule::in(array_keys(self::PLACEMENTS))], // 관리자 저장은 지금 쓰는 자리만(조회는 ALL_PLACEMENTS)
        ];
        $validator = Validator::make($in, $rules, [
            'slug.regex' => '주소는 영문 소문자 · 숫자 · 하이픈(-)으로 써주세요.', 'slug.unique' => '이미 쓰는 주소예요.',
            'ends_at.after' => '끝나는 날은 시작일 뒤여야 해요.',
        ], ['title' => '제목', 'slug' => '주소', 'kind' => '종류', 'subtitle' => '한 줄 소개', 'starts_at' => '시작일', 'ends_at' => '끝나는 날']);
        if ($validator->fails()) throw new \InvalidArgumentException($validator->errors()->first());
        if ($this->db()->table('starttoo_features')->where('slug', $in['slug'])->when($before, fn ($q) => $q->where('id', '<>', $before->id))->exists()) {
            throw new \InvalidArgumentException('이미 쓰는 주소예요.');
        }
        $out =['title' => trim($in['title']), 'slug' => $in['slug'], 'kind' => $in['kind']];
        if ($before) {
            preg_match_all('/#?([\p{L}\p{N}_]{1,20})/u', (string) ($in['tags'] ?? ''), $m);
            $out += [
                'subtitle' => trim((string) ($in['subtitle'] ?? '')), 'badge' => trim((string) ($in['badge'] ?? '')) ?: null,
                'tags' => json_encode(array_values(array_unique(array_slice($m[1], 0, 10))), JSON_UNESCAPED_UNICODE),
                // 앱 시간대(Asia/Seoul) 그대로 저장한다(다른 테이블 · now() 와 같은 기준)
                'starts_at' => !empty($in['starts_at']) ? Carbon::parse($in['starts_at'], 'Asia/Seoul') : null,
                'ends_at' => !empty($in['ends_at']) ? Carbon::parse($in['ends_at'], 'Asia/Seoul') : null,
                'placements' => json_encode(array_values(array_unique($in['placements'] ?? []))),
            ];
        }
        return $out;
    }

    /**
     * 특집 정보 저장. 끝난 특집의 끝나는 날을 비우거나(상시) 앞날로 바꾸면 다시 연다:
     * 한 번 게시됐던 특집은 바로 「게시 중」(시작일이 앞날이면 「예약」), 게시된 적 없으면 「기획」.
     * @return string|null 다시 열었으면 새 상태(live · scheduled · draft)
     */
    public function saveMeta(int $id, array $in, ?string $coverBytes): ?string
    {
        $before = $this->find($id);
        $values = $this->validMeta($in, $before);
        if ($coverBytes !== null && $coverBytes !== '') {
            try { $values['cover_path'] = app(ArtworkPhotos::class)->storeBytes($coverBytes); }
            catch (\Throwable $e) { throw new \InvalidArgumentException('대표 이미지를 처리하지 못했어요. 다른 이미지로 다시 시도해주세요.'); }
        }
        $reopened = null;
        $endsLater = $values['ends_at'] === null || $values['ends_at']->isFuture();
        if ($before->status === 'ended' && $endsLater) {
            $reopened = !$before->published_at ? 'draft'
                : ($values['starts_at'] && $values['starts_at']->isFuture() ? 'scheduled' : 'live');
            $values['status'] = $reopened;
        }
        $this->db()->table('starttoo_features')->where('id', $id)->update([...$values, 'updated_at' => now()]);
        if ($reopened) Cache::forget('starttoo:admin:feature-alerts');
        return $reopened;
    }

    public function find(int $id): object
    {
        $f = $this->db()->table('starttoo_features')->where('id', $id)->first();
        if (!$f) throw new \InvalidArgumentException('특집을 찾지 못했어요.');
        return $f;
    }

    public function block(int $blockId): object
    {
        $b = $this->db()->table('starttoo_feature_blocks')->where('id', $blockId)->first();
        if (!$b) throw new \InvalidArgumentException('블록을 찾지 못했어요.');
        return $b;
    }

    public function addBlock(int $featureId, string $type): int
    {
        if (!isset(self::BLOCKS[$type])) throw new \InvalidArgumentException('블록 종류를 확인해주세요.');
        $this->find($featureId);
        if (in_array($type, ['hero', 'related'], true) && $this->db()->table('starttoo_feature_blocks')->where('feature_id', $featureId)->where('type', $type)->exists()) {
            throw new \InvalidArgumentException(self::BLOCKS[$type][0].' 블록은 하나만 둘 수 있어요.');
        }
        $titles = ['artists' => '이번 특집의 작가', 'works' => '작품', 'stencils' => '내 몸에 대보기 좋은 도안', 'shorts' => '무빙으로 보는 작업실', 'faq' => '자주 묻는 질문', 'related' => '다른 특집'];
        $settings = ['title' => $titles[$type] ?? ''];
        if ($type === 'button') $settings += ['label' => '상담 요청하기', 'action' => 'consult'];
        return $this->db()->table('starttoo_feature_blocks')->insertGetId(['feature_id' => $featureId, 'type' => $type,
            'position' => (int) $this->db()->table('starttoo_feature_blocks')->where('feature_id', $featureId)->max('position') + 1,
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function moveBlock(int $blockId, int $dir): void
    {
        $b = $this->block($blockId);
        $rows = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $b->feature_id)->orderBy('position')->orderBy('id')->pluck('id')->all();
        $i = array_search($b->id, $rows);
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($j < 0 || $j >= count($rows)) return;
        [$rows[$i], $rows[$j]] = [$rows[$j], $rows[$i]];
        foreach ($rows as $p => $id) $this->db()->table('starttoo_feature_blocks')->where('id', $id)->update(['position' => $p]);
    }

    public function toggleBlock(int $blockId): bool
    {
        $b = $this->block($blockId);
        $this->db()->table('starttoo_feature_blocks')->where('id', $b->id)->update(['is_hidden' => !$b->is_hidden, 'updated_at' => now()]);
        return !$b->is_hidden;
    }

    public function deleteBlock(int $blockId): void
    {
        $b = $this->block($blockId);
        if ($b->type === 'hero') throw new \InvalidArgumentException('히어로 블록은 지울 수 없어요. 숨기기를 써주세요.');
        $this->db()->transaction(function () use ($b) {
            $artists = $this->db()->table('starttoo_feature_items')->where('block_id', $b->id)->pluck('artist_id')->unique()->all();
            $this->db()->table('starttoo_feature_blocks')->where('id', $b->id)->delete();
            $this->cleanupInvites($b->feature_id, $artists);
        });
    }

    /** 블록 설정: 제목 · 본문 · 버튼 문구 · 연결 · 열 수 · FAQ · 관련 특집 주소 */
    public function saveBlock(int $blockId, array $in): void
    {
        $b = $this->block($blockId);
        $s = json_decode((string) $b->settings, true) ?: [];
        $text = fn ($key, $max) => mb_substr(trim(str_replace("\r\n", "\n", (string) ($in[$key] ?? ''))), 0, $max);
        if (array_key_exists('title', $in)) $s['title'] = $text('title', 40);
        switch ($b->type) {
            case 'text': $s['body'] = $text('body', 4000); break;
            case 'button':
                $s['body'] = $text('body', 200); $s['label'] = $text('label', 20) ?: '상담 요청하기';
                $s['action'] = in_array($in['action'] ?? '', ['consult', 'features'], true) ? $in['action'] : 'consult';
                break;
            case 'works': case 'stencils': $s['columns'] = (int) ($in['columns'] ?? 2) === 3 ? 3 : 2; break;
            case 'faq':
                // 한 줄에 「질문 | 답」
                $s['items'] = [];
                foreach (preg_split('/\n+/', $text('faq', 4000)) as $line) {
                    [$q, $a] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
                    if ($q !== '') $s['items'][] = ['q' => mb_substr($q, 0, 100), 'a' => mb_substr($a, 0, 600)];
                }
                $s['items'] = array_slice($s['items'], 0, 12);
                break;
            case 'related':
                preg_match_all('/[a-z0-9]+(?:-[a-z0-9]+)*/', Str::lower($text('slugs', 300)), $m);
                $s['slugs'] = array_slice(array_values(array_unique($m[0])), 0, 4);
                break;
        }
        $this->db()->table('starttoo_feature_blocks')->where('id', $b->id)->update(['settings' => json_encode($s, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
    }

    /** 블록에 담을 후보 검색(작가 · 작품 · 도안 · 무빙) */
    public function candidates(object $block, string $q): array
    {
        $type = self::BLOCKS[$block->type][3] ?? null;
        if (!$type) return [];
        $q = trim($q);
        $like = '%'.addcslashes($q, '\\%_').'%';
        $taken = $this->db()->table('starttoo_feature_items')->where('block_id', $block->id)->pluck('item_id')->all();
        if ($type === 'artist') {
            $rows = $this->db()->table('starttoo_users as u')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'u.id')
                ->where('u.artist_status', 'approved')->where('u.status', 'active')->where('u.moderation_hidden', false)
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('u.nickname', 'like', $like)->orWhere('s.studio_name', 'like', $like)
                    ->orWhere('u.id', ctype_digit($q) ? (int) $q : 0)))
                ->whereNotIn('u.id', array_map('intval', $taken))->orderByDesc('u.id')->limit(10)
                ->get(['u.id', 'u.nickname', 'u.avatar_path', 's.studio_name', 's.region']);
            return $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => $r->nickname.($r->studio_name ? ' · '.$r->studio_name : ''),
                'sub' => '회원 '.$r->id, 'image' => app(MediaUrls::class)->url($r->avatar_path, 120), 'round' => true])->all();
        }
        if ($type === 'artwork') {
            $rows = app(Artworks::class)->feedQuery(null, 'public')->where('u.artist_status', 'approved')
                ->when($block->type === 'stencils', fn ($w) => $w->where('a.kind', 'design'))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('a.title', 'like', $like)->orWhere('a.description', 'like', $like)
                    ->orWhere('u.nickname', 'like', $like)))
                ->whereNotIn('a.id', $taken)->orderByDesc('a.created_at')->limit(12)->get();
            $images = $this->firstImages($rows->pluck('id')->all(), 160);
            return $rows->map(fn ($a) => ['id' => $a->id, 'name' => ($a->title ?: ($a->kind === 'design' ? '도안' : '작품')),
                'sub' => $a->author_nickname.' · '.($a->kind === 'design' ? '도안' : '작품'), 'image' => $images[$a->id] ?? null, 'round' => false])->all();
        }
        $rows = app(Videos::class)->feedBase(null)->where('u.artist_status', 'approved')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('u.nickname', 'like', $like)->orWhere('v.payload', 'like', $like)))
            ->whereNotIn('v.id', $taken)->orderByDesc('v.published_at')->limit(10)->get(['v.*', 'u.nickname']);
        $cards = $this->videoCards($rows->pluck('id')->all(), null);
        return $rows->map(fn ($v) => ['id' => $v->id, 'name' => ($cards[$v->id]['title'] ?? '') ?: '무빙',
            'sub' => $v->nickname.' · '.gmdate('i:s', intdiv((int) $v->duration_ms, 1000)), 'image' => $cards[$v->id]['poster_url'] ?? null, 'round' => false])->all();
    }

    /** 블록에 담기. 작가에게는 바로 보내지 않는다(「보내기 전」) — 다 담은 뒤 최종 보내기(sendInvites)로 작가별로 모아 보낸다. */
    public function addItem(int $blockId, string $itemId, ?string $message): void
    {
        $b = $this->block($blockId);
        $type = self::BLOCKS[$b->type][3] ?? null;
        if (!$type) throw new \InvalidArgumentException('이 블록에는 항목을 담을 수 없어요.');
        $max = self::BLOCKS[$b->type][2];
        if ($this->db()->table('starttoo_feature_items')->where('block_id', $b->id)->count() >= $max) {
            throw new \InvalidArgumentException(self::BLOCKS[$b->type][0]." 블록은 {$max}개까지 담을 수 있어요.");
        }
        $artist = match ($type) {
            'artist' => $this->db()->table('starttoo_users')->where('id', (int) $itemId)->where('artist_status', 'approved')->where('status', 'active')->value('id'),
            // feedQuery 는 이미 select 가 있어 value() 가 첫 칸(작품 id)을 돌려준다 → 줄을 받아 작가 번호를 읽는다
            'artwork' => app(Artworks::class)->feedQuery(null, 'public')->where('a.id', $itemId)
                ->when($b->type === 'stencils', fn ($w) => $w->where('a.kind', 'design'))->first()?->user_id,
            'video' => app(Videos::class)->feedBase(null)->where('v.id', $itemId)->first(['v.user_id'])?->user_id,
        };
        if (!$artist) throw new \InvalidArgumentException('담을 수 없는 항목이에요(비공개 · 숨김 · 삭제).');
        $f = $this->find($b->feature_id);
        if ($f->status === 'ended') throw new \InvalidArgumentException('끝난 특집에는 담을 수 없어요.');
        $this->db()->transaction(function () use ($b, $type, $itemId, $artist, $f, $message) {
            $this->db()->table('starttoo_feature_items')->insertOrIgnore(['feature_id' => $b->feature_id, 'block_id' => $b->id, 'item_type' => $type,
                'item_id' => (string) $itemId, 'artist_id' => (int) $artist, 'staged' => true,
                'position' => (int) $this->db()->table('starttoo_feature_items')->where('block_id', $b->id)->max('position') + 1,
                'created_at' => now(), 'updated_at' => now()]);
            $this->stage($f, (int) $artist, $message);
        });
    }

    /**
     * 보낼 목록에 넣기(알림 없음). 처음 담는 작가는 보내기 전 제안(sent_at 없음)을 만들고,
     * 이미 보낸 제안이면 다음 최종 보내기 때 다시 보내도록 표시한다(그때까지 지금 상태 · 앱 노출은 그대로).
     */
    private function stage(object $f, int $artist, ?string $message): void
    {
        $v = $this->db()->table('starttoo_feature_invites')->where('feature_id', $f->id)->where('artist_id', $artist)->lockForUpdate()->first();
        $values = ['updated_at' => now()];
        if ($message !== null && trim($message) !== '') $values['message'] = mb_substr(trim($message), 0, 500);
        if (!$v) {
            $this->db()->table('starttoo_feature_invites')->insert([...$values, 'feature_id' => $f->id, 'artist_id' => $artist,
                'status' => 'pending', 'sent_at' => null, 'due_at' => null, 'created_at' => now()]);
            return;
        }
        // 빠졌던 작가(거절 · 기한 지남 · 운영자가 뺌)를 다시 담았는데 아직 보내기 전이면 보낼 대기로 돌린다
        if (!$v->sent_at) $values['status'] = 'pending';
        else $values['needs_send'] = true;
        $this->db()->table('starttoo_feature_invites')->where('id', $v->id)->update($values);
    }

    /** 최종 보내기 대상: 처음 보낼 제안(보내기 전 · 대기) + 다시 보낼 제안 */
    private function sendTargets(int $featureId)
    {
        return $this->db()->table('starttoo_feature_invites')->where('feature_id', $featureId)
            ->where(fn ($w) => $w->where(fn ($x) => $x->whereNull('sent_at')->where('status', 'pending'))->orWhere('needs_send', true))
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('starttoo_feature_items as i')
                ->whereColumn('i.feature_id', 'starttoo_feature_invites.feature_id')->whereColumn('i.artist_id', 'starttoo_feature_invites.artist_id'));
    }

    /** 최종 보내기를 기다리는 작가 수 */
    public function unsentCount(int $featureId): int
    {
        return $this->sendTargets($featureId)->count();
    }

    /**
     * 최종 보내기: 담아 둔 항목을 작가별로 모아 특집 제안 1건씩 보낸다(알림 1번).
     * 보낸 제안은 대기 · 새 답변 기한, 담아 둔 항목은 작가 화면에 보인다. 이미 수락했던 작가도 새 항목이 생겼으면 다시 동의를 받는다.
     * $message: 비우지 않으면 이번에 보내는 모든 작가의 제안 메시지로 쓴다.
     * @return int 보낸 작가 수
     */
    public function sendInvites(int $featureId, ?string $message = null): int
    {
        $f = $this->find($featureId);
        if ($f->status === 'ended') throw new \InvalidArgumentException('끝난 특집은 제안을 보낼 수 없어요.');
        // 샘플 특집(starttoo:features-sample)은 실제 작가 계정을 쓰므로 알림을 보내지 않는다
        if (str_starts_with((string) $f->slug, 'sample-')) throw new \InvalidArgumentException('샘플 특집은 작가에게 제안을 보내지 않아요.');
        $sent =$this->db()->transaction(function () use ($f, $message) {
            $targets = $this->sendTargets($f->id)->lockForUpdate()->get();
            $values = ['status' => 'pending', 'due_at' => $this->dueAt($f), 'sent_at' => now(), 'needs_send' => false, 'responded_at' => null, 'updated_at' => now()];
            if ($message !== null && trim($message) !== '') $values['message'] = mb_substr(trim($message), 0, 500);
            foreach ($targets as $v) {
                $this->db()->table('starttoo_feature_invites')->where('id', $v->id)->update($values);
                $this->db()->table('starttoo_feature_items')->where('feature_id', $f->id)->where('artist_id', $v->artist_id)->update(['staged' => false]);
            }
            return $targets;
        });
        if ($sent->isEmpty()) throw new \InvalidArgumentException('보낼 제안이 없어요. 작가 · 작품을 먼저 담아주세요.');
        // 알림은 저장이 끝난 뒤(실패해도 제안은 보낸 상태)
        foreach ($sent as $v) app(Notifications::class)->notice((int) $v->artist_id, 'feature', 'feature_invite', (string) $v->id, 'invite');
        Cache::forget('starttoo:admin:feature-alerts');
        return $sent->count();
    }

    /** 답변 기한: 보낸 날 + 5일, 시작일이 더 빠르면 시작 전날 18시(최소 24시간) */
    private function dueAt(object $f): Carbon
    {
        $due = now()->addDays(self::DUE_DAYS);
        if ($f->starts_at) {
            $before = Carbon::parse($f->starts_at)->subDay()->setTime(18, 0);
            if ($before->lt($due)) $due = $before;
        }
        return $due->lt(now()->addDay()) ? now()->addDay() : $due;
    }

    public function removeItem(int $itemId): object
    {
        $i = $this->db()->table('starttoo_feature_items')->where('id', $itemId)->first();
        if (!$i) throw new \InvalidArgumentException('항목을 찾지 못했어요.');
        $this->db()->transaction(function () use ($i) {
            $this->db()->table('starttoo_feature_items')->where('id', $i->id)->delete();
            $this->cleanupInvites($i->feature_id, [(int) $i->artist_id]);
        });
        return $i;
    }

    public function moveItem(int $itemId, int $dir): void
    {
        $i = $this->db()->table('starttoo_feature_items')->where('id', $itemId)->first();
        if (!$i) return;
        $rows = $this->db()->table('starttoo_feature_items')->where('block_id', $i->block_id)->orderBy('position')->orderBy('id')->pluck('id')->all();
        $a = array_search($i->id, $rows);
        $b = $a + ($dir < 0 ? -1 : 1);
        if ($b < 0 || $b >= count($rows)) return;
        [$rows[$a], $rows[$b]] = [$rows[$b], $rows[$a]];
        foreach ($rows as $p => $id) $this->db()->table('starttoo_feature_items')->where('id', $id)->update(['position' => $p]);
    }

    /** 담긴 항목이 하나도 없는 작가의 제안은 지운다(대기 중이던 제안은 작가 화면에서도 사라진다) */
    private function cleanupInvites(int $featureId, array $artists): void
    {
        foreach ($artists as $artist) {
            $items = $this->db()->table('starttoo_feature_items')->where('feature_id', $featureId)->where('artist_id', $artist);
            if (!(clone $items)->exists()) {
                $this->db()->table('starttoo_feature_invites')->where('feature_id', $featureId)->where('artist_id', $artist)->delete();
                continue;
            }
            // 새로 담았던 항목을 다 뺐으면 다시 보낼 필요가 없다(수락 · 대기 제안만. 거절 · 빠짐의 「다시 요청」은 그대로)
            if (!(clone $items)->where('staged', true)->exists()) {
                $this->db()->table('starttoo_feature_invites')->where('feature_id', $featureId)->where('artist_id', $artist)
                    ->whereIn('status', ['accepted', 'pending'])->whereNotNull('sent_at')->update(['needs_send' => false]);
            }
        }
    }

    /** 작가 현황 「다시 요청」: 거절 · 빠짐 작가를 다음 최종 보내기 때 다시 보낼 목록에 넣는다(보낼 때 대기 · 새 기한) */
    public function resend(int $inviteId): object
    {
        $v = $this->db()->table('starttoo_feature_invites')->where('id', $inviteId)->first();
        if (!$v) throw new \InvalidArgumentException('제안을 찾지 못했어요.');
        if ($v->status === 'accepted') throw new \InvalidArgumentException('이미 수락한 작가예요.');
        if ($v->status === 'pending') throw new \InvalidArgumentException('답을 기다리는 작가예요.');
        $f = $this->find($v->feature_id);
        if ($f->status === 'ended') throw new \InvalidArgumentException('끝난 특집이에요.');
        // 보낸 적 없는 제안(보내기 전에 운영자가 뺌)은 보낼 대기로, 보낸 제안은 다시 보낼 표시
        $this->db()->table('starttoo_feature_invites')->where('id', $v->id)
            ->update($v->sent_at ? ['needs_send' => true, 'updated_at' => now()] : ['status' => 'pending', 'updated_at' => now()]);
        return $v;
    }

    /** 「대기 항목 빼고 진행」: 답을 기다리는 제안(보낸 · 보내기 전 모두)을 운영자가 뺀다(그 작가 항목은 게시되지 않는다) */
    public function dropPending(int $featureId): int
    {
        return $this->db()->table('starttoo_feature_invites')->where('feature_id', $featureId)->where('status', 'pending')
            ->update(['status' => 'dropped', 'needs_send' => false, 'updated_at' => now()]);
    }

    /** 블록별 담긴 개수(게시 기준: 수락한 작가 항목 · 볼 수 있는 원본) */
    public function blockCounts(object $f): array
    {
        $out = [];
        foreach ($this->blocks($f, null, true) as $b) $out[$b['id']] = isset($b['items']) ? count($b['items']) : null;
        return $out;
    }

    /** 게시 조건 검사: [label, ok, fix(대기 항목 빼기 버튼)] */
    public function checks(object $f): array
    {
        // 보낸 뒤 답을 기다리는 제안(보내기 전 제안은 아래 「최종 보내기」 줄에서 따로)
        $pending = $this->db()->table('starttoo_feature_invites')->where('feature_id', $f->id)->where('status', 'pending')->whereNotNull('sent_at')->count();
        $pendingItems = $pending ? $this->db()->table('starttoo_feature_items as i')
            ->join('starttoo_feature_invites as v', fn ($j) => $j->on('v.feature_id', '=', 'i.feature_id')->on('v.artist_id', '=', 'i.artist_id'))
            ->where('i.feature_id', $f->id)->where('v.status', 'pending')->whereNotNull('v.sent_at')->count() : 0;
        $unsent = $this->unsentCount((int) $f->id);
        $counts = $this->blockCounts($f);
        $short = [];
        foreach ($this->db()->table('starttoo_feature_blocks')->where('feature_id', $f->id)->where('is_hidden', false)->orderBy('position')->get() as $b) {
            [$label, $min] = self::BLOCKS[$b->type];
            if ($min > 0 && ($counts[$b->id] ?? 0) < $min) $short[] = $label.' '.($counts[$b->id] ?? 0).' / '.$min;
        }
        $placements = json_decode((string) $f->placements, true) ?: [];
        return [
            ['label' => '대표 이미지 있음', 'ok' => (bool) $f->cover_path, 'fix' => false],
            ['label' => $short ? '블록 최소 개수 부족 · '.implode(' · ', $short) : '블록 최소 개수 충족', 'ok' => !$short, 'fix' => false],
            // 담아 두고 아직 작가에게 보내지 않은 제안 → 「최종 보내기」 버튼(send)
            ['label' => $unsent ? "아직 보내지 않은 특집 제안 · 작가 {$unsent}명" : '특집 제안 모두 보냄', 'ok' => $unsent === 0, 'fix' => false, 'send' => $unsent > 0],
            ['label' => $pending ? "동의 안 된 항목 {$pendingItems}개 (작가 {$pending}명)" : '동의 안 된 항목 없음', 'ok' => $pending === 0, 'fix' => $pending > 0],
            // 끝나는 날은 비워도 된다(상시). 빠진 것만 콕 집어 알려 준다
            ['label' => match (true) {
                !$f->starts_at && !$placements => '시작일 · 노출 위치를 정해주세요',
                !$f->starts_at => '시작일을 정해주세요 (끝은 비우면 상시)',
                !$placements => '노출 위치를 하나 이상 골라주세요',
                default => '기간 · 노출 위치 설정됨'.($f->ends_at ? '' : ' (상시)'),
            }, 'ok' => $f->starts_at && $placements, 'fix' => false],
        ];
    }

    /** [예약 게시]: 조건을 모두 채우면 시작일에 게시(이미 지났으면 바로 게시) */
    public function publish(int $id): string
    {
        $f = $this->find($id);
        if (!in_array($f->status, ['draft', 'scheduled'], true)) throw new \InvalidArgumentException('기획 중인 특집만 예약 게시할 수 있어요.');
        foreach ($this->checks($f) as $c) if (!$c['ok']) throw new \InvalidArgumentException('게시 조건을 확인해주세요: '.$c['label']);
        if ($f->ends_at && Carbon::parse($f->ends_at)->isPast()) throw new \InvalidArgumentException('끝나는 날이 이미 지났어요.');
        if (Carbon::parse($f->starts_at)->isFuture()) {
            $this->db()->table('starttoo_features')->where('id', $id)->update(['status' => 'scheduled', 'updated_at' => now()]);
            return 'scheduled';
        }
        $this->goLive($f);
        return 'live';
    }

    /** 예약 취소(기획으로) · 게시 중 내리기(종료) */
    public function unpublish(int $id): string
    {
        $f = $this->find($id);
        if ($f->status === 'scheduled') {
            $this->db()->table('starttoo_features')->where('id', $id)->update(['status' => 'draft', 'updated_at' => now()]);
            return 'draft';
        }
        if ($f->status === 'live') {
            $this->db()->table('starttoo_features')->where('id', $id)->update(['status' => 'ended', 'ends_at' => $f->ends_at && Carbon::parse($f->ends_at)->isPast() ? $f->ends_at : now(), 'updated_at' => now()]);
            return 'ended';
        }
        throw new \InvalidArgumentException('예약 · 게시 중인 특집만 내릴 수 있어요.');
    }

    private function goLive(object $f): void
    {
        $changed = $this->db()->table('starttoo_features')->where('id', $f->id)->whereIn('status', ['draft', 'scheduled'])
            ->update(['status' => 'live', 'published_at' => now(), 'updated_at' => now()]);
        if (!$changed) return;
        // 수락한 작가에게 「특집이 게시됐어요」
        foreach ($this->db()->table('starttoo_feature_invites')->where('feature_id', $f->id)->where('status', 'accepted')->pluck('artist_id') as $artist) {
            app(Notifications::class)->notice((int) $artist, 'feature', 'feature', $f->slug, 'published');
        }
    }

    /** 발견 캐러셀 순서 한 칸 옮기기(게시 중 · 예약 특집끼리) */
    public function moveDiscover(int $id, int $dir): void
    {
        $rows = $this->db()->table('starttoo_features')->whereIn('status', ['live', 'scheduled'])
            ->orderByRaw('discover_order is null')->orderBy('discover_order')->orderByDesc('starts_at')->orderByDesc('id')->pluck('id')->all();
        $i = array_search($id, $rows);
        if ($i === false) return;
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($j < 0 || $j >= count($rows)) return;
        [$rows[$i], $rows[$j]] = [$rows[$j], $rows[$i]];
        foreach ($rows as $p => $fid) $this->db()->table('starttoo_features')->where('id', $fid)->update(['discover_order' => $p + 1]);
    }

    /** 10분마다: 답 없는 제안 → 빠짐, 예약 → 게시, 기간 끝 → 종료 */
    public function tick(): array
    {
        $expired = $this->db()->table('starttoo_feature_invites')->where('status', 'pending')->where('due_at', '<', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
        $live = 0;
        foreach ($this->db()->table('starttoo_features')->where('status', 'scheduled')->where('starts_at', '<=', now())->get() as $f) {
            $this->goLive($f);
            $live++;
        }
        $ended = $this->db()->table('starttoo_features')->where('status', 'live')->whereNotNull('ends_at')->where('ends_at', '<=', now())
            ->update(['status' => 'ended', 'updated_at' => now()]);
        if ($expired || $live || $ended) Cache::forget('starttoo:admin:feature-alerts');
        return ['expired' => $expired, 'live' => $live, 'ended' => $ended];
    }

    /** 사이드바 알림: 게시 중 · 예약 특집 가운데 블록 최소 개수가 모자란 특집 수(작가가 빼거나 원본이 숨겨진 경우) */
    public function alerts(): int
    {
        return (int) Cache::remember('starttoo:admin:feature-alerts', 300, function () {
            $n = 0;
            foreach ($this->db()->table('starttoo_features')->whereIn('status', ['live', 'scheduled'])->get() as $f) {
                if (!$this->checks($f)[1]['ok']) $n++;
            }
            return $n;
        });
    }

    /** 성과 탭 지표 */
    public function stats(object $f): array
    {
        $daily = $this->db()->table('starttoo_feature_stats_daily')->where('feature_id', $f->id)->get();
        $clicks = [];
        foreach ($daily as $d) foreach (json_decode((string) $d->block_clicks, true) ?: [] as $k => $n) $clicks[$k] = ($clicks[$k] ?? 0) + (int) $n;
        arsort($clicks);
        $uniques = $this->db()->table('starttoo_feature_views')->where('feature_id', $f->id)->distinct()->count('viewer_key');
        $artists = $this->db()->table('starttoo_feature_invites')->where('feature_id', $f->id)->where('status', 'accepted')->pluck('artist_id')->all();
        // 상담 요청: 특집을 본 회원이 7일 안에 특집 작가에게 낸 상담(주 지표)
        $consults = $artists ? $this->db()->table('starttoo_consultation_cases as c')
            ->join('starttoo_feature_views as fv', fn ($j) => $j->on('fv.user_id', '=', 'c.customer_id')->where('fv.feature_id', '=', $f->id))
            ->whereIn('c.artist_id', $artists)->whereColumn('c.created_at', '>=', 'fv.created_at')
            ->whereRaw('c.created_at <= DATE_ADD(fv.created_at, INTERVAL 7 DAY)')->distinct()->count('c.id') : 0;
        return [
            'views' => (int) $daily->sum('views'), 'uniques' => $uniques,
            'complete_rate' => $uniques ? (int) round($this->db()->table('starttoo_feature_views')->where('feature_id', $f->id)->where('completed', true)->count() / max(1, $this->db()->table('starttoo_feature_views')->where('feature_id', $f->id)->count()) * 100) : 0,
            'shop_visits' => (int) $daily->sum('shop_visits'), 'consults' => $consults, 'fittings' => (int) $daily->sum('fittings'),
            'saves' => (int) $daily->sum('saves'), 'shares' => (int) $daily->sum('shares'), 'clicks' => $clicks,
            'sources' => $this->db()->table('starttoo_feature_views')->where('feature_id', $f->id)->groupBy('source')->selectRaw("coalesce(source, 'list') as source, count(*) as n")->pluck('n', 'source')->all(),
        ];
    }

    /** 공유 미리보기 페이지 카드 */
    public function shareCard(string $slug): ?array
    {
        $f = $this->db()->table('starttoo_features')->where('slug', $slug)->whereIn('status', ['live', 'ended'])->first();
        if (!$f) return null;
        return ['kind' => (self::KINDS[$f->kind] ?? '').' 특집', 'title' => $f->title, 'text' => (string) $f->subtitle, 'author' => null,
            'image' => app(MediaUrls::class)->url($f->cover_path, 1200)];
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
