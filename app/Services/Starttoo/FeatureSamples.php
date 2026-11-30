<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * 특집 샘플 데이터(시연 · 테스트용). 주소가 sample- 로 시작한다.
 * 서버에 이미 있는 승인 작가의 공개 작품 · 도안 · 무빙을 참조하고, 작가 동의는 「수락」으로 바로 넣는다(작가에게 알림을 보내지 않는다).
 * 「섭외 중」 시연용 특집 하나만 대기 제안으로 넣는다(보내지 않은 상태라 작가 앱에는 안 보인다).
 * 다시 실행하면 이전 샘플을 지우고 새로 만든다. 지우기만: starttoo:features-sample --clear
 */
class FeatureSamples
{
    public const PREFIX = 'sample-';

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function clear(): int
    {
        $n = $this->db()->table('starttoo_features')->where('slug', 'like', self::PREFIX.'%')->delete();
        Cache::forget('starttoo:admin:feature-alerts');
        Cache::forget('starttoo:admin:badges');
        return $n;
    }

    /** @return array<int, array{slug: string, title: string, status: string}> */
    public function seed(): array
    {
        $this->clear();
        $artists = $this->db()->table('starttoo_users as u')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'u.id')
            ->where('u.artist_status', 'approved')->where('u.status', 'active')->where('u.moderation_hidden', false)
            ->selectRaw("u.id, u.nickname, s.region, (select count(*) from starttoo_artworks a where a.user_id = u.id and a.visibility = 'public' and a.moderation_hidden = 0"
                ." and exists (select 1 from starttoo_artwork_images i where i.artwork_id = a.id)) as works")
            ->having('works', '>', 0)->orderByDesc('works')->limit(12)->get();
        if ($artists->isEmpty()) {
            throw new \RuntimeException('공개 작품이 있는 승인 작가가 없어요. 작가 계정으로 작품을 몇 개 올린 뒤 다시 실행해주세요.');
        }
        $ids = $artists->pluck('id')->all();
        $art = app(Artworks::class)->feedQuery(null, 'public')->whereIn('a.user_id', $ids)->orderByDesc('a.created_at')->limit(120)->get();
        $works = $art->where('kind', 'work')->values();
        $designs = $art->where('kind', 'design')->values();
        if ($works->isEmpty()) $works = $art->values();
        $videos = app(Videos::class)->feedBase(null)->whereIn('v.user_id', $ids)->orderByDesc('v.published_at')->limit(12)->get(['v.id', 'v.user_id']);
        $images = $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $art->pluck('id')->all())->orderBy('position')
            ->get(['artwork_id', 'path'])->groupBy('artwork_id')->map(fn ($g) => $g->first()->path);

        $pick = fn (Collection $list, int $from, int $n) => $list->count() ? collect(range(0, min($n, $list->count()) - 1))
            ->map(fn ($i) => $list[($from + $i) % $list->count()])->unique('id')->values() : collect();
        $a = fn ($rows) => $rows->map(fn ($r) => ['artwork', $r->id, (int) $r->user_id])->all();
        $v = fn ($rows) => $rows->map(fn ($r) => ['video', $r->id, (int) $r->user_id])->all();
        $people = fn (int $from, int $n) => $pick($artists, $from, $n)->map(fn ($r) => ['artist', (string) $r->id, (int) $r->id])->all();
        $cover = fn ($rows) => $images[$rows->first()->id ?? ''] ?? null;
        $first = $artists[0]->nickname;
        $now = now();
        $consult = ['title' => '마음에 드는 작가가 있나요?', 'body' => '작품을 고르고 바로 상담을 남겨보세요. 특집에서 들어간 상담은 작가가 먼저 확인해요.',
            'label' => '상담 요청하기', 'action' => 'consult'];

        // 가장 작가가 많은 지역(지역 특집)
        $regions = collect(app(Profiles::class)->options()['regions'])->keyBy('id');
        $topRegion = $artists->whereNotNull('region')->groupBy('region')->sortByDesc(fn ($g) => $g->count())->keys()->first();
        $regionArtists = $topRegion ? $artists->where('region', $topRegion)->values() : $artists;
        $regionLabel = $topRegion ? str_replace(' 전체', '', $regions->get($topRegion)['label'] ?? '우리 동네') : '우리 동네';

        $w1 = $pick($works, 0, 8); $w2 = $pick($works, 4, 8); $w3 = $pick($works, 8, 6); $w4 = $pick($works, 2, 6);
        $specs = [
            [
                'slug' => 'sample-first-artists', 'kind' => 'artist', 'title' => '처음부터 함께한 작가들', 'badge' => 'STARTTOO 첫 시즌',
                'subtitle' => '앱이 문을 열기 전부터 작품을 올리고 피드백을 준 작가들을 소개해요.', 'tags' => ['베타작가', '첫시즌'],
                'status' => 'live', 'starts' => $now->copy()->subDays(2), 'ends' => $now->copy()->addDays(26), 'placements' => ['discover', 'feed'], 'order' => 1,
                'cover' => $cover($w1),
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => "STARTTOO 는 ‘작가를 먼저 만나고, 작품으로 고르는’ 앱을 만들고 싶었어요. 그 첫 그림을 같이 그려준 사람들이 있어요.\n\n작품 사진 한 장, 상담 메시지 한 줄까지 직접 써 보고 고쳐 달라고 해준 작가들이에요.\n\n> “손님이 도안을 몸에 대보고 오니까, 상담이 절반으로 줄었어요.”\n> — {$first}"], []],
                    ['artists', ['title' => '이번 특집의 작가'], $people(0, 6)],
                    ['works', ['title' => '베타 작가들의 첫 작품', 'columns' => 2], $a($w1)],
                    ['shorts', ['title' => '무빙으로 보는 작업실'], $v($pick($videos, 0, 6))],
                    ['button', $consult, []],
                    ['related', ['title' => '다른 특집'], []],
                ],
            ],
            [
                'slug' => 'sample-winter-coverup', 'kind' => 'theme', 'title' => '겨울 커버업 특집', 'badge' => null,
                'subtitle' => '지우고 싶은 그 타투, 겨울에 덮기 좋은 도안과 작가', 'tags' => ['커버업', '블랙워크', '겨울'],
                'status' => 'live', 'starts' => $now->copy()->subDay(), 'ends' => $now->copy()->addDays(42), 'placements' => ['discover', 'feed'], 'order' => 2,
                'cover' => $cover($w2),
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => "커버업은 원래 타투보다 크고 진하게 덮어야 해요. 그래서 상담이 가장 중요해요.\n\n## 이런 분께 추천해요\n\n흐려진 레터링, 마음이 바뀐 작은 타투, 레이저 뒤 남은 자국까지. 커버업을 많이 해 온 작가들의 작업을 모았어요."], []],
                    ['works', ['title' => '덮기 좋은 블랙워크', 'columns' => 2], $a($w2)],
                    ['stencils', ['title' => '내 몸에 대보기 좋은 도안'], $a($pick($designs, 0, 4))],
                    ['shorts', ['title' => '커버업 과정 무빙'], $v($pick($videos, 2, 4))],
                    ['faq', ['title' => '커버업 자주 묻는 질문', 'items' => [
                        ['q' => '커버업은 몇 회 걸리나요?', 'a' => '원래 타투의 진하기와 크기에 따라 달라요. 보통 2~3회, 회차 사이에 4주 이상 쉬어요.'],
                        ['q' => '원래 타투보다 작게 덮을 수 있나요?', 'a' => '대부분은 더 크게 덮어야 해요. 상담 때 사진을 보내면 가능한 크기를 알려드려요.'],
                        ['q' => '레이저로 먼저 흐리게 해야 하나요?', 'a' => '아주 진한 타투는 1~2회 레이저 뒤 커버업이 결과가 좋아요. 작가와 먼저 상담해보세요.'],
                    ]], []],
                    ['button', [...$consult, 'label' => '커버업 상담 요청하기'], []],
                    ['related', ['title' => '다른 특집'], []],
                ],
            ],
            [
                'slug' => 'sample-first-tattoo-guide', 'kind' => 'guide', 'title' => '첫 타투 체크리스트', 'badge' => '감수 '.$first,
                'subtitle' => '상담 전에 정해두면 좋은 7가지', 'tags' => ['첫타투', '가이드', '아프터케어'],
                'status' => 'live', 'starts' => $now->copy()->subDays(5), 'ends' => null, 'placements' => ['feed'], 'order' => null,
                'cover' => $cover($w3),
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => "첫 타투는 고민이 많아요. 상담 전에 아래 일곱 가지만 정해 두면 작가와 이야기가 훨씬 빨라져요.\n\n## 1. 부위와 크기\n\n손목 · 발목처럼 잘 보이는 곳인지, 옷으로 가릴 곳인지 먼저 정해요. 크기는 손가락 마디로 재면 쉬워요.\n\n## 2. 스타일\n\n파인라인 · 블랙워크 · 레터링 · 컬러 중 마음에 드는 작품을 3장 저장해 두세요.\n\n## 3. 예산과 일정\n\n작은 타투도 최소 금액이 있어요. 시술 뒤 2주는 사우나 · 수영을 못 해요.\n\n> “레퍼런스 사진 세 장이면 상담이 10분 만에 끝나요.”\n> — {$first}"], []],
                    ['faq', ['title' => '처음이라 궁금한 것', 'items' => [
                        ['q' => '많이 아픈가요?', 'a' => '부위마다 달라요. 뼈가 가까운 곳(갈비뼈 · 발등)이 더 아프고, 팔 바깥쪽은 덜 아파요.'],
                        ['q' => '시술 뒤 관리는 어떻게 하나요?', 'a' => '작가가 붙여 준 필름을 안내대로 떼고, 하루 2~3번 얇게 연고를 발라요. 딱지는 떼지 않아요.'],
                        ['q' => '리터치는 무료인가요?', 'a' => '작가마다 달라요. 상담 때 리터치 기간과 비용을 꼭 물어보세요.'],
                    ]], []],
                    // 작가 1명 → 앱이 크게 보여 준다(FEAT-02C). 네 번째 값 = 작가 카드 한마디
                    ['artists', ['title' => '이 특집을 감수한 작가'], array_map(fn ($p) => [...$p, '레퍼런스 사진 세 장이면 상담이 10분 만에 끝나요. 처음이라 막막하면 사진부터 보내 주세요.'], $people(0, 1))],
                    ['button', ['title' => '다른 특집도 둘러보세요', 'body' => '스타일별 · 지역별 특집에서 마음에 드는 작가를 찾아보세요.', 'label' => '특집 전체 보기', 'action' => 'features'], []],
                    ['related', ['title' => '다른 특집'], []],
                ],
            ],
            [
                'slug' => 'sample-region-artists', 'kind' => 'region', 'title' => "{$regionLabel} 작가 모음", 'badge' => null,
                'subtitle' => "{$regionLabel}에서 작업하는 작가들을 한 번에 둘러보세요.", 'tags' => ['지역', $regionLabel],
                'status' => 'live', 'starts' => $now->copy()->subDays(3), 'ends' => null, 'placements' => ['discover'], 'order' => 3,
                'cover' => $cover($w4),
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => "가까운 작업실에서 상담하고 싶다면 여기서 시작해보세요. 작가 카드를 누르면 상점 위치와 예약 가능한 날을 볼 수 있어요."], []],
                    ['artists', ['title' => "{$regionLabel}의 작가"], $regionArtists->take(8)->map(fn ($r) => ['artist', (string) $r->id, (int) $r->id])->all()],
                    ['works', ['title' => '최근 작품', 'columns' => 3], $a($w4)],
                    ['button', $consult, []],
                    ['related', ['title' => '다른 특집'], []],
                ],
            ],
            [
                'slug' => 'sample-fineline-intro', 'kind' => 'theme', 'title' => '파인라인 입문', 'badge' => '곧 공개',
                'subtitle' => '얇은 선 하나로 완성하는 작고 단정한 타투', 'tags' => ['파인라인', '미니타투'],
                'status' => 'scheduled', 'starts' => $now->copy()->addDays(3)->setTime(10, 0), 'ends' => $now->copy()->addDays(31),
                'placements' => ['discover', 'feed'], 'order' => 4, 'cover' => $cover($w3),
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => "파인라인은 얇은 바늘로 섬세하게 그리는 스타일이에요. 작고 은은해서 첫 타투로도 많이 골라요."], []],
                    ['works', ['title' => '파인라인 작품', 'columns' => 2], $a($w3)],
                    ['artists', ['title' => '파인라인 작가'], $people(2, 3)],
                    ['button', $consult, []],
                    ['related', ['title' => '다른 특집'], []],
                ],
            ],
            [
                'slug' => 'sample-couple-tattoo', 'kind' => 'theme', 'title' => '커플 타투 모음', 'badge' => null,
                'subtitle' => '둘이 나눠 새기는 작은 약속', 'tags' => ['커플타투', '레터링'], 'consent' => 'pending',
                'status' => 'draft', 'starts' => $now->copy()->addDays(10), 'ends' => $now->copy()->addDays(40), 'placements' => ['discover', 'feed'], 'order' => null,
                'cover' => null,
                'blocks' => [
                    ['hero', [], []],
                    ['text', ['body' => '같은 도안을 나눠 새기거나, 둘이 맞춰야 완성되는 커플 타투를 모았어요.'], []],
                    ['artists', ['title' => '이번 특집의 작가'], $people(3, 2)],
                    ['works', ['title' => '커플 타투', 'columns' => 2], $a($pick($works, 6, 3))],
                    ['button', $consult, []],
                ],
            ],
            [
                'slug' => 'sample-artist-of-month', 'kind' => 'artist', 'title' => "11월의 작가 · {$first}", 'badge' => '이달의 작가',
                'subtitle' => '한 달 동안 올린 작업과 작업실 이야기', 'tags' => ['이달의작가'],
                'status' => 'ended', 'starts' => $now->copy()->subDays(40), 'ends' => $now->copy()->subDays(10), 'placements' => ['discover', 'feed'], 'order' => null,
                'cover' => $cover($pick($works, 1, 1)),
                'blocks' => [
                    ['hero', [], []],
                    // 인터뷰: 「## 」 = 질문, 그 아래 문단 = 답, 「> 」 = 인용
                    ['text', ['body' => <<<TXT
                        이달의 작가는 한 달 동안 손님들에게 가장 많은 상담을 받은 작가를 만나 이야기를 듣는 코너예요. 11월에는 {$first} 작가를 작업실에서 만났어요.

                        ## 타투를 처음 시작하게 된 계기가 궁금해요

                        원래는 그림을 그리는 일을 했어요. 종이에 그린 그림은 서랍에 들어가면 끝인데, 타투는 그 사람과 평생 같이 다니잖아요. 그게 무섭기도 하고 좋기도 해서 시작했어요. 지금도 첫 선을 긋기 전에는 손이 조금 떨려요.

                        ## 상담할 때 가장 먼저 묻는 건 뭔가요

                        "왜 이 그림이에요?" 를 꼭 물어봐요. 같은 장미라도 할머니를 기억하려는 장미와 그냥 예뻐서 고른 장미는 선 굵기도 위치도 달라져야 하거든요. 이유를 들으면 도안이 거의 절반은 정해져요.

                        > “한 작품을 끝까지 같이 고민해 주는 게 제 일이라고 생각해요. 바늘을 드는 시간보다 이야기 듣는 시간이 더 길 때도 많아요.”
                        > — {$first}

                        ## 처음 타투를 하는 분들이 자주 하는 실수가 있다면

                        너무 작게 하려는 거요. 처음이라 조심스러워서 손톱만 하게 해 달라고 하시는데, 선이 너무 촘촘하면 몇 년 뒤에 번져서 뭉개져요. 몸에 대보기로 한 번 크기를 확인해 보고 오시면 상담이 훨씬 수월해요.

                        ## 요즘 가장 즐겁게 하는 작업은요

                        커버업이에요. 지우고 싶은 타투를 가진 분들은 상담실에 들어올 때 표정부터 어두워요. 작업이 끝나고 거울을 보면서 웃으시는 걸 볼 때가 제일 좋아요. 어렵지만 그만큼 보람이 커요.

                        ## 스타투로 손님을 만나면서 달라진 점이 있나요

                        손님이 제 작업을 충분히 보고 오세요. 예전에는 첫 상담에서 포트폴리오를 한참 넘겨 보여 드렸는데, 지금은 "이 작품 같은 느낌으로요" 하고 바로 이야기가 시작돼요. 서로 시간을 아끼게 됐어요.

                        ## 마지막으로 타투를 고민 중인 분들께 한마디

                        급하게 정하지 않으셔도 돼요. 마음에 드는 그림을 저장해 두고, 몇 주 뒤에 다시 봐도 좋으면 그때 연락 주세요. 그 그림은 오래 좋아하실 거예요.
                        TXT], []],
                    ['artists', ['title' => '이달의 작가'], $people(0, 1)],
                    ['works', ['title' => '11월의 작업', 'columns' => 2], $a($pick($works->where('user_id', $artists[0]->id)->values(), 0, 6))],
                    ['button', $consult, []],
                ],
            ],
        ];

        $made = [];
        foreach ($specs as $spec) {
            $id = $this->make($spec);
            if (in_array($spec['status'], ['live', 'ended'], true)) $this->fakeStats($id, $spec['status'] === 'live' ? 7 : 20);
            $made[] = ['slug' => $spec['slug'], 'title' => $spec['title'], 'status' => $spec['status']];
        }
        Cache::forget('starttoo:admin:feature-alerts');
        Cache::forget('starttoo:admin:badges');
        return $made;
    }

    private function make(array $s): int
    {
        return $this->db()->transaction(function () use ($s) {
            $now = now();
            $id = $this->db()->table('starttoo_features')->insertGetId([
                'slug' => $s['slug'], 'kind' => $s['kind'], 'title' => $s['title'], 'subtitle' => $s['subtitle'], 'badge' => $s['badge'],
                'cover_path' => $s['cover'], 'tags' => json_encode($s['tags'], JSON_UNESCAPED_UNICODE), 'status' => $s['status'],
                'starts_at' => $s['starts'], 'ends_at' => $s['ends'], 'placements' => json_encode($s['placements']), 'discover_order' => $s['order'],
                'published_at' => in_array($s['status'], ['live', 'ended'], true) ? $s['starts'] : null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $artists = [];
            foreach ($s['blocks'] as $p => [$type, $settings, $items]) {
                $block = $this->db()->table('starttoo_feature_blocks')->insertGetId(['feature_id' => $id, 'position' => $p, 'type' => $type,
                    'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'created_at' => $now, 'updated_at' => $now]);
                foreach (array_values($items) as $i => $item) {
                    [$itemType, $itemId, $artist] = $item;
                    $this->db()->table('starttoo_feature_items')->insertOrIgnore(['feature_id' => $id, 'block_id' => $block, 'item_type' => $itemType,
                        'item_id' => (string) $itemId, 'artist_id' => $artist, 'note' => $item[3] ?? null,
                        'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
                    $artists[$artist] = true;
                }
            }
            $pending = ($s['consent'] ?? 'accepted') === 'pending';
            foreach (array_keys($artists) as $artist) {
                // 대기 제안은 보내지 않은 상태(sent_at 없음)로 둬서 실제 작가 앱에는 보이지 않게 한다
                $this->db()->table('starttoo_feature_invites')->insert(['feature_id' => $id, 'artist_id' => $artist,
                    'status' => $pending ? 'pending' : 'accepted', 'sns' => !$pending && $artist % 2 === 0,
                    'message' => '샘플 특집이에요.', 'due_at' => $pending ? $now->copy()->addDays(5) : null,
                    'sent_at' => $pending ? null : $now, 'responded_at' => $pending ? null : $now, 'created_at' => $now, 'updated_at' => $now]);
            }
            return $id;
        });
    }

    /** 성과 탭 시연용 가짜 지표(최근 $days 일) */
    private function fakeStats(int $id, int $days): void
    {
        $blocks = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $id)->pluck('type')->unique()
            ->reject(fn ($t) => in_array($t, ['hero', 'text'], true))->values();
        $sources = ['discover', 'feed', 'list', 'push', 'link'];
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = now('Asia/Seoul')->subDays($d)->toDateString();
            $views = random_int(80, 400);
            $this->db()->table('starttoo_feature_stats_daily')->insert(['feature_id' => $id, 'day' => $day, 'views' => $views,
                'completes' => intdiv($views * random_int(25, 45), 100),
                'block_clicks' => json_encode($blocks->mapWithKeys(fn ($t) => [$t => random_int(5, max(6, intdiv($views, 3)))])->all()),
                'shop_visits' => random_int(10, max(11, intdiv($views, 5))), 'fittings' => random_int(0, 25),
                'saves' => random_int(0, 15), 'shares' => random_int(0, 8)]);
            $rows = [];
            for ($i = 0; $i < intdiv($views, 4); $i++) {
                $rows[] = ['feature_id' => $id, 'day' => $day, 'viewer_key' => 'sample:'.$d.':'.$i, 'user_id' => null,
                    'source' => $sources[array_rand($sources)], 'completed' => random_int(0, 2) === 0, 'created_at' => Carbon::parse($day)];
            }
            foreach (array_chunk($rows, 200) as $chunk) $this->db()->table('starttoo_feature_views')->insert($chunk);
        }
    }
}
