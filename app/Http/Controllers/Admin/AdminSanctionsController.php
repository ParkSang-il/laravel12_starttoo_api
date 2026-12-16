<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\BookingCases;
use App\Services\Starttoo\RuleValues;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * 관리자 개편 2단계 · M-27 「제재 현황」(2026-12-16 A안). 보기 전용 화면이고, 처리는 기존 동작으로 보낸다.
 * - 예약 제한(고객 노쇼) · 노출 제한(작가 취소): 적용 예정(소명 대기) → 확정 대기(소명 기한 지남) → 적용 중 (표 starttoo_booking_restrictions)
 *   철회 · 확정 · 해제 → direct-bookings.restrict-decide · restrict-lift (BookingCases 가 행 잠금 + 상태 확인)
 * - 경고 · 이용 정지 · 영구 정지 · 중고거래 정지(표 starttoo_user_sanctions + 회원 상태) · 자격 철회(작가 신청 기록 revoked)는
 *   다른 화면에서 바로 적용되므로 「적용 중」 · 「지난 제재」에만 보인다. 해제 → members.sanction(정지 해제) · members.used-ban(0일)
 * - 경고는 기간이 없다: 작가 취소 누적 경고와 같은 90일 동안 「적용 중」에 보이고, 그 뒤 「지난 제재 · 만료」로 간다
 * - 소명은 1:1 문의로 받는다: 제재가 시작된 뒤(지난 제재는 끝나기 전까지) 그 회원이 남긴 첫 1:1 문의를 「소명 있음」으로 잇는다
 * - 아래 후보 카드: 예약 제한 후보(direct-bookings.restrict) · 작가 취소 누적 후보(direct-bookings.artist-cancel)
 * 모든 탭은 같은 UNION 목록(k_src · k_id · k_uid · k_at)을 30개씩 끊어 읽고, 한 페이지 분량만 종류별로 한 번에 채운다.
 */
class AdminSanctionsController extends AdminBaseController
{
    private const TABS = ['적용 예정', '확정 대기', '적용 중', '지난 제재'];
    private const KINDS = ['전체', '경고', '이용 정지', '영구 정지', '예약 제한', '노출 제한', '중고거래 정지', '자격 철회'];
    private const PER = 30;
    /** 경고를 「적용 중」에 두는 기간(일): 작가 취소 누적 경고 기준(sanction.artist_cancel_warn 「경고(90일)」)과 맞춘다 */
    private const WARN_DAYS = 90;
    private const KIND_PILL = ['경고' => 'gray', '이용 정지' => 'amber', '영구 정지' => 'red', '예약 제한' => 'blue', '노출 제한' => 'blue',
        '중고거래 정지' => 'amber', '자격 철회' => 'red'];
    private const STATE_PILL = ['적용 예정' => 'amber', '확정 대기' => 'amber', '적용 중' => 'red', '해제' => 'gray', '철회' => 'gray',
        '만료' => 'gray', '새 제재로 바뀜' => 'gray'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : '적용 예정';
        $kind = in_array($request->query('kind'), self::KINDS, true) ? $request->query('kind') : '전체';
        $page = $this->page($request);
        $db = $this->db();
        $now = now();

        // 탭 숫자(종류 칩과 상관없이 전체): 적용 예정 · 확정 대기는 한 번에, 적용 중은 같은 UNION 을 센다
        $planned = $db->table('starttoo_booking_restrictions')->where('status', 'planned')
            ->selectRaw('sum(case when appeal_until > ? then 1 else 0 end) as n_open, sum(case when appeal_until > ? then 0 else 1 end) as n_wait', [$now, $now])
            ->first();
        $counts = ['적용 예정' => (int) ($planned->n_open ?? 0), '확정 대기' => (int) ($planned->n_wait ?? 0),
            '적용 중' => $db->query()->fromSub($this->union($this->parts('적용 중', '전체')), 'x')->count()];

        // 이 탭 · 종류의 한 페이지(다음 페이지 확인용으로 하나 더)
        $keys = collect();
        if ($parts = $this->parts($tab, $kind)) {
            $q = $db->query()->fromSub($this->union($parts), 'x');
            // 적용 예정 · 확정 대기는 소명 기한이 이른 것(먼저 예정된 것)부터, 나머지는 최근 것부터
            in_array($tab, ['적용 예정', '확정 대기'], true) ? $q->orderBy('k_at') : $q->orderByDesc('k_at');
            $keys = $q->orderBy('k_src')->orderByDesc('k_id')->offset(($page - 1) * self::PER)->limit(self::PER + 1)->get();
        }
        $hasMore = $keys->count() > self::PER;
        $keys = $keys->take(self::PER);

        // 아래 후보 카드(회원 이름을 목록과 한 번에 읽으려고 먼저 구한다)
        $cases = app(BookingCases::class);
        $restrictQueue = $cases->noShowRestrictionQueue();
        $cancelQueue = $cases->artistCancelQueue();

        $userIds = $keys->pluck('k_uid')->merge(array_column($restrictQueue, 'customer_id'))->merge(array_column($cancelQueue, 'artist_id'))
            ->filter()->map(fn ($v) => (int) $v)->unique()->values();
        $users = $userIds->isEmpty() ? collect() : $db->table('starttoo_users')->whereIn('id', $userIds)
            ->get(['id', 'nickname', 'status', 'suspended_until', 'used_banned_until', 'artist_status'])->keyBy('id');

        $rows = $this->rows($keys, $tab, $users);

        return view('admin.sanctions', [
            'tabs' => array_map(fn (string $t) => ['label' => $t . (isset($counts[$t]) ? ' ' . $counts[$t] : ''),
                'href' => Ui::url(['tab' => $t, 'page' => null]), 'style' => Ui::tab($t === $tab), 'on' => $t === $tab], self::TABS),
            'kinds' => Ui::chips(self::KINDS, $kind, 'kind', ['page']),
            'rows' => $rows,
            'pages' => Ui::pages($page, $hasMore, $page + ($hasMore ? 1 : 0)),
            'showPages' => $page > 1 || $hasMore,
            'cands' => $this->candidates($restrictQueue, $cancelQueue, $users),
            'canDecide' => $this->can($request, 'case.decide'),
            'canSuspend' => $this->can($request, 'report.suspend'),
            'canUsedBan' => $this->can($request, 'used.ban'),
        ]);
    }

