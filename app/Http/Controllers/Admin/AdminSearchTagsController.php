<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\SearchWords;
use App\Support\AdminUi as Ui;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * M-18 검색 · 태그 관리(시안 ~/Downloads/starttoo-admin 2 search-tags).
 * 인기 검색어(최근 24시간, 숨기기) · 추천 검색어(10개) · 금칙어(닉네임 · 게시물 · 댓글 · 채팅 · 검색 · 태그 공통) · 스타일 태그 사전(동의어 · 노출).
 * 보기는 모든 관리자, 바꾸기는 search.manage(운영자 · 최고 관리자).
 */
class AdminSearchTagsController extends AdminBaseController
{
    private function words(): SearchWords { return app(SearchWords::class); }

    public function show(Request $request): View
    {
        $w = $this->words();
        $can = $this->can($request, 'search.manage');
        $popular = [];
        foreach ($w->popular(10, true) as $i => $p) {
            [$dir, $n] = array_pad(explode(' ', $p['move']), 2, '');
            $popular[] = [
                'word' => $p['word'], 'count' => number_format($p['count']), 'rank' => $p['hidden'] ? '-' : $p['rank'],
                'btn' => $p['hidden'] ? '다시 보이기' : '숨기기',
                'move' => $p['hidden'] ? '숨김' : ['up' => '▲ ' . $n, 'down' => '▼ ' . $n, 'same' => '−', 'new' => 'NEW'][$dir] ?? '',
                'moveStyle' => 'width: 44px; text-align: right; font-size: 12px; font-weight: 700; color: ' . (['up' => '#A3301A', 'down' => '#1F4F99', 'same' => '#77736B', 'new' => '#FF5A36'][$dir] ?? '#77736B'),
                'rowStyle' => 'min-height: 50px; padding: 6px 20px; border-top: 1px solid #F0EDE7; display: flex; align-items: center; gap: 12px' . ($p['hidden'] ? '; opacity: 0.45' : ''),
                'action' => route('admin.search-tags.popular', ['word' => $p['word']]),
            ];
        }
        $db = $this->db();
        $tags = [];
        foreach ($w->dictionary() as $d) {
            $variants = array_values(array_unique([SearchWords::norm($d['tag']), ...array_map([SearchWords::class, 'norm'], $d['synonyms'])]));
            // 작품 수: 대표 태그나 동의어가 붙은 공개 작품
            $count = $db->table('starttoo_artworks')->where('visibility', 'public')->where('moderation_hidden', false)
                ->where(function ($q) use ($variants) { foreach ($variants as $v) $q->orWhereJsonContains('tags', $v); })->count();
            $on = !$d['hidden'];
            $tags[] = ['id' => $d['id'], 'tag' => $d['tag'], 'syn' => $d['synonyms'] ? implode(' · ', array_map(fn ($s) => '#' . $s, $d['synonyms'])) : '동의어 없음',
                'synText' => implode(', ', $d['synonyms']), 'count' => number_format($count), 'on' => $on,
                'where' => $on ? '스타일 탐색 · 검색' : '숨김', 'aria' => '#' . $d['tag'] . ' 노출', 'track' => Ui::switchTrack($on, !$can),
                'action' => route('admin.search-tags.tag.toggle', $d['id']), 'saveAction' => route('admin.search-tags.tag.save', $d['id']),
                'deleteAction' => route('admin.search-tags.tag.delete', $d['id'])];
        }
        $ban = fn (string $x) => 'height: 30px; padding: 0 6px 0 12px; border-radius: 15px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; ' . Ui::pillColors('red');
        // 금칙어는 수천 개라 검색(?ban=)으로 찾고, 최근 추가 · 검색 결과 60개만 보여 준다
        $banQ = SearchWords::compact((string) $request->query('ban', ''));
        $allBans = $w->words('ban');
        $banList = $banQ === '' ? array_reverse($allBans) : array_values(array_filter($allBans, fn ($x) => str_contains(SearchWords::compact($x), $banQ)));
        return view('admin.search-tags', [
            'canManage' => $can,
            'popular' => $popular, 'knob' => Ui::KNOB, 'tags' => $tags,
            'recs' => array_map(fn ($x) => ['word' => $x, 'aria' => $x . ' 추천 검색어 삭제',
                'removeAction' => route('admin.search-tags.word.remove', ['kind' => 'rec', 'word' => $x])], $w->words('rec')),
            'recMax' => SearchWords::REC_MAX,
            'bans' => array_map(fn ($x) => ['word' => $x, 'style' => $ban($x), 'aria' => $x . ' 금칙어 삭제',
                'removeAction' => route('admin.search-tags.word.remove', ['kind' => 'ban', 'word' => $x])], array_slice($banList, 0, 60)),
            'banTotal' => count($allBans), 'banFound' => count($banList), 'banQ' => (string) $request->query('ban', ''),
            'addRecAction' => route('admin.search-tags.word.add', 'rec'),
            'addBanAction' => route('admin.search-tags.word.add', 'ban'),
            'addTagAction' => route('admin.search-tags.tag.save'),
        ]);
    }

