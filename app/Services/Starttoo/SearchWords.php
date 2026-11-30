<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;

/**
 * 검색 · 태그 관리(M-18): 검색어 기록 · 인기 검색어 · 추천 검색어 · 금칙어 · 태그 사전(동의어 · 숨김).
 * 금칙어는 닉네임 · 게시물 · 작품 설명 · 태그 · 댓글 · 채팅 · 검색에 공통으로 쓴다([assertClean] · [findBanned]).
 * 비교는 소문자 · 띄어쓰기와 기호를 뺀 글자로 한다(「계 좌 송 금」도 「계좌송금」으로 잡힌다).
 */
class SearchWords
{
    public const KINDS = ['rec', 'hide', 'ban'];
    public const REC_MAX = 10;
    private const LOG_DAYS = 30;

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 요청 안에서 다시 읽지 않게(캐시가 DB라 태그마다 읽으면 느리다) */
    private array $memo = [];

    /** 사전 → 「말 → 대표 태그」 · 「숨김 말」 표 */
    private function maps(): array
    {
        return $this->memo['maps'] ??= (function () {
            $canon = [];
            $hidden = [];
            foreach ($this->dictionary() as $d) {
                $tag = self::norm($d['tag']);
                foreach ([$tag, ...array_map([self::class, 'norm'], $d['synonyms'])] as $w) {
                    $canon[$w] = $tag;
                    if ($d['hidden']) $hidden[$w] = true;
                }
            }
            return ['canon' => $canon, 'hidden' => $hidden];
        })();
    }

    private function key(string $name): string
    {
        return 'starttoo:search-words:'.app(ProjectDatabase::class)->code().':'.$name;
    }

    /** 운영자가 단어 · 사전을 바꿨다: 캐시를 비운다(인기 검색어는 다음 갱신 때 반영) */
    public function flush(): void
    {
        foreach (['ban', 'rec', 'hide', 'dict', 'popular'] as $k) Cache::forget($this->key($k));
        $this->memo = [];
    }