    /**
     * 탭 · 종류별 키 목록 쿼리들(UNION ALL 로 합친다). 열 이름은 실제 표의 열과 겹치지 않게 k_ 로 시작한다.
     * k_src: r 제한 · sus 이용/영구 정지 · used 중고거래 정지 · warn 경고 · rev 자격 철회
     * @return list<\Illuminate\Database\Query\Builder>
     */
    private function parts(string $tab, string $kind): array
    {
        $db = $this->db();
        $now = now();
        $wants = fn (string $k) => $kind === '전체' || $kind === $k;
        $parts = [];

        // 예약 제한 · 노출 제한(「적용 안 함」 none 은 제재가 아니라 뺀다)
        $rKinds = array_keys(array_filter(['booking' => $wants('예약 제한'), 'exposure' => $wants('노출 제한')]));
        if ($rKinds) {
            $r = $db->table('starttoo_booking_restrictions as r')->whereIn('r.kind', $rKinds);
            match ($tab) {
                '적용 예정' => $r->where('r.status', 'planned')->where('r.appeal_until', '>', $now),
                '확정 대기' => $r->where('r.status', 'planned')->where(fn ($w) => $w->whereNull('r.appeal_until')->orWhere('r.appeal_until', '<=', $now)),
                // BookingCases::activeRestrictions 와 같은 기준: 노출 제한은 sweep 전까지 기한이 지나도 적용 중
                '적용 중' => $r->where('r.status', 'active')->where(fn ($w) => $w->where('r.kind', 'exposure')->orWhere('r.until', '>', $now)),
                // 해제 · 철회 · 대체, 그리고 기간이 끝난 예약 제한(예약 제한은 끝나도 상태가 active 로 남는다)
                default => $r->where(fn ($w) => $w->whereIn('r.status', ['lifted', 'withdrawn', 'replaced'])
                    ->orWhere(fn ($x) => $x->where('r.status', 'active')->where('r.kind', 'booking')->where('r.until', '<=', $now))),
            };
            // k_at 은 시작 시각(소명 문의를 이 시각부터 찾는다). 소명 기간이 같아서 예정 탭은 오래된 순 = 기한이 이른 순
            $parts[] = $r->selectRaw("'r' as k_src, r.id as k_id, r.customer_id as k_uid, r.created_at as k_at");
        }
        // 나머지 제재는 바로 적용돼서 적용 예정 · 확정 대기가 없다
        if (!in_array($tab, ['적용 중', '지난 제재'], true)) return $parts;
        $active = $tab === '적용 중';
        $latest = fn (string $kinds) => "s.id = (select max(s2.id) from starttoo_user_sanctions s2 where s2.user_id = s.user_id and s2.kind in ({$kinds}))";

        // 이용 정지 · 영구 정지: 지금 정지된 회원의 마지막 정지 기록이 「적용 중」, 나머지 기록은 지난 제재
        if ($wants('이용 정지') || $wants('영구 정지')) {
            $q = $db->table('starttoo_user_sanctions as s')->leftJoin('starttoo_users as u', 'u.id', '=', 's.user_id')->whereIn('s.kind', ['suspend', 'ban']);
            $current = "(coalesce(u.status, '') = 'suspended' and " . $latest("'suspend', 'ban'") . ')';
            if ($active) {
                // 종류는 회원의 실제 상태로(끝나는 시각이 없으면 영구 정지)
                $q->whereRaw($current);
                if ($kind === '이용 정지') $q->whereNotNull('u.suspended_until');
                if ($kind === '영구 정지') $q->whereNull('u.suspended_until');
            } else {
                $q->whereRaw("not {$current}");
                if ($kind !== '전체') $q->where('s.kind', $kind === '영구 정지' ? 'ban' : 'suspend');
            }
            $parts[] = $q->selectRaw("'sus' as k_src, s.id as k_id, s.user_id as k_uid, s.created_at as k_at");
        }
        if ($wants('중고거래 정지')) {
            $q = $db->table('starttoo_user_sanctions as s')->leftJoin('starttoo_users as u', 'u.id', '=', 's.user_id')->where('s.kind', 'used_ban');
            $current = '(u.used_banned_until is not null and u.used_banned_until > ? and ' . $latest("'used_ban'") . ')';
            $active ? $q->whereRaw($current, [$now]) : $q->whereRaw("not {$current}", [$now]);
            $parts[] = $q->selectRaw("'used' as k_src, s.id as k_id, s.user_id as k_uid, s.created_at as k_at");
        }
        if ($wants('경고')) {
            $q = $db->table('starttoo_user_sanctions as s')->where('s.kind', 'warning')
                ->where('s.created_at', $active ? '>=' : '<', $now->copy()->subDays(self::WARN_DAYS));
            $parts[] = $q->selectRaw("'warn' as k_src, s.id as k_id, s.user_id as k_uid, s.created_at as k_at");
        }
        if ($wants('자격 철회')) {
            // 회원의 마지막 철회 기록(작가 신청 기록 status revoked)
            $last = fn (string $user) => '(select max(e2.id) from starttoo_artist_application_events e2 join starttoo_artist_applications a2 on a2.id = e2.application_id'
                . " where a2.user_id = {$user} and e2.status = 'revoked')";
            $parts[] = $active
                ? $db->table('starttoo_users as u')->where('u.artist_status', 'revoked')
                    ->selectRaw("'rev' as k_src, " . $last('u.id') . ' as k_id, u.id as k_uid, u.artist_revoked_at as k_at')
                // 다시 승인됐거나, 같은 회원의 더 나중 철회가 있는 기록
                : $db->table('starttoo_artist_application_events as e')->join('starttoo_artist_applications as a', 'a.id', '=', 'e.application_id')
                    ->leftJoin('starttoo_users as u', 'u.id', '=', 'a.user_id')->where('e.status', 'revoked')
                    ->whereRaw("not (coalesce(u.artist_status, '') = 'revoked' and e.id = " . $last('a.user_id') . ')')
                    ->selectRaw("'rev' as k_src, e.id as k_id, a.user_id as k_uid, e.created_at as k_at");
        }
        return $parts;
    }