    /** 인기 검색어 숨기기 · 다시 보이기 */
    public function togglePopular(Request $request): RedirectResponse
    {
        $this->need($request, 'search.manage');
        $word = SearchWords::norm((string) $request->query('word', ''));
        abort_if($word === '', 404);
        $hidden = in_array($word, $this->words()->words('hide'), true);
        $hidden ? $this->words()->remove('hide', $word) : $this->words()->add('hide', $word);
        $this->audit($request, '설정', ($hidden ? '인기 검색어 노출 · ' : '인기 검색어 숨김 · ') . $word, '검색 · 태그');
        return back()->with('status', $hidden ? "‘{$word}’를 인기 검색어에 다시 보여요" : "‘{$word}’를 인기 검색어에서 숨겼어요");
    }

    /** 추천 검색어 · 금칙어 추가 */
    public function addWord(Request $request, string $kind): RedirectResponse
    {
        $this->need($request, 'search.manage');
        abort_unless(in_array($kind, ['rec', 'ban'], true), 404);
        $data = $request->validate(['word' => ['required', 'string', 'max:' . ($kind === 'rec' ? 20 : 30)]],
            ['word.required' => '단어를 적어주세요.', 'word.max' => '단어가 너무 길어요.']);
        $word = SearchWords::norm($data['word']);
        if ($kind === 'rec' && count($this->words()->words('rec')) >= SearchWords::REC_MAX) {
            return back()->withErrors(['word' => '추천 검색어는 ' . SearchWords::REC_MAX . '개까지 둘 수 있어요.']);
        }
        if ($kind === 'rec' && $this->words()->findBanned($word) !== null) {
            return back()->withErrors(['word' => '금칙어가 든 단어는 추천 검색어로 쓸 수 없어요.']);
        }
        if (!$this->words()->add($kind, $word)) return back()->with('status', '이미 있는 단어예요');
        $label = $kind === 'rec' ? '추천 검색어' : '금칙어';
        $this->audit($request, '설정', "{$label} 추가", $word);
        return back()->with('status', "{$label} ‘{$word}’를 추가했어요");
    }

    public function removeWord(Request $request, string $kind): RedirectResponse
    {
        $this->need($request, 'search.manage');
        abort_unless(in_array($kind, ['rec', 'ban'], true), 404);
        $word = SearchWords::norm((string) $request->query('word', ''));
        $this->words()->remove($kind, $word);
        $label = $kind === 'rec' ? '추천 검색어' : '금칙어';
        $this->audit($request, '설정', "{$label} 삭제", $word);
        return back()->with('status', "{$label} ‘{$word}’를 지웠어요");
    }

    /** 태그 사전 추가 · 수정(동의어는 쉼표로 구분) */
    public function saveTag(Request $request, ?int $id = null): RedirectResponse
    {
        $this->need($request, 'search.manage');
        $data = $request->validate(['tag' => ['required', 'string', 'max:30'], 'synonyms' => ['nullable', 'string', 'max:500']],
            ['tag.required' => '태그를 적어주세요.']);
        $tag = SearchWords::norm($data['tag']);
        $syn = array_filter(array_map('trim', preg_split('/[,，\n]+/u', (string) ($data['synonyms'] ?? '')) ?: []));
        // 한 말은 한 묶음에만: 다른 태그(대표 · 동의어)에 이미 있는 말이면 막는다
        foreach ([$tag, ...$syn] as $one) {
            $n = SearchWords::norm($one);
            if ($n === '') continue;
            foreach ($this->words()->dictionary() as $d) {
                if ($d['id'] === $id) continue;
                if (in_array($n, array_map([SearchWords::class, 'norm'], [$d['tag'], ...$d['synonyms']]), true)) {
                    return back()->withErrors(['tag' => "‘{$one}’는 이미 #{$d['tag']} 묶음에 있어요."])->withInput();
                }
            }
        }
        $current = $id ? collect($this->words()->dictionary())->firstWhere('id', $id) : null;
        if ($id && !$current) abort(404);
        $this->words()->saveTag($id, $tag, $syn, (bool) ($current['hidden'] ?? false));
        $this->audit($request, '설정', ($id ? '태그 사전 수정 · #' : '태그 사전 추가 · #') . $tag, implode(', ', $syn));
        return back()->with('status', "#{$tag} 를 저장했어요");
    }

    public function toggleTag(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'search.manage');
        $visible = $this->words()->toggleTag($id);
        abort_if($visible === null, 404);
        $tag = collect($this->words()->dictionary())->firstWhere('id', $id)['tag'] ?? $id;
        $this->audit($request, '설정', ($visible ? '태그 노출 · #' : '태그 숨김 · #') . $tag, '검색 · 태그');
        return back();
    }

    public function deleteTag(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'search.manage');
        $tag = collect($this->words()->dictionary())->firstWhere('id', $id)['tag'] ?? null;
        abort_if($tag === null, 404);
        $this->words()->deleteTag($id);
        $this->audit($request, '설정', '태그 사전 삭제 · #' . $tag, '검색 · 태그');
        return back()->with('status', "#{$tag} 를 사전에서 뺐어요(작품의 태그는 그대로)");
    }
}