    /** 검색어 · 태그 비교용: 소문자 · 앞뒤 공백 · 맨 앞 # 제거, 공백 하나로 */
    public static function norm(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s), 'UTF-8');
        $s = ltrim($s, '#');
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** 금칙어 비교용: 글자 · 숫자만(띄어쓰기 · 기호 제거) */
    public static function compact(?string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $s, 'UTF-8'));
    }

    // ── 운영자 단어 ─────────────────────────────

    /** @return string[] */
    public function words(string $kind): array
    {
        return $this->memo['w:'.$kind] ??= Cache::remember($this->key($kind), 300, function () use ($kind) {
            try {
                return $this->db()->table('starttoo_search_words')
                    ->where('kind', $kind)->orderBy('sort')->orderBy('id')->pluck('word')->all();
            } catch (\Illuminate\Database\QueryException $e) {
                return []; // 마이그레이션(000071) 전 배포
            }
        });
    }

    public function add(string $kind, string $word): bool
    {
        $word = self::norm($word);
        if ($word === '' || !in_array($kind, self::KINDS, true)) return false;
        $sort = (int) $this->db()->table('starttoo_search_words')->where('kind', $kind)->max('sort') + 1;
        $ok = $this->db()->table('starttoo_search_words')->insertOrIgnore(['kind' => $kind, 'word' => mb_substr($word, 0, 50),
            'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]) > 0;
        $this->flush();
        return $ok;
    }

    public function remove(string $kind, string $word): void
    {
        $this->db()->table('starttoo_search_words')->where('kind', $kind)->where('word', self::norm($word))->delete();
        $this->flush();
    }

    // ── 금칙어 ─────────────────────────────────

    /** 글에 든 금칙어(없으면 null) */
    public function findBanned(?string $text): ?string
    {
        $c = self::compact($text);
        if ($c === '') return null;
        // 금칙어 수천 개: 비교용 글자는 요청마다 한 번만 만든다
        $bans = $this->memo['banc'] ??= array_filter(array_combine($this->words('ban'), array_map([self::class, 'compact'], $this->words('ban'))) ?: [], fn ($b) => $b !== '');
        foreach ($bans as $ban => $b) {
            if (str_contains($c, $b)) return (string) $ban;
        }
        return null;
    }

    /**
     * 금칙어가 있으면 422(CONTENT_BANNED)로 막는다. $fields = ['닉네임' => '…', '내용' => '…']
     * 앱은 message 를 그대로 보여 준다.
     */
    public function assertClean(array $fields): void
    {
        foreach ($fields as $label => $text) {
            foreach ((array) $text as $one) {
                if (!is_string($one)) continue;
                if ($this->findBanned($one) !== null) {
                    throw new HttpResponseException(response()->json(['code' => 'CONTENT_BANNED',
                        'message' => "{$label}에 사용할 수 없는 단어가 들어 있어요. 고쳐서 다시 시도해주세요."], 422));
                }
            }
        }
    }

    // ── 검색어 기록 · 인기 검색어 ───────────────────

    /** 검색어 1건 기록(회원 구분 없이 단어 · 시각만). 금칙어 · 너무 긴 말은 기록하지 않는다 */
    public function log(?string $q): void
    {
        $w = self::norm($q);
        if ($w === '' || mb_strlen($w) > 50 || $this->findBanned($w) !== null) return;
        try {
            $this->db()->table('starttoo_search_logs')->insert(['word' => $w, 'created_at' => now()]);
        } catch (\Illuminate\Database\QueryException $e) {
            // 마이그레이션(000071) 전 배포: 검색은 그대로 둔다
        }
    }

    /**
     * 인기 검색어(최근 24시간) — 1시간마다 다시 센다.
     * $withHidden: 운영 콘솔용(숨긴 것도 「숨김」 표시로 포함). 앱에는 숨김 · 금칙어를 빼고 준다.
     * @return array<int, array{word: string, count: int, rank: ?int, move: string, hidden: bool}>
     */
    public function popular(int $limit = 10, bool $withHidden = false): array
    {
        $rows = Cache::remember($this->key('popular'), 3600, function () {
            try {
                $now = $this->db()->table('starttoo_search_logs')->where('created_at', '>=', now()->subDay())
                    ->groupBy('word')->selectRaw('word, COUNT(*) n')->orderByDesc('n')->limit(40)->pluck('n', 'word')->all();
                $before = $this->db()->table('starttoo_search_logs')->whereBetween('created_at', [now()->subDays(2), now()->subDay()])
                    ->groupBy('word')->selectRaw('word, COUNT(*) n')->orderByDesc('n')->limit(60)->pluck('n', 'word')->all();
            } catch (\Illuminate\Database\QueryException $e) {
                return [];
            }
            $prevRank = array_flip(array_keys($before));
            $out = [];
            foreach ($now as $word => $n) $out[] = ['word' => (string) $word, 'count' => (int) $n, 'prev' => isset($prevRank[$word]) ? $prevRank[$word] + 1 : null];
            return $out;
        });
        $hidden = array_flip($this->words('hide'));
        $rank = 0;
        $out = [];
        foreach ($rows as $r) {
            $isHidden = isset($hidden[$r['word']]);
            if ($this->findBanned($r['word']) !== null) continue;
            if ($isHidden && !$withHidden) continue;
            $myRank = $isHidden ? null : ++$rank;
            $move = $r['prev'] === null ? 'new' : (($myRank !== null && $r['prev'] > $myRank) ? 'up '.($r['prev'] - $myRank)
                : (($myRank !== null && $r['prev'] < $myRank) ? 'down '.($myRank - $r['prev']) : 'same'));
            $out[] = ['word' => $r['word'], 'count' => $r['count'], 'rank' => $myRank, 'move' => $move, 'hidden' => $isHidden];
            // 보이는 순위가 $limit 개 찼으면 끝(콘솔은 그 사이 숨긴 것도 함께)
            if ($rank >= $limit) break;
        }
        return $out;
    }

    /** 30일 지난 검색어 기록 지우기(스케줄러) */
    public function prune(): int
    {
        return $this->db()->table('starttoo_search_logs')->where('created_at', '<', now()->subDays(self::LOG_DAYS))->delete();
    }

    // ── 태그 사전(동의어 · 숨김) ─────────────────────

    /** @return array<int, array{id: int, tag: string, synonyms: string[], hidden: bool}> */
    public function dictionary(): array
    {
        return $this->memo['dict'] ??= Cache::remember($this->key('dict'), 300, function () {
            try {
                return $this->db()->table('starttoo_tag_dictionary')->orderBy('tag')->get()->map(fn ($r) => [
                    'id' => (int) $r->id, 'tag' => (string) $r->tag,
                    'synonyms' => array_values(array_filter(json_decode((string) $r->synonyms, true) ?: [], 'is_string')),
                    'hidden' => (bool) $r->hidden,
                ])->all();
            } catch (\Illuminate\Database\QueryException $e) {
                return [];
            }
        });
    }

    /** 이 단어와 같은 뜻으로 묶인 말 전부(자기 자신 포함). 사전에 없으면 [단어] */
    public function variants(string $word): array
    {
        $w = self::norm($word);
        $tag = $this->maps()['canon'][$w] ?? null;
        if ($tag === null) return [$w];
        return array_values(array_keys(array_filter($this->maps()['canon'], fn ($t) => $t === $tag)));
    }

    /** 대표 태그(동의어면 대표로 바꾼다) */
    public function canonical(string $tag): string
    {
        $w = self::norm($tag);
        return $this->maps()['canon'][$w] ?? $w;
    }

    /** 숨긴 태그(대표 · 동의어 모두)와 금칙어가 든 태그는 인기 태그 · 스타일 탐색에 보이지 않는다 */
    public function tagVisible(string $tag): bool
    {
        $w = self::norm($tag);
        if (isset($this->maps()['hidden'][$w])) return false;
        return ($this->memo['ok:'.$w] ??= $this->findBanned($w) === null);
    }

    /** @param string[] $synonyms */
    public function saveTag(?int $id, string $tag, array $synonyms, bool $hidden): void
    {
        $tag = self::norm($tag);
        $syn = array_values(array_unique(array_filter(array_map([self::class, 'norm'], $synonyms), fn ($s) => $s !== '' && $s !== $tag)));
        $values = ['tag' => mb_substr($tag, 0, 50), 'synonyms' => json_encode(array_slice($syn, 0, 30), JSON_UNESCAPED_UNICODE),
            'hidden' => $hidden, 'updated_at' => now()];
        if ($id) $this->db()->table('starttoo_tag_dictionary')->where('id', $id)->update($values);
        else $this->db()->table('starttoo_tag_dictionary')->insertOrIgnore($values + ['created_at' => now()]);
        $this->flush();
    }

    public function toggleTag(int $id): ?bool
    {
        $row = $this->db()->table('starttoo_tag_dictionary')->where('id', $id)->first();
        if (!$row) return null;
        $this->db()->table('starttoo_tag_dictionary')->where('id', $id)->update(['hidden' => !$row->hidden, 'updated_at' => now()]);
        $this->flush();
        return !$row->hidden;
    }

    public function deleteTag(int $id): void
    {
        $this->db()->table('starttoo_tag_dictionary')->where('id', $id)->delete();
        $this->flush();
    }
}