    private function union(array $parts)
    {
        $first = array_shift($parts);
        foreach ($parts as $p) $first->unionAll($p);
        return $first;
    }

    /** 한 페이지 키를 화면 행으로: 종류별로 한 번씩만 읽는다 */
    private function rows(Collection $keys, string $tab, Collection $users): array
    {
        if ($keys->isEmpty()) return [];
        $db = $this->db();
        $cases = app(BookingCases::class);
        $ids = fn (array $src) => $keys->filter(fn ($k) => in_array($k->k_src, $src, true) && $k->k_id !== null)->pluck('k_id')->map(fn ($v) => (int) $v)->all();
        $rIds = $ids(['r']);
        $sIds = $ids(['sus', 'used', 'warn']);
        $evIds = $ids(['rev']);
        $restr = $rIds ? $db->table('starttoo_booking_restrictions')->whereIn('id', $rIds)->get()->keyBy('id') : collect();
        $sanc = $sIds ? $db->table('starttoo_user_sanctions')->whereIn('id', $sIds)->get()->keyBy('id') : collect();
        $events = $evIds ? $db->table('starttoo_artist_application_events as e')->join('starttoo_artist_applications as a', 'a.id', '=', 'e.application_id')
            ->whereIn('e.id', $evIds)->get(['e.id', 'e.application_id', 'e.note', 'e.created_at', 'a.user_id'])->keyBy('id') : collect();
        // 지난 정지 · 중고거래 정지가 어떻게 끝났는지: 같은 회원의 뒤 기록(해제 · 다음 정지)을 한 번에
        $later = collect();
        $pastS = $tab === '지난 제재' ? $keys->filter(fn ($k) => in_array($k->k_src, ['sus', 'used'], true)) : collect();
        if ($pastS->isNotEmpty()) {
            $later = $db->table('starttoo_user_sanctions')->whereIn('user_id', $pastS->pluck('k_uid')->unique()->values())
                ->whereIn('kind', ['suspend', 'ban', 'lift', 'used_ban', 'used_lift'])->where('id', '>', $pastS->min('k_id'))
                ->orderBy('id')->get(['id', 'user_id', 'kind', 'admin_id', 'created_at'])->groupBy('user_id');
        }
        $liftCandidates = in_array($tab, ['적용 예정', '확정 대기', '적용 중'], true) && $rIds ? array_flip($cases->liftCandidates()) : [];
        // 소명(1:1 문의): 이 페이지 회원들이 가장 이른 시작 뒤 남긴 문의를 한 번에
        $starts = $keys->pluck('k_at')->filter();
        $inquiries = $starts->isEmpty() ? collect() : $db->table('starttoo_inquiries')->whereIn('user_id', $keys->pluck('k_uid')->unique()->values())
            ->where('created_at', '>=', $starts->min())->orderBy('id')->get(['id', 'user_id', 'created_at'])->groupBy('user_id');
        $appeal = function (int $uid, mixed $from, mixed $to = null) use ($inquiries) {
            if (!$from) return null;
            $from = Carbon::parse($from);
            $to = $to ? Carbon::parse($to) : null;
            $i = collect($inquiries->get($uid, []))->first(fn ($i) => Carbon::parse($i->created_at)->gte($from) && (!$to || Carbon::parse($i->created_at)->lte($to)));
            return $i ? ['text' => '소명 있음 · 1:1 ' . Ui::ref('I', $i->id), 'href' => route('admin.inquiries', ['tab' => '전체', 'user' => $uid, 'sel' => $i->id])] : null;
        };
        $exposureDays = app(RuleValues::class)->int('sanction.artist_cancel_limit_days');
        $md = fn ($at) => Ui::date($at, 'm.d');
        $range = fn ($from, $to) => $md($from) . '~' . ($to ? $md($to) : '');

        $out = [];
        foreach ($keys as $k) {
            $uid = (int) $k->k_uid;
            $u = $users->get($uid);
            $row = ['who' => (in_array($u->artist_status ?? null, ['approved', 'revoked'], true) ? '작가 ' : '') . Ui::ref('U', $uid),
                'nick' => $u->nickname ?? null, 'href' => Ui::memberUrl($uid), 'note' => null, 'reasonHref' => null, 'tag' => null,
                'appeal' => '—', 'appealHref' => null, 'form' => null, 'link' => null];
            if ($k->k_src === 'r') {
                $r = $restr->get((int) $k->k_id);
                if (!$r) continue;
                $booking = $r->kind === 'booking';
                $row['kind'] = $booking ? '예약 제한' : '노출 제한';
                $row['reason'] = $booking ? "노쇼 인정 {$r->noshow_count}회" : "확정 후 작가 취소 {$r->noshow_count}건(최근 90일)";
                $memo = match ($r->status) {
                    'withdrawn' => $r->confirm_memo ? '철회 메모: ' . $r->confirm_memo : null,
                    'replaced' => $r->confirm_memo,
                    'lifted' => $r->lift_reason ? '해제 사유: ' . $r->lift_reason : null,
                    default => null,
                };
                $row['note'] = implode(' · ', array_filter([$r->reason ? '운영 메모: ' . $r->reason : null, $memo])) ?: null;
                $expired = $r->status === 'active' && $booking && $r->until && Carbon::parse($r->until)->lte(now());
                $row['state'] = match (true) {
                    $r->status === 'planned' => $r->appeal_until && Carbon::parse($r->appeal_until)->isFuture() ? '적용 예정' : '확정 대기',
                    $expired => '만료',
                    $r->status === 'active' => '적용 중',
                    $r->status === 'lifted' => $r->lifted_by ? '해제' : '만료',
                    $r->status === 'withdrawn' => '철회',
                    default => '새 제재로 바뀜',
                };
                if ($r->status === 'planned' || !$r->confirmed_at || in_array($r->status, ['withdrawn', 'replaced'], true)) {
                    $row['period'] = $r->status === 'planned'
                        ? ($booking ? "{$r->days}일(확정 후부터)" : "{$exposureDays}일(확정 후부터 · 자동 해제)")
                        : ($booking ? "{$r->days}일(적용 전)" : '적용 전');
                } else {
                    $row['period'] = ($booking ? "{$r->days}일 · " : '') . $range($r->confirmed_at, $r->until) . ($booking ? '' : ' · 자동 해제')
                        . ($r->status === 'lifted' && $r->lifted_by ? ' · ' . $md($r->lifted_at) . ' 해제' : '');
                }
                if ($r->status === 'planned') {
                    $a = $appeal($uid, $r->created_at);
                    $open = $row['state'] === '적용 예정';
                    $row['appeal'] = $a['text'] ?? ($open ? '소명 대기 · ' . Ui::date($r->appeal_until, 'm.d H:i') . '까지' : '소명 없음 · 기한 지남');
                    $row['appealHref'] = $a['href'] ?? null;
                    // 소명 기한 전에는 확정할 수 없다(decideRestriction 도 거절)
                    $row['form'] = ['perm' => 'decide', 'url' => route('admin.direct-bookings.restrict-decide', $r->id), 'hidden' => [], 'input' => 'memo', 'max' => 500,
                        'placeholder' => '소명 검토 메모', 'buttons' => array_values(array_filter([
                            ['decision', 'withdraw', '철회', false, '적용 예정을 철회할까요?'],
                            $open ? null : ['decision', 'confirm', '확정', true, '지금부터 적용할까요?'],
                        ]))];
                } elseif ($r->status === 'active' && !$expired) {
                    $a = $appeal($uid, $r->created_at);
                    $row['appeal'] = $a['text'] ?? '—';
                    $row['appealHref'] = $a['href'] ?? null;
                    $row['form'] = ['perm' => 'decide', 'url' => route('admin.direct-bookings.restrict-lift', $r->id), 'hidden' => [], 'input' => 'memo', 'max' => 300,
                        'placeholder' => '해제 사유', 'buttons' => [[null, null, '해제', false, '제한을 해제할까요?']]];
                } else {
                    $a = $appeal($uid, $r->created_at, $r->lifted_at ?? $r->confirmed_at ?? $r->until);
                    $row['appeal'] = $a['text'] ?? '—';
                    $row['appealHref'] = $a['href'] ?? null;
                }
                if (isset($liftCandidates[(int) $r->id])) $row['tag'] = '노쇼 취소로 기준 미만 · ' . ($r->status === 'planned' ? '철회' : '해제') . ' 후보';
            } elseif ($k->k_src === 'rev') {
                $e = $k->k_id !== null ? $events->get((int) $k->k_id) : null;
                $row['kind'] = '자격 철회';
                $row['reason'] = $e->note ?? '-';
                if ($tab === '적용 중') {
                    $row['state'] = '적용 중';
                    $row['period'] = '다시 승인할 때까지';
                    $a = $appeal($uid, $e->created_at ?? $k->k_at);
                    $row['appeal'] = $a['text'] ?? '—';
                    $row['appealHref'] = $a['href'] ?? null;
                    // 해제(다시 승인)는 작가 심사에서
                    if ($e) $row['link'] = ['label' => '작가 심사', 'href' => route('admin.artist-review', ['tab' => '전체', 'sel' => $e->application_id])];
                } else {
                    $row['state'] = '해제';
                    $row['period'] = $md($k->k_at) . ' 철회';
                }
            } else {
                $s = $sanc->get((int) $k->k_id);
                if (!$s) continue;
                $row['reason'] = Ui::refText($s->reason);
                if ($s->report_id) {
                    $row['note'] = '신고 #' . $s->report_id;
                    $row['reasonHref'] = route('admin.reports', ['tab' => '전체', 'sel' => $s->report_id]);
                }
                $active = $tab === '적용 중';
                if ($k->k_src === 'warn') {
                    $row['kind'] = '경고';
                    $end = Carbon::parse($s->created_at)->addDays(self::WARN_DAYS);
                    $row['state'] = $active ? '적용 중' : '만료';
                    $row['period'] = $active ? '기간 없음 · ' . $md($end) . '까지 표시' : '기간 없음 · ' . $md($s->created_at);
                    $a = $appeal($uid, $s->created_at, $end);
                } elseif ($active) {
                    if ($k->k_src === 'used') {
                        $row['kind'] = '중고거래 정지';
                        $row['period'] = "{$s->days}일 · " . $range($s->created_at, $u->used_banned_until ?? $s->until);
                        $row['form'] = ['perm' => 'used', 'url' => route('admin.members.used-ban', $uid), 'hidden' => ['days' => 0], 'input' => 'reason', 'max' => 500,
                            'placeholder' => '해제 사유', 'buttons' => [[null, null, '해제', false, '중고거래 정지를 해제할까요?']]];
                    } else {
                        // 종류 · 기간은 회원의 실제 상태로(더 긴 정지가 걸려 있으면 짧은 새 기록이 줄이지 않는다)
                        $ban = !($u->suspended_until ?? null);
                        $row['kind'] = $ban ? '영구 정지' : '이용 정지';
                        $row['period'] = $ban ? '영구' : ($s->days ? "{$s->days}일 · " : '') . $range($s->created_at, $u->suspended_until);
                        $row['form'] = ['perm' => 'suspend', 'url' => route('admin.members.sanction', $uid), 'hidden' => ['penalty' => '정지 해제'], 'input' => 'reason', 'max' => 500,
                            'placeholder' => '해제 사유', 'buttons' => [[null, null, '해제', false, '정지를 해제할까요?']]];
                    }
                    $row['state'] = '적용 중';
                    $a = $appeal($uid, $s->created_at);
                } else {
                    [$state, $endedAt] = $this->ending($s, $later->get($s->user_id, collect()));
                    $row['kind'] = ['used_ban' => '중고거래 정지', 'ban' => '영구 정지'][$s->kind] ?? '이용 정지';
                    $row['state'] = $state;
                    $row['period'] = $s->kind === 'ban' ? '영구' . ($endedAt ? ' · ' . $range($s->created_at, $endedAt) : '')
                        : ($s->days ? "{$s->days}일 · " : '') . $range($s->created_at, $s->until)
                            . ($state === '해제' && $endedAt ? ' · ' . $md($endedAt) . ' 해제' : '');
                    $a = $appeal($uid, $s->created_at, $endedAt);
                }
                $row['appeal'] = $a['text'] ?? '—';
                $row['appealHref'] = $a['href'] ?? null;
            }
            $row['kindPill'] = Ui::pill(self::KIND_PILL[$row['kind']] ?? 'gray');
            $row['pill'] = Ui::pill(self::STATE_PILL[$row['state']] ?? 'gray');
            $out[] = $row;
        }
        return $out;
    }

