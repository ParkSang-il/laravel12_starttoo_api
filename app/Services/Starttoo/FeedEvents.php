<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Str;

/**
 * 홈 피드 카드 노출 · 체류 · 열기 기록(docs/feed-ranking.md). 앱이 여러 건을 모아 보낸다.
 * 추천용이라 일부가 빠져도 된다: 잘못된 항목은 조용히 건너뛰고, 없는 게시물은 기록하지 않는다.
 */
class FeedEvents
{
    public const MAX_ITEMS = 50;
    public const MAX_MS = 60000;
    /** 1초 넘게 보여야 노출로 센다 */
    public const VIEW_MS = 1000;
    /** 상세 화면 체류(event = detail): 최대 10분, 10초 넘게 머물면 「읽음」 */
    public const MAX_DETAIL_MS = 600000;
    public const READ_MS = 10000;
    /** 같은 회원이 같은 카드를 다시 봐도 30분 안에는 노출을 한 번만 센다 */
    private const REPEAT_MINUTES = 30;
    private const EVENTS_DAYS = 90;
    private const SEEN_DAYS = 30;

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** in: items[{target_type: artwork|post, target_id, event: view|open|detail, ms, position}] */
    public function record(int $viewer, array $in): array
    {
        $rows = [];
        foreach (array_slice(array_values((array) ($in['items'] ?? [])), 0, self::MAX_ITEMS) as $it) {
            if (!is_array($it)) continue;
            $type = $it['target_type'] ?? null; $id = (string) ($it['target_id'] ?? ''); $event = $it['event'] ?? null;
            if (!in_array($type, ['artwork', 'post'], true) || !Str::isUuid($id) || !in_array($event, ['view', 'open', 'detail'], true)) continue;
            $ms = match ($event) {
                'view' => max(0, min(self::MAX_MS, (int) ($it['ms'] ?? 0))),
                'detail' => max(0, min(self::MAX_DETAIL_MS, (int) ($it['ms'] ?? 0))),
                default => 0,
            };
            if ($event !== 'open' && $ms < self::VIEW_MS) continue; // 1초 미만은 스쳐 지나간 카드 · 바로 닫은 상세
            $position = isset($it['position']) ? max(0, min(65535, (int) $it['position'])) : null;
            $rows[] = ['type' => $type, 'id' => strtolower($id), 'event' => $event, 'ms' => $ms, 'position' => $position];
        }
        if (!$rows) return ['ok' => true];
        $db = $this->db();
        // 실제로 있는 게시물만 기록한다(없는 id 로 집계를 부풀리지 않게)
        $exists = ['artwork' => [], 'post' => []];
        foreach (['artwork' => 'starttoo_artworks', 'post' => 'starttoo_posts'] as $type => $table) {
            $ids = array_values(array_unique(array_column(array_filter($rows, fn ($r) => $r['type'] === $type), 'id')));
            if ($ids) $exists[$type] = array_flip($db->table($table)->whereIn('id', $ids)->pluck('id')->map(fn ($v) => strtolower((string) $v))->all());
        }
        $rows = array_values(array_filter($rows, fn ($r) => isset($exists[$r['type']][$r['id']])));
        if (!$rows) return ['ok' => true];
        $now = now();
        $db->table('starttoo_feed_events')->insert(array_map(fn ($r) => [
            'user_id' => $viewer, 'target_type' => $r['type'], 'target_id' => $r['id'], 'event' => $r['event'],
            'ms' => $r['ms'], 'position' => $r['position'], 'created_at' => $now,
        ], $rows));

        // 카드별로 묶어 한 번씩 더한다
        $per = [];
        foreach ($rows as $r) {
            $k = $r['type'].':'.$r['id'];
            $per[$k] ??= ['type' => $r['type'], 'id' => $r['id'], 'ms' => 0, 'opens' => 0, 'viewed' => false, 'detail_ms' => 0, 'reads' => 0];
            if ($r['event'] === 'open') $per[$k]['opens']++;
            elseif ($r['event'] === 'detail') {
                $per[$k]['detail_ms'] += $r['ms'];
                if ($r['ms'] >= self::READ_MS) $per[$k]['reads']++;
            } else {
                $per[$k]['ms'] += $r['ms'];
                if ($r['ms'] >= self::VIEW_MS) $per[$k]['viewed'] = true;
            }
        }
        // 한 번에 모아 쓴다(카드마다 3~4번씩 쓰던 것을: 본 기록 조회 1번 + 본 기록 upsert 1번 + 집계 upsert 1번)
        $recent = $now->copy()->subMinutes(self::REPEAT_MINUTES)->format('Y-m-d H:i:s');
        $viewed = array_filter($per, fn ($p) => $p['viewed']);
        $seen = [];
        foreach (['artwork', 'post'] as $type) {
            $ids = array_column(array_filter($viewed, fn ($p) => $p['type'] === $type), 'id');
            if (!$ids) continue;
            foreach ($db->table('starttoo_feed_seen')->where('user_id', $viewer)->where('target_type', $type)
                ->whereIn('target_id', $ids)->get(['target_id', 'views', 'last_at']) as $s) {
                $seen[$type.':'.strtolower((string) $s->target_id)] = $s;
            }
        }
        $seenRows = [];
        $counted = [];
        foreach ($viewed as $k => $p) {
            $s = $seen[$k] ?? null;
            // 같은 회원은 30분에 한 번만 노출로 센다
            if ($s && (string) $s->last_at >= $recent) continue;
            $counted[$k] = true;
            $seenRows[] = ['user_id' => $viewer, 'target_type' => $p['type'], 'target_id' => $p['id'],
                'views' => $s ? min(65535, (int) $s->views + 1) : 1, 'last_at' => $now];
        }
        if ($seenRows) {
            $db->table('starttoo_feed_seen')->upsert($seenRows, ['user_id', 'target_type', 'target_id'], ['views', 'last_at']);
        }
        $statRows = [];
        foreach ($per as $k => $p) {
            $statRows[] = ['target_type' => $p['type'], 'target_id' => $p['id'],
                'views' => isset($counted[$k]) ? 1 : 0,
                'view_ms' => (int) min($p['ms'], self::MAX_MS * self::MAX_ITEMS),
                'opens' => (int) $p['opens'], 'detail_ms' => (int) $p['detail_ms'], 'reads' => (int) $p['reads'],
                'updated_at' => $now];
        }
        // 이미 있으면 더한다(MySQL ON DUPLICATE KEY UPDATE)
        $add = fn (string $c) => $db->raw("`{$c}` + VALUES(`{$c}`)");
        $db->table('starttoo_feed_stats')->upsert($statRows, ['target_type', 'target_id'], [
            'views' => $add('views'), 'view_ms' => $add('view_ms'), 'opens' => $add('opens'),
            'detail_ms' => $add('detail_ms'), 'reads' => $add('reads'), 'updated_at' => $now,
        ]);
        return ['ok' => true];
    }

    /** 보관 기간이 지난 원본 · 본 기록을 지운다(매일). */
    public function prune(): array
    {
        $db = $this->db();
        $events = 0; $seen = 0;
        $before = now()->subDays(self::EVENTS_DAYS);
        do {
            $n = $db->table('starttoo_feed_events')->where('created_at', '<', $before)->orderBy('id')->limit(5000)->delete();
            $events += $n;
        } while ($n === 5000);
        $seenBefore = now()->subDays(self::SEEN_DAYS);
        do {
            $n = $db->table('starttoo_feed_seen')->where('last_at', '<', $seenBefore)->limit(5000)->delete();
            $seen += $n;
        } while ($n === 5000);
        return ['events' => $events, 'seen' => $seen];
    }

    /** 탈퇴: 이 회원의 행동 기록을 지운다(집계 숫자는 누구 것인지 남지 않아 그대로 둔다). */
    public function forget(int $userId): void
    {
        $this->db()->table('starttoo_feed_events')->where('user_id', $userId)->delete();
        $this->db()->table('starttoo_feed_seen')->where('user_id', $userId)->delete();
    }
}
