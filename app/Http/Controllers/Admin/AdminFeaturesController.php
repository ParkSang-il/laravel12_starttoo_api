<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\Features;
use App\Services\Starttoo\MediaUrls;
use App\Support\AdminUi as Ui;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * M-23 특집 관리(디자인 AdminFeatures): 목록 · 편집 · 작가 현황 · 성과 4탭.
 * 보기는 모든 관리자, 만들기 · 고치기 · 게시는 feature.manage(운영자 · 최고 관리자). 바꾼 내용은 감사 로그 「콘텐츠」에 남긴다.
 */
class AdminFeaturesController extends AdminBaseController
{
    private const STATUS = ['draft' => ['기획', 'gray'], 'inviting' => ['섭외 중', 'amber'], 'scheduled' => ['예약', 'blue'], 'live' => ['게시 중', 'green'], 'ended' => ['종료', 'gray']];
    private const CONSENT = ['pending' => 'amber', 'accepted' => 'green', 'declined' => 'red', 'expired' => 'gray', 'withdrawn' => 'gray', 'dropped' => 'gray'];

    private function features(): Features { return app(Features::class); }

    private static function pill(string $tone): string
    {
        $c = ['green' => 'background: #E3F4E9; color: #1D6B3A', 'amber' => 'background: #FFF1D6; color: #7A4F00', 'red' => 'background: #FDE4DE; color: #A3301A',
            'gray' => 'background: #ECEAE5; color: #55524C', 'blue' => 'background: #E3EEFF; color: #1F4F99', 'ink' => 'background: #141413; color: #F2EFEA'][$tone];
        return 'display: inline-flex; align-items: center; height: 24px; padding: 0 9px; border-radius: 12px; font-size: 12px; font-weight: 700; white-space: nowrap; flex-shrink: 0; '.$c;
    }

    /** 화면 상태: 기획 중인데 대기 제안이 있으면 「섭외 중」 */
    private function status(object $f, int $pending): array
    {
        $key = $f->status === 'draft' && $pending > 0 ? 'inviting' : $f->status;
        [$label, $tone] = self::STATUS[$key];
        if ($key === 'scheduled' && $f->starts_at) $label .= ' · '.Carbon::parse($f->starts_at)->timezone('Asia/Seoul')->format('n.j H:i');
        return [$label, self::pill($tone)];
    }

