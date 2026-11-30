<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\CarbonImmutable;

/**
 * 스튜디오 「매출 · 활동 통계 → 무빙」(디자인 StudioStatsMoving).
 * 기록: starttoo_video_views(영상 × 본 회원 × 날짜 한 줄) — 같은 사람이 하루에 여러 번 본 건 1회로 센다.
 * 기간은 오늘까지(2026-11-30: 어제까지였을 때 오늘 본 기록이 다음 날에야 보여 「안 센다」로 보였다).
 * 아티스트 본인이 본 재생은 세지 않는다.
 */
class VideoStats
{
    public const PERIODS = [7, 30, 90];

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function forArtist(int $artistId, int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $db = $this->db();
        $end = CarbonImmutable::today();
        $start = $end->subDays($days - 1);
        $prevEnd = $start->subDay();
        $prevStart = $prevEnd->subDays($days - 1);

        $videos = $db->table('starttoo_videos')->where('user_id', $artistId)->where('status', 'published')
            ->orderByDesc('published_at')->get(['id', 'target', 'payload', 'published_type', 'published_id', 'duration_ms', 'poster_path']);
        $ids = $videos->pluck('id')->all();
        $views = fn (CarbonImmutable $from, CarbonImmutable $to) => $db->table('starttoo_video_views as w')
            ->whereIn('w.video_id', $ids ?: ['00000000-0000-0000-0000-000000000000'])
            ->whereBetween('w.day', [$from->toDateString(), $to->toDateString()])
            ->where('w.plays', '>', 0)
            ->where('w.user_id', '<>', $artistId); // 내가 본 건 빼고

        // 1. 합계 · 지난 기간 대비 · 팔로워 아닌 사람 비율
        $sum = (clone $views($start, $end))->selectRaw('COUNT(*) as plays, SUM(w.watched_3s > 0) as w3, SUM(w.completed > 0) as done, SUM(w.cta_clicks > 0) as cta')->first();
        $plays = (int) ($sum->plays ?? 0);
        $prev = (int) (clone $views($prevStart, $prevEnd))->count();
        $nonFollower = $plays ? (int) (clone $views($start, $end))->whereNotExists(fn ($q) => $q->selectRaw('1')->from('starttoo_follows as f')
            ->whereColumn('f.user_id', 'w.user_id')->where('f.target_user_id', $artistId))->count() : 0;

        // 2. 막대: 7일 = 하루씩, 30일 = 일주일씩 4칸 + 최근 2일(이번), 90일 = 달마다
        $daily = (clone $views($start, $end))->groupBy('w.day')->selectRaw('w.day, COUNT(*) as n')->pluck('n', 'day')
            ->mapWithKeys(fn ($n, $d) => [substr((string) $d, 0, 10) => (int) $n])->all();
        $bars = [];
        if ($days === 7) {
            $names = ['일', '월', '화', '수', '목', '금', '토'];
            for ($d = $start; $d <= $end; $d = $d->addDay()) $bars[] = ['label' => $names[$d->dayOfWeek], 'value' => $daily[$d->toDateString()] ?? 0];
        } elseif ($days === 30) {
            // 6일씩 5칸(칸마다 길이가 같아야 막대를 비교할 수 있다), 이름은 칸 첫날(11/1)
            for ($c = 0; $c < 5; $c++) {
                $n = 0;
                for ($i = $c * 6; $i < ($c + 1) * 6; $i++) $n += $daily[$start->addDays($i)->toDateString()] ?? 0;
                $first = $start->addDays($c * 6);
                $bars[] = ['label' => $first->month . '/' . $first->day, 'value' => $n];
            }
        } else {
            $months = [];
            for ($d = $start; $d <= $end; $d = $d->addDay()) {
                $k = $d->format('Y-m');
                $months[$k] ??= ['label' => $d->month . '월', 'value' => 0];
                $months[$k]['value'] += $daily[$d->toDateString()] ?? 0;
            }
            $bars = array_values($months);
        }

        // 3. 무빙별: 재생 · 끝까지 비율 · 저장(전체) · 상담 · 피팅 버튼
        $per = (clone $views($start, $end))->groupBy('w.video_id')
            ->selectRaw('w.video_id, COUNT(*) as plays, SUM(w.completed > 0) as done, SUM(w.cta_clicks > 0) as cta')->get()->keyBy('video_id');
        $artworks = $videos->where('published_type', 'artwork')->pluck('published_id')->all();
        $posts = $videos->where('published_type', 'post')->pluck('published_id')->all();
        $kinds = $artworks ? $db->table('starttoo_artworks')->whereIn('id', $artworks)->pluck('kind', 'id')->all() : [];
        $saves = ($artworks ? $db->table('starttoo_artwork_interactions')->whereIn('artwork_id', $artworks)->where('kind', 'save')
                ->groupBy('artwork_id')->selectRaw('artwork_id as id, COUNT(*) as n')->pluck('n', 'id')->all() : [])
            + ($posts ? $db->table('starttoo_post_saves')->whereIn('post_id', $posts)->groupBy('post_id')
                ->selectRaw('post_id as id, COUNT(*) as n')->pluck('n', 'id')->all() : []);
        $rows = [];
        $len = ['long' => ['plays' => 0, 'done' => 0], 'short' => ['plays' => 0, 'done' => 0]];
        foreach ($videos as $v) {
            // 이 기간에 재생이 없던 무빙도 0 으로 보여 준다(올렸는데 목록에 없으면 어색하다)
            $p = $per[$v->id] ?? (object) ['plays' => 0, 'done' => 0, 'cta' => 0];
            $payload = json_decode((string) $v->payload, true) ?: [];
            $type = $v->published_type === 'post' ? 'post' : (($kinds[$v->published_id] ?? 'work') === 'design' ? 'flash' : 'work');
            $caption = trim((string) ($v->target === 'post' ? ($payload['content'] ?? '') : ($payload['description'] ?? '')));
            $title = trim((string) preg_replace('/\s+/u', ' ', strtok($caption, "\n") ?: ''));
            $rows[] = [
                'id' => $v->id, 'type' => $type, 'title' => $title !== '' ? mb_substr($title, 0, 40) : '제목 없는 무빙',
                'duration_ms' => (int) $v->duration_ms,
                'poster_url' => $v->poster_path ? app(MediaUrls::class)->url($v->poster_path, 200) : null,
                'plays' => (int) $p->plays, 'completed' => (int) $p->done,
                'saves' => (int) ($saves[$v->published_id] ?? 0), 'cta' => (int) $p->cta,
            ];
            $bucket = (int) $v->duration_ms > 60000 ? 'long' : 'short';
            $len[$bucket]['plays'] += (int) $p->plays;
            $len[$bucket]['done'] += (int) $p->done;
        }

        // 4. 도움말: 데이터가 충분할 때만(1분 넘는 무빙 vs 1분 이하 끝까지 본 비율)
        $tip = null;
        ['long' => $long, 'short' => $short] = $len;
        if ($long['plays'] >= 30 && $short['plays'] >= 30) {
            $l = round($long['done'] / $long['plays'] * 100);
            $s = round($short['done'] / $short['plays'] * 100);
            if ($l < $s) $tip = "1분 넘는 무빙은 끝까지 보는 비율이 {$l}%로, 1분 이하 무빙({$s}%)보다 낮아요. 완성 장면을 앞쪽에 두면 끝까지 보는 사람이 늘어요.";
        }

        return [
            'period' => $days,
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'videos' => count($ids),
            'plays' => $plays, 'previous_plays' => $prev,
            'non_follower_plays' => $nonFollower,
            'watched_3s' => (int) ($sum->w3 ?? 0), 'completed' => (int) ($sum->done ?? 0), 'cta' => (int) ($sum->cta ?? 0),
            'bars' => $bars, 'rows' => $rows, 'tip' => $tip,
        ];
    }
}