    /**
     * 지난 정지 · 중고거래 정지가 끝난 방식: 뒤 기록이 운영자 해제면 「해제」, 자동 해제면 「만료」,
     * 끝나기 전에 다음 정지가 걸렸으면 「새 제재로 바뀜」, 뒤 기록이 없으면 기한으로 판단한다.
     * @return array{0:string, 1:mixed} [상태, 끝난 시각]
     */
    private function ending(object $s, Collection $later): array
    {
        $family = $s->kind === 'used_ban' ? ['used_ban', 'used_lift'] : ['suspend', 'ban', 'lift'];
        $next = $later->first(fn ($e) => $e->id > $s->id && in_array($e->kind, $family, true));
        $until = $s->until ? Carbon::parse($s->until) : null;
        if ($next && in_array($next->kind, ['lift', 'used_lift'], true)) {
            return $next->admin_id ? ['해제', $next->created_at] : ['만료', $until ?? $next->created_at];
        }
        if ($next) {
            if ($until && $until->lte(Carbon::parse($next->created_at))) return ['만료', $until];
            return ['새 제재로 바뀜', $next->created_at];
        }
        return [$until && $until->isPast() ? '만료' : '해제', $until];
    }

    /** 아래 후보 카드 두 개(기준 숫자는 규칙 값에서) */
    private function candidates(array $restrictQueue, array $cancelQueue, Collection $users): array
    {
        $rules = app(RuleValues::class);
        $who = fn (int $id, bool $artist) => ($artist ? '작가 ' : '') . Ui::ref('U', $id) . (($n = $users->get($id)->nickname ?? null) ? ' · ' . $n : '');
        // 후보 고객의 인정 노쇼 예약 번호(한 번에)
        $noshowBookings = $restrictQueue ? $this->db()->table('starttoo_booking_cases')->where('kind', 'noshow')->where('status', 'accepted')
            ->where('decided_at', '>=', now()->subDays(365))->whereIn('customer_id', array_column($restrictQueue, 'customer_id'))
            ->orderBy('decided_at')->get(['customer_id', 'booking_id'])->groupBy('customer_id') : collect();
        $restrict = array_map(function ($r) use ($who, $noshowBookings) {
            $bookings = collect($noshowBookings->get($r['customer_id'], []))->map(fn ($c) => Ui::ref('B', $c->booking_id))->implode(' · ');
            return ['who' => $who($r['customer_id'], false), 'href' => Ui::memberUrl($r['customer_id']),
                'detail' => "1년 안 노쇼 인정 {$r['count']}회" . ($bookings ? " · {$bookings}" : '') . " → 예약 제한 {$r['days']}일",
                'extra' => $r['planned_days'] ? "{$r['planned_days']}일 적용 예정이 있어요 · 제안하면 「새 제재로 바뀜」" : null,
                'url' => route('admin.direct-bookings.restrict', $r['customer_id']),
                'buttons' => [['days', 0, '제안 안 함', false, '예약 제한을 제안하지 않을까요?'],
                    ['days', $r['days'], "예약 제한 {$r['days']}일 제안", true, "예약 제한 {$r['days']}일을 적용 예정으로 둘까요? 고객에게 소명 안내가 가요."]]];
        }, $restrictQueue);
        // 작가 취소 누적 「제안 안 함」(skip): 넘긴 기록을 남기고, 넘긴 뒤 새 작가 취소가 생기면 다시 후보
        $cancel = array_map(fn ($c) => ['who' => $who($c['artist_id'], true), 'href' => Ui::memberUrl($c['artist_id']),
            'detail' => "최근 90일 예약 확정 후 취소 {$c['count']}건 → " . ($c['level'] === 'limit' ? '노출 제한' : '경고'), 'extra' => null,
            'url' => route('admin.direct-bookings.artist-cancel', $c['artist_id']),
            'buttons' => [['level', 'skip', '제안 안 함', false, '이번 누적은 제안하지 않을까요? 새 취소가 생기면 다시 후보에 올라요.'],
                ['level', $c['level'], $c['level'] === 'limit' ? '노출 제한 제안' : '경고 제안', true,
                $c['level'] === 'limit' ? '노출 제한을 적용 예정으로 둘까요? 작가에게 소명 안내가 가요.' : '경고를 바로 기록할까요?']]], $cancelQueue);
        return [
            ['title' => '예약 제한 후보', 'count' => count($restrict), 'items' => $restrict,
                'hint' => '1년 안 노쇼 인정 ' . $rules->int('sanction.customer_noshow_30d') . '회 → 30일 · ' . $rules->int('sanction.customer_noshow_90d') . '회 이상 → 90일(서비스 약관 제40조)'],
            ['title' => '작가 취소 누적 후보', 'count' => count($cancel), 'items' => $cancel,
                'hint' => '최근 90일 예약 확정 후 취소 ' . $rules->int('sanction.artist_cancel_warn') . '건 → 경고 · ' . $rules->int('sanction.artist_cancel_limit') . '건 → 노출 제한'],
        ];
    }
}