    public function index(Request $request): View
    {
        $id = (int) $request->query('id', 0);
        $f = $id ? $this->db()->table('starttoo_features')->where('id', $id)->first() : null;
        $tab = $f ? (in_array($request->query('tab'), ['edit', 'artists', 'stats'], true) ? $request->query('tab') : 'edit') : 'list';
        $can = $this->can($request, 'feature.manage');
        // 답을 기다리는 제안(보낸 것만. 보내기 전 제안은 「최종 보내기」 대기)
        $pendingBy = $this->db()->table('starttoo_feature_invites')->where('status', 'pending')->whereNotNull('sent_at')->groupBy('feature_id')->selectRaw('feature_id, count(*) as n')->pluck('n', 'feature_id');
        $data = ['tab' => $tab, 'can' => $can, 'f' => $f, 'kinds' => Features::KINDS, 'blockTypes' => Features::BLOCKS, 'placementLabels' => Features::PLACEMENTS,
            'pill' => fn ($t) => self::pill($t)];

        if (!$f) {
            $rows = $this->db()->table('starttoo_features')->orderByRaw("field(status, 'live', 'scheduled', 'draft', 'ended')")
                ->orderByRaw('discover_order is null')->orderBy('discover_order')->orderByDesc('starts_at')->orderByDesc('id')->limit(200)->get();
            $views = $this->db()->table('starttoo_feature_stats_daily')->groupBy('feature_id')->selectRaw('feature_id, sum(views) as v')->pluck('v', 'feature_id');
            $order = 0;
            $data['rows'] = $rows->map(function ($r) use ($pendingBy, $views, &$order) {
                [$label, $style] = $this->status($r, (int) ($pendingBy[$r->id] ?? 0));
                $placements = json_decode((string) $r->placements, true) ?: [];
                $inCarousel = in_array($r->status, ['live', 'scheduled'], true) && in_array('discover', $placements, true);
                return ['id' => $r->id, 'title' => $r->title, 'kind' => Features::KINDS[$r->kind] ?? $r->kind, 'period' => Features::period($r),
                    'status' => $label, 'statusStyle' => $style, 'views' => isset($views[$r->id]) ? number_format((int) $views[$r->id]) : '—',
                    'order' => $inCarousel ? ++$order : null, 'movable' => in_array($r->status, ['live', 'scheduled'], true),
                    'href' => route('admin.features', ['id' => $r->id])];
            })->all();
            return view('admin.features', $data);
        }

        [$label, $style] = $this->status($f, (int) ($pendingBy[$f->id] ?? 0));
        $data += ['statusLabel' => $label, 'statusStyle' => $style, 'pending' => (int) ($pendingBy[$f->id] ?? 0),
            // 최종 보내기를 기다리는 작가 수(편집 · 작가 현황 탭의 「최종 보내기」 버튼)
            'unsent' => $this->features()->unsentCount((int) $f->id), 'sendAction' => route('admin.features.send', $f->id),
            'isSample' => str_starts_with((string) $f->slug, 'sample-'),
            'checks' => $this->features()->checks($f), 'cover' => app(MediaUrls::class)->url($f->cover_path, 600),
            'tags' => implode(' ', array_map(fn ($t) => '#'.$t, json_decode((string) $f->tags, true) ?: [])),
            'placements' => json_decode((string) $f->placements, true) ?: [],
            'startsAt' => $f->starts_at ? Carbon::parse($f->starts_at)->timezone('Asia/Seoul')->format('Y-m-d\TH:i') : '',
            'endsAt' => $f->ends_at ? Carbon::parse($f->ends_at)->timezone('Asia/Seoul')->format('Y-m-d\TH:i') : '',
            'tabHref' => fn ($t) => route('admin.features', ['id' => $f->id, 'tab' => $t])];
        $data['allOk'] = collect($data['checks'])->every(fn ($c) => $c['ok']);

        if ($tab === 'edit') {
            $blocks = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $f->id)->orderBy('position')->orderBy('id')->get();
            $counts = $this->features()->blockCounts($f);
            $all = $this->db()->table('starttoo_feature_items')->where('feature_id', $f->id)->groupBy('block_id')->selectRaw('block_id, count(*) as n')->pluck('n', 'block_id');
            $selId = (int) $request->query('block', $blocks->first()->id ?? 0);
            $data['blocks'] = $blocks->map(function ($b) use ($counts, $all, $selId, $f) {
                [$name, $min, , $itemType] = Features::BLOCKS[$b->type];
                // 항목 블록(작가 · 작품 · 도안 · 무빙)은 게시할 항목이 0개면 공개 목록에서 빠져 개수가 없다 → 0으로 본다
                // (이전엔 「설정 · 부족」으로 떠서 글 · 버튼 블록처럼 보였다)
                $n = $counts[$b->id] ?? ($itemType !== null ? 0 : null);
                $total = (int) ($all[$b->id] ?? 0);
                $short = $min > 0 && (int) $n < $min && !$b->is_hidden;
                $sub = match (true) {
                    $n !== null && $min > 0 => "게시 {$n} / 최소 {$min}".($total > $n ? " · 담김 {$total}" : ''),
                    $n !== null => "담김 {$total}",
                    $b->type === 'hero' => '대표 이미지 · 제목 · 소개',
                    default => '설정',
                };
                return ['id' => $b->id, 'type' => $b->type, 'name' => $name, 'sub' => $sub.($short ? ' · 부족' : ''), 'short' => $short,
                    'hidden' => (bool) $b->is_hidden, 'on' => $b->id === $selId, 'href' => route('admin.features', ['id' => $f->id, 'block' => $b->id])];
            })->all();
            $sel = $blocks->firstWhere('id', $selId);
            if ($sel) {
                $settings = json_decode((string) $sel->settings, true) ?: [];
                $preview = collect($this->features()->blocks($f, null, false))->firstWhere('id', $sel->id);
                $q = trim((string) $request->query('q', ''));
                $data['sel'] = [
                    'id' => $sel->id, 'type' => $sel->type, 'name' => Features::BLOCKS[$sel->type][0], 'settings' => $settings,
                    'rule' => match ($sel->type) {
                        'artists' => '1~12명 · 1명이면 크게 소개 · 다 담은 뒤 「최종 보내기」를 눌러야 특집 제안이 가요', 'works' => '1~30개 · 1개면 크게 소개', 'stencils' => '도안만 · 최소 2개', 'shorts' => '최소 2개',
                        'hero' => '대표 이미지 필수', 'text' => '## 소제목 · > 인용 · 빈 줄로 문단', 'faq' => '한 줄에 「질문 | 답」', 'button' => '상담 요청 · 특집 목록',
                        'related' => '비우면 같은 종류 · 태그 자동', default => '',
                    },
                    'faqText' => implode("\n", array_map(fn ($i) => ($i['q'] ?? '').' | '.($i['a'] ?? ''), $settings['items'] ?? [])),
                    'slugsText' => implode(' ', $settings['slugs'] ?? []),
                    'hasItems' => Features::BLOCKS[$sel->type][3] !== null,
                    'items' => $this->blockItems($sel, $preview),
                    'q' => $q, 'candidates' => Features::BLOCKS[$sel->type][3] !== null && $request->has('q') ? $this->features()->candidates($sel, $q) : [],
                ];
            }
            $data['preview'] = $this->features()->blocks($f, null, false);
        } elseif ($tab === 'artists') {
            $items = $this->db()->table('starttoo_feature_items')->where('feature_id', $f->id)->get(['artist_id', 'item_type', 'block_id']);
            $blockType = $this->db()->table('starttoo_feature_blocks')->where('feature_id', $f->id)->pluck('type', 'id');
            $data['invites'] = $this->db()->table('starttoo_feature_invites as v')->join('starttoo_users as u', 'u.id', '=', 'v.artist_id')
                ->leftJoin('starttoo_shops as s', 's.user_id', '=', 'v.artist_id')->where('v.feature_id', $f->id)
                ->orderByRaw("field(v.status, 'pending', 'declined', 'expired', 'withdrawn', 'dropped', 'accepted')")->orderBy('v.id')
                ->get(['v.*', 'u.nickname', 's.studio_name'])->map(function ($v) use ($items, $blockType) {
                    $mine = $items->where('artist_id', $v->artist_id);
                    $parts = [];
                    foreach (['artists' => '작가 카드', 'works' => '작품', 'stencils' => '도안', 'shorts' => '무빙'] as $t => $l) {
                        $n = $mine->filter(fn ($i) => ($blockType[$i->block_id] ?? '') === $t)->count();
                        if ($n) $parts[] = $t === 'artists' ? $l : "{$l} {$n}";
                    }
                    return ['id' => $v->id, 'name' => $v->nickname.($v->studio_name ? ' · '.$v->studio_name : ''), 'works' => implode(' · ', $parts) ?: '—',
                        'sent' => match (true) {
                            !$v->sent_at => $v->status === 'pending' ? '보내기 전' : '—',
                            (bool) $v->needs_send => Ui::date($v->sent_at, 'm.d').' 보냄 · 다시 보낼 예정',
                            default => Ui::date($v->sent_at, 'm.d').' 보냄',
                        },
                        'due' => $v->status === 'pending' && $v->sent_at && $v->due_at ?Ui::date($v->due_at, 'm.d H:i').'까지' : ($v->responded_at ? Ui::date($v->responded_at, 'm.d').' 답함' : ''),
                        'consent' => !$v->sent_at && $v->status === 'pending' ? '보내기 전' : (Features::INVITE_LABELS[$v->status] ?? $v->status),
                        'consentStyle' => self::pill(!$v->sent_at && $v->status === 'pending' ? 'gray' : (self::CONSENT[$v->status] ?? 'gray')),
                        'reason' => ['expired' => '기한 지남', 'withdrawn' => '작가가 뺌', 'dropped' => '운영자가 뺌', 'declined' => ''][$v->status] ?? '',
                        'sns' => $v->status === 'accepted' ? ($v->sns ? '동의' : '안 함') : '—',
                        // 다시 요청 = 다음 최종 보내기 목록에 넣기(이미 넣었으면 버튼 없음)
                        'canResend' => $v->status !== 'accepted' && $v->status !== 'pending' && !$v->needs_send, 'resend' => route('admin.features.resend', $v->id)];
                })->all();
        } else {
            $data['stats'] = $this->features()->stats($f);
        }
        return view('admin.features', $data);
    }

    /** 편집 탭: 블록에 담긴 항목(대기 · 수락) + 동의 상태 + 담긴 원본이 숨겨져 빠진 항목 */
    private function blockItems(object $block, ?array $preview): array
    {
        $type = Features::BLOCKS[$block->type][3];
        if (!$type) return [];
        $shown = collect($preview['items'] ?? [])->keyBy(fn ($i) => (string) ($i['user_id'] ?? $i['id']));
        $rows = $this->db()->table('starttoo_feature_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.artist_id')
            ->leftJoin('starttoo_feature_invites as v', fn ($j) => $j->on('v.feature_id', '=', 'i.feature_id')->on('v.artist_id', '=', 'i.artist_id'))
            ->where('i.block_id', $block->id)->orderBy('i.position')->orderBy('i.id')->get(['i.*', 'u.nickname', 'v.status as consent']);
        return $rows->map(function ($r) use ($shown, $type) {
            $card = $shown->get((string) $r->item_id);
            // 담기만 하고 아직 보내지 않은 항목은 「보내기 전」
            $consent = $r->staged ? 'staged' : ($r->consent ?? 'pending');
            return ['id' => $r->id, 'round' => $type === 'artist',
                'name' => $card ? (($card['title'] ?? $card['nickname'] ?? '') ?: ($type === 'artist' ? $r->nickname : '제목 없음')) : '볼 수 없는 원본(숨김 · 삭제 · 비공개)',
                'sub' => $type === 'artist' ? ($card['place'] ?? '') : $r->nickname,
                'image' => $card['image_url'] ?? $card['avatar_url'] ?? $card['poster_url'] ?? null, 'missing' => !$card,
                'consent' => match ($consent) { 'pending' => '대기', 'staged' => '보내기 전', default => Features::INVITE_LABELS[$consent] ?? $consent },
                'consentStyle' => self::pill(self::CONSENT[$consent] ?? 'gray'),
                'up' => route('admin.features.item', [$r->id, 'up']), 'remove' => route('admin.features.item', [$r->id, 'remove']),
                // 작가 카드 한마디(작가 목록 블록만)
                'isArtist' => $type === 'artist', 'note' => (string) $r->note, 'noteAction' => route('admin.features.item', [$r->id, 'note'])];
        })->all();
    }

    private function back(int $id, array $q = []): RedirectResponse
    {
        return redirect(route('admin.features', ['id' => $id, ...$q]));
    }

    private function attempt(callable $fn): ?RedirectResponse
    {
        try { $fn(); return null; }
        catch (\InvalidArgumentException $e) { return back()->withErrors(['feature' => $e->getMessage()])->withInput(); }
    }

    public function store(Request $request): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $id = 0;
        if ($r = $this->attempt(function () use ($request, &$id) { $id = $this->features()->create($request->only('title', 'slug', 'kind'), $this->admin($request)->id); })) return $r;
        $this->audit($request, '콘텐츠', '특집 만들기', "특집 #{$id} · ".$request->input('title'));
        return $this->back($id)->with('status', '특집을 만들었어요. 대표 이미지와 기간을 정하고 블록을 채워주세요.');
    }

    public function meta(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $request->validate(['cover' => ['nullable', 'image', 'max:10240']], ['cover.image' => '대표 이미지는 사진 파일만 올릴 수 있어요.', 'cover.max' => '대표 이미지는 10MB까지 올릴 수 있어요.']);
        $bytes = $request->file('cover') ? (string) file_get_contents($request->file('cover')->getRealPath()) : null;
        $reopened = null;
        if ($r = $this->attempt(function () use ($request, $id, $bytes, &$reopened) {
            $reopened = $this->features()->saveMeta($id, $request->only('title', 'slug', 'kind', 'subtitle', 'badge', 'tags', 'starts_at', 'ends_at', 'placements'), $bytes);
        })) return $r;
        $this->audit($request, '콘텐츠', $reopened ? '특집 다시 열기' : '특집 정보 수정', "특집 #{$id} · ".$request->input('title').($bytes ? ' · 대표 이미지' : '').($reopened ? " · {$reopened}" : ''));
        return $this->back($id, ['block' => $request->input('block')])->with('status', match ($reopened) {
            'live' => '기간을 바꿔 특집을 다시 게시했어요.',
            'scheduled' => '기간을 바꿔 시작일에 다시 게시되도록 예약했어요.',
            'draft' => '기간을 바꿔 기획 상태로 되돌렸어요. 게시 조건을 채우고 예약 게시해주세요.',
            default => '특집 정보를 저장했어요.',
        });
    }

    public function addBlock(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $block = 0;
        if ($r = $this->attempt(function () use ($request, $id, &$block) { $block = $this->features()->addBlock($id, (string) $request->input('type')); })) return $r;
        $this->audit($request, '콘텐츠', '특집 블록 추가', "특집 #{$id} · ".(Features::BLOCKS[$request->input('type')][0] ?? ''));
        return $this->back($id, ['block' => $block])->with('status', '블록을 추가했어요.');
    }

    public function block(Request $request, int $block, string $action): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $b = null;
        if ($r = $this->attempt(function () use ($block, &$b) { $b = $this->features()->block($block); })) return $r;
        $label = Features::BLOCKS[$b->type][0];
        $message = null;
        if ($r = $this->attempt(function () use ($action, $block, $request, $label, &$message) {
            switch ($action) {
                case 'up': case 'down': $this->features()->moveBlock($block, $action === 'up' ? -1 : 1); break;
                case 'toggle': $message = $this->features()->toggleBlock($block) ? "{$label} 블록을 숨겼어요." : "{$label} 블록을 다시 보이게 했어요."; break;
                case 'delete': $this->features()->deleteBlock($block); $message = "{$label} 블록을 지웠어요."; break;
                case 'save': $this->features()->saveBlock($block, $request->only('title', 'body', 'label', 'action', 'columns', 'faq', 'slugs')); $message = "{$label} 블록을 저장했어요."; break;
                default: abort(404);
            }
        })) return $r;
        $this->audit($request, '콘텐츠', '특집 블록 '.['up' => '순서', 'down' => '순서', 'toggle' => '숨김 전환', 'delete' => '삭제', 'save' => '수정'][$action], "특집 #{$b->feature_id} · {$label}");
        $redirect = $this->back($b->feature_id, $action === 'delete' ? [] : ['block' => $block]);
        return $message ? $redirect->with('status', $message) : $redirect;
    }

    public function addItem(Request $request, int $block): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $b = null;
        if ($r = $this->attempt(function () use ($request, $block, &$b) {
            $b = $this->features()->block($block);
            $this->features()->addItem($block, (string) $request->input('item'), $request->input('message'));
        })) return $r;
        $this->audit($request, '콘텐츠', '특집 항목 담기', "특집 #{$b->feature_id} · ".Features::BLOCKS[$b->type][0].' · '.$request->input('item'));
        return $this->back($b->feature_id, ['block' => $block, 'q' => $request->input('q', '')])->with('status', '담았어요. 다 담은 뒤 「최종 보내기」를 누르면 작가별로 모아 특집 제안이 가요.');
    }

    public function item(Request $request, int $item, string $action): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $i = $this->db()->table('starttoo_feature_items')->where('id', $item)->first();
        abort_unless($i, 404);
        if ($action === 'up') $this->features()->moveItem($item, -1);
        elseif ($action === 'remove') {
            $this->features()->removeItem($item);
            $this->audit($request, '콘텐츠', '특집 항목 빼기', "특집 #{$i->feature_id} · {$i->item_type} {$i->item_id}");
        } elseif ($action === 'note') {
            // 작가 카드 한마디(앱 작가 카드 아래 「“…”」, 1명이면 FEAT-02C 큰 카드)
            if ($i->item_type !== 'artist') abort(404);
            $note = trim(str_replace(["\r\n", "\n"], ' ', (string) $request->input('note', '')));
            if (mb_strlen($note) > 200) return back()->withErrors(['feature' => '한마디는 200자까지 쓸 수 있어요.'])->withInput();
            $this->db()->table('starttoo_feature_items')->where('id', $i->id)->update(['note' => $note === '' ? null : $note, 'updated_at' => now()]);
            $this->audit($request, '콘텐츠', '특집 작가 한마디 수정', "특집 #{$i->feature_id} · 회원 {$i->artist_id}");
        } else abort(404);
        return $this->back($i->feature_id, ['block' => $i->block_id])->with('status', match ($action) {
            'remove' => '뺐어요.', 'note' => '한마디를 저장했어요.', default => '순서를 바꿨어요.',
        });
    }

    public function resend(Request $request, int $invite): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $v = null;
        if ($r = $this->attempt(function () use ($invite, &$v) { $v = $this->features()->resend($invite); })) return $r;
        $this->audit($request, '콘텐츠', '특집 제안 다시 요청', "특집 #{$v->feature_id} · 회원 {$v->artist_id}");
        return $this->back($v->feature_id, ['tab' => 'artists'])->with('status', '다시 보낼 목록에 넣었어요. 「최종 보내기」를 누르면 보내요.');
    }

    /** 최종 보내기: 담아 둔 항목을 작가별로 모아 특집 제안을 한 번에 보낸다 */
    public function send(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $data = $request->validate(['message' => ['nullable', 'string', 'max:500']]);
        $n = 0;
        if ($r = $this->attempt(function () use ($id, $data, &$n) { $n = $this->features()->sendInvites($id, $data['message'] ?? null); })) return $r;
        $this->audit($request, '콘텐츠', '특집 제안 최종 보내기', "특집 #{$id} · 작가 {$n}명");
        return $this->back($id, array_filter(['tab' => $request->input('tab'), 'block' => $request->input('block')]))
            ->with('status', "작가 {$n}명에게 특집 제안을 보냈어요. 작가 현황에서 답을 확인할 수 있어요.");
    }

    public function dropPending(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $n = $this->features()->dropPending($id);
        $this->audit($request, '콘텐츠', '특집 대기 항목 빼기', "특집 #{$id} · 작가 {$n}명");
        return $this->back($id, ['block' => $request->input('block')])->with('status', "답하지 않은 작가 {$n}명의 항목을 뺐어요.");
    }

    public function publish(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $state = '';
        if ($r = $this->attempt(function () use ($id, &$state) { $state = $this->features()->publish($id); })) return $r;
        $f = $this->features()->find($id);
        $when = Ui::date($f->starts_at, 'n월 j일 H:i');
        $this->audit($request, '콘텐츠', $state === 'live' ? '특집 게시' : '특집 예약 게시', "특집 #{$id} · {$f->title}".($state === 'live' ? '' : " · {$when}"));
        return $this->back($id)->with('status', $state === 'live' ? '특집을 게시했어요. 수락한 작가에게 알림을 보냈어요.' : "{$when}에 게시되도록 예약했어요.");
    }

    public function unpublish(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $state = '';
        if ($r = $this->attempt(function () use ($id, &$state) { $state = $this->features()->unpublish($id); })) return $r;
        $this->audit($request, '콘텐츠', $state === 'draft' ? '특집 예약 취소' : '특집 내리기', "특집 #{$id}");
        return $this->back($id)->with('status', $state === 'draft' ? '예약을 취소했어요. 다시 편집할 수 있어요.' : '특집을 내렸어요. 링크로만 볼 수 있어요.');
    }

    public function order(Request $request, int $id, string $dir): RedirectResponse
    {
        $this->need($request, 'feature.manage');
        $this->features()->moveDiscover($id, $dir === 'up' ? -1 : 1);
        $this->audit($request, '콘텐츠', '특집 발견 순서', "특집 #{$id} · ".($dir === 'up' ? '위로' : '아래로'));
        return redirect(route('admin.features'))->with('status', '발견 캐러셀 순서를 바꿨어요.');
    }
}
