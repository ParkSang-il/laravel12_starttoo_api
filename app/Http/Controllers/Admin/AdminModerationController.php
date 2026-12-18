<?php

namespace App\Http\Controllers\Admin;

use App\Services\Starttoo\ArtistApplications;
use App\Services\Starttoo\IdentityVerifications;
use App\Services\Starttoo\MediaUrls;
use App\Services\Starttoo\Moderation;
use App\Services\Starttoo\OpenRequests;
use App\Services\Starttoo\Profiles;
use App\Services\Starttoo\Reports;
use App\Services\Starttoo\Sanctions;
use App\Services\Starttoo\UsedOperations;
use App\Support\AdminUi as Ui;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * 운영 콘솔 처리 화면: M-04 작가 심사 · M-05 콘텐츠 · M-06 신고함(신고 · 차단).
 * 처리는 서버 명령과 같은 서비스(ArtistApplications::review · Reports::moderate · Moderation)를 부른다.
 */
class AdminModerationController extends AdminBaseController
{
    /** 서비스의 작업자 식별자 규칙(문자 · 숫자 · _.@-)에 맞춘 관리자 이름 */
    private function operator(Request $request): string
    {
        $a = $this->admin($request);
        return mb_substr(preg_replace('/[^\p{L}\p{N}_.@-]+/u', '_', 'admin' . $a->id . '_' . $a->name), 0, 100);
    }

    // ================================================================ M-04 작가 심사

    private const ARTIST_TABS = ['대기' => ['submitted', 'reviewing'], '보완' => ['needs_changes'], '처리됨' => ['approved', 'rejected'], '전체' => null];
    private const ARTIST_LABEL = ['submitted' => '대기', 'reviewing' => '검토 중', 'needs_changes' => '보완 요청', 'approved' => '승인', 'rejected' => '반려'];
    private const ARTIST_KIND = ['submitted' => 'amber', 'reviewing' => 'blue', 'needs_changes' => 'amber', 'approved' => 'green', 'rejected' => 'red'];

    public function artistReview(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::ARTIST_TABS) ? (string) $request->query('tab') : '대기';
        $regions = array_column(app(Profiles::class)->options()['regions'], 'label', 'id');
        $urls = app(MediaUrls::class);

        $q = $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->select('a.id', 'a.user_id', 'a.status', 'a.region', 'a.submitted_at', 'a.revoke_due_at', 'u.nickname', 'u.avatar_path', 'u.artist_status');
        // 소명 대기 · D-n(기한까지 남은 날, 당일은 D-day)
        $dDay = function ($due): string {
            $days = (int) ceil(now()->diffInSeconds(\Illuminate\Support\Carbon::parse($due), false) / 86400);
            return '소명 대기 · ' . ($days > 0 ? 'D-' . $days : 'D-day');
        };
        if (self::ARTIST_TABS[$tab]) $q->whereIn('a.status', self::ARTIST_TABS[$tab]);
        // 대기는 먼저 들어온 순, 나머지는 최근 순
        $tab === '대기' ? $q->orderBy('a.submitted_at') : $q->orderByDesc('a.submitted_at');
        $list = $q->limit(100)->get();

        $selId = (int) $request->query('sel', 0);
        if (!$selId || !$this->db()->table('starttoo_artist_applications')->where('id', $selId)->exists()) $selId = (int) ($list->first()->id ?? 0);

        $apps = $list->map(fn ($a) => [
            'name' => $a->nickname ?? '-',
            'region' => $regions[$a->region] ?? $a->region,
            'date' => Ui::date($a->submitted_at, 'm.d'),
            'avatar' => $urls->url($a->avatar_path, 300),
            // 자격 철회: 신청서는 반려 상태로 두고(재신청 가능) 목록에는 「자격 철회」로 보인다. 소명 중이면 「소명 대기 · D-n」
            'status' => $a->revoke_due_at ? $dDay($a->revoke_due_at)
                : ($a->artist_status === 'revoked' && $a->status === 'rejected' ? '자격 철회' : (self::ARTIST_LABEL[$a->status] ?? $a->status)),
            'pill' => Ui::pill($a->revoke_due_at ? 'red' : (self::ARTIST_KIND[$a->status] ?? 'gray')),
            'href' => Ui::url(['sel' => $a->id, 'lic' => null]),
            'rowStyle' => 'width: 100%; min-height: 72px; padding: 12px 16px; border: 0; border-bottom: 1px solid #F0EDE7; display: flex; align-items: center; gap: 12px; '
                . ((int) $a->id === $selId ? 'background: #F4F2EE' : 'background: #FFFFFF'),
        ])->all();

        $sel = null;
        if ($selId) {
            $row = $this->db()->table('starttoo_artist_applications')->where('id', $selId)->first();
            $detail = app(ArtistApplications::class)->operatorDetail($selId);
            $user = $this->db()->table('starttoo_users')->where('id', $row->user_id)->first(['nickname', 'avatar_path', 'artist_status']);
            $licensed = $row->license_number_enc !== null || $row->license_path !== null;
            $canLicense = $this->can($request, 'license.view');
            $showLicense = $licensed && $canLicense && $request->boolean('lic');
            if ($showLicense) {
                $this->audit($request, '심사', '자격증 이미지 열람', "{$user->nickname} (U-{$row->user_id})");
            }
            $open = in_array($row->status, ['submitted', 'reviewing'], true);
            $approved = ($user->artist_status ?? null) === 'approved';
            // 기능별 권한: 지금 서버는 작가 승인 하나로 열린다. 화면에는 실제 상태만 보여 준다(바꿀 수 없음).
            $caps = array_map(fn ($c) => $c + ['track' => Ui::switchTrack($c['on'], true, 4, 42)], [
                ['id' => 'portfolio', 'label' => '포트폴리오 · 상점', 'note' => '작가 승인으로 열림', 'on' => $approved],
                ['id' => 'consultation', 'label' => '시술 상담', 'note' => config('starttoo.consultation_enabled') ? '작가 승인 + 상담 기능 켜짐' : '상담 기능 꺼짐', 'on' => $approved && config('starttoo.consultation_enabled')],
                ['id' => 'booking', 'label' => '예약', 'note' => '작가 승인으로 열림', 'on' => $approved],
                // 결제를 끈 동안은 회색 + 「결제 켜면 사용」(2026-12-16)
                ['id' => 'payment', 'label' => '결제', 'note' => Ui::paymentsOn() ? '결제 업체 연결 전' : Ui::PAYMENTS_OFF_NOTE, 'on' => false,
                    'off' => !Ui::paymentsOn()],
            ]);
            $sel = [
                'id' => $selId,
                'name' => $user->nickname ?? '-',
                'avatar' => $urls->url($user->avatar_path ?? null, 300),
                'real' => Ui::maskName(app(IdentityVerifications::class)->realName((int) $row->user_id)),
                // 업체 연동 전 임시 인증(STARTTOO_IDENTITY_DEV_ALLOWED): 입력값을 그대로 인증한 것이라 실명 · 나이가 확인되지 않았다
                'devIdentity' => app(IdentityVerifications::class)->providerOf((int) $row->user_id) === 'dev',
                'region' => $regions[$row->region] ?? $row->region,
                'uid' => Ui::ref('U', $row->user_id),
                'memberHref' => Ui::memberUrl($row->user_id),
                'shopHref' => $approved ? Ui::publicUrl('shop', $row->user_id) : null,
                'photos' => array_map(fn ($p) => $p['url'], $detail['photos'] ?? []),
                'works' => count($detail['photos'] ?? []),
                'link' => $row->portfolio_link ?: '-',
                'bio' => $row->bio,
                // 영어 상태 코드(PENDING 등)는 화면에서 뺐다(2026-12-16)
                'code' => ($user->artist_status ?? null) === 'revoked' && $row->status === 'rejected' ? '자격 철회'
                    : (self::ARTIST_LABEL[$row->status] ?? $row->status),
                'pill' => Ui::pill(self::ARTIST_KIND[$row->status] ?? 'gray'),
                'open' => $open,
                'note' => $row->review_note,
                'licensed' => $licensed,
                'licNumber' => $row->license_number_enc ? Ui::maskCode(Crypt::decryptString($row->license_number_enc)) : '-',
                'licUrl' => $showLicense && $row->license_path ? Storage::disk('starttoo')->temporaryUrl($row->license_path, now()->addMinutes(5)) : null,
                'licHref' => $licensed && $canLicense ? Ui::url(['lic' => 1]) : null,
                'licCode' => $licensed ? '제출됨 · 검토 필요' : (config('starttoo.artist_license_required') ? '미제출' : '제출 받지 않음'),
                'licPill' => Ui::pill($licensed ? 'amber' : 'gray'),
                'caps' => $caps,
                'decideAction' => route('admin.artist-review.decide', $selId),
                // 승인된 작가만 자격 철회 가능 · 철회된 회원은 표시만
                'approved' => $approved,
                'revoked' => ($user->artist_status ?? null) === 'revoked',
                'revokeAction' => route('admin.artist-review.revoke', $selId),
                // 소명 요청 중(7일 뒤 자동 철회) · 소명 인정으로 거두기
                'revokePending' => $row->revoke_requested_at ? [
                    'requested' => Ui::date($row->revoke_requested_at, 'm.d H:i'), 'due' => Ui::date($row->revoke_due_at, 'm.d H:i'),
                    'dday' => $dDay($row->revoke_due_at),
                    'reason' => $row->revoke_reason, 'operator' => $row->revoke_operator,
                    // 소명은 1:1 문의로 받는다 → 이 작가의 문의만 모아 보기
                    'inquiriesHref' => route('admin.inquiries', ['tab' => '전체', 'user' => $row->user_id]),
                ] : null,
                'revokeCancelAction' => route('admin.artist-review.revoke-cancel', $selId),
                'revokeConfirmAction' => route('admin.artist-review.revoke-confirm', $selId),
            ];
        }

        return view('admin.artist-review', [
            'tabs' => Ui::tabs(array_keys(self::ARTIST_TABS), $tab, 'tab', ['sel', 'lic']),
            'apps' => $apps,
            'sel' => $sel,
            'canDecide' => $this->can($request, 'artist.review'),
        ]);
    }

    public function decideArtist(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'artist.review');
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED,NEEDS_REVISION'],
            'reason' => ['required', 'string', 'max:1000'],
        ], ['reason.required' => '결정 사유를 입력해주세요.']);
        $status = ['APPROVED' => 'approved', 'REJECTED' => 'rejected', 'NEEDS_REVISION' => 'needs_changes'][$data['decision']];
        $row = $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.id', $id)->first(['a.user_id', 'a.status', 'u.nickname']);
        abort_unless($row, 404);
        try {
            app(ArtistApplications::class)->review($id, $status, $this->operator($request), trim($data['reason']));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }
        Ui::forgetBadges();
        $what = ['approved' => '작가 승인', 'rejected' => '작가 반려', 'needs_changes' => '보완 요청'][$status];
        $this->audit($request, '심사', $what, "{$row->nickname} (U-{$row->user_id})", ['status' => [$row->status, $status], 'reason' => trim($data['reason'])]);

        return back()->with('status', "{$row->nickname}님 · {$what} 처리했어요");
    }

    /**
     * 작가 자격 철회 = 소명 요청(작가 약관 제23조 제2항, 예외 없음). 7일 뒤 타이머가 철회를 실행한다:
     * 작품 숨김 · 미시술 결제 예약 · 박스페이 전액 환불 · 정산 보류 · 상담 종료 · 광고 중지 · 중고 글 숨김.
     */
    public function revokeArtist(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'artist.review');
        $data = $request->validate([
            'revoke_reason' => ['required', 'string', 'max:1000'],
        ], ['revoke_reason.required' => '철회 사유를 입력해주세요.']);
        $row = $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.id', $id)->first(['a.user_id', 'a.status', 'u.nickname']);
        abort_unless($row, 404);
        try {
            $done = app(ArtistApplications::class)->requestRevoke($id, $this->operator($request), trim($data['revoke_reason']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['revoke_reason' => $e->getMessage()]);
        }
        $this->audit($request, '심사', '작가 자격 철회 소명 요청', "{$row->nickname} (U-{$row->user_id})", ['reason' => trim($data['revoke_reason'])] + $done);

        return back()->with('status', "{$row->nickname}님께 소명 요청을 보냈어요. " . Ui::date($done['due_at'], 'm.d H:i') . '까지 소명을 받아들이지 않으면 자동으로 철회돼요');
    }

    /** 소명을 받아들여 철회 요청을 거둔다 */
    public function cancelRevokeArtist(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'artist.review');
        $data = $request->validate([
            'cancel_note' => ['required', 'string', 'max:1000'],
        ], ['cancel_note.required' => '거두는 사유(소명 내용)를 입력해주세요.']);
        $row = $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.id', $id)->first(['a.user_id', 'u.nickname']);
        abort_unless($row, 404);
        try {
            app(ArtistApplications::class)->cancelRevoke($id, $this->operator($request), trim($data['cancel_note']));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['cancel_note' => $e->getMessage()]);
        }
        $this->audit($request, '심사', '작가 자격 철회 요청 거둠', "{$row->nickname} (U-{$row->user_id})", ['note' => trim($data['cancel_note'])]);

        return back()->with('status', "{$row->nickname}님 · 철회를 취소했어요. 견적 · 결제 제한을 풀고 작가에게 알렸어요");
    }

    /** 철회 확정: 소명을 받아들이지 않으면 기한 전이라도 바로 철회한다(기한이 지나면 타이머가 같은 처리를 한다) */
    public function confirmRevokeArtist(Request $request, int $id): RedirectResponse
    {
        $this->need($request, 'artist.review');
        $data = $request->validate([
            'confirm_note' => ['required', 'string', 'max:1000'],
        ], ['confirm_note.required' => '확정 사유(소명을 받아들이지 않는 이유)를 입력해주세요.']);
        $row = $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.id', $id)->first(['a.user_id', 'u.nickname']);
        abort_unless($row, 404);
        try {
            $done = app(ArtistApplications::class)->confirmRevoke($id, $this->operator($request), trim($data['confirm_note']), (int) $this->admin($request)->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['confirm_note' => $e->getMessage()]);
        }
        Ui::forgetBadges();
        $this->audit($request, '심사', '작가 자격 철회 확정', "{$row->nickname} (U-{$row->user_id})", ['note' => trim($data['confirm_note'])] + $done);

        // 결제를 끈 동안은 환불 · 박스페이 · 정산 건수를 알림에 넣지 않는다(2026-12-16)
        return back()->with('status', "{$row->nickname}님 · 자격 철회를 확정했어요"
            . (Ui::paymentsOn() ? ". 환불 예약 {$done['reservations']}건 · 박스페이 {$done['projects']}건 · 정산 보류 {$done['held']}건" : ''));
    }

    // ================================================================ M-05 콘텐츠

    // 무빙: 영상이 붙은 작품 · 도안 · 게시물(docs/video.md)
    // 중고거래(작가 전용 장비 거래): 기획안 「운영 콘솔」 — 새 메뉴 없이 이 화면의 탭으로
    // 중고거래 글은 「중고거래 관리 › 판매 글」에서 본다(2026-12-08 이동). 상세(contents.show)는 같이 쓴다
    private const CONTENT_TABS = ['전체', '작품', '도안', '피팅 도안', '무빙', '게시물', '리뷰', '커뮤니티'];
    private const CONTENT_STATES = ['전체', '노출', '숨김', '삭제됨'];
    private const CONTENT_SORTS = ['최신 등록순', '신고 많은순'];
    private const CONTENT_PAGE = 24;
    private const KIND_LABEL = ['artwork' => '작품', 'design' => '도안', 'post' => '게시물', 'review' => '리뷰', 'community' => '커뮤니티', 'used' => '중고거래'];
    private const USED_CATEGORY = ['machine' => '머신', 'power' => '파워', 'grip' => '그립·튜브', 'furniture' => '가구·조명', 'drawing' => '드로잉 도구', 'etc' => '기타'];
    private const USED_STATUS = ['selling' => '판매 중', 'reserved' => '예약 중', 'sold' => '거래 완료'];

    /** 콘텐츠 종류별 조회를 같은 열로 맞춘다(전체 탭은 UNION) */
    private function contentQueries(string $tab, string $term, ?int $author = null)
    {
        $db = $this->db();
        $reports = fn (string $type, string $col) => "(select count(*) from starttoo_reports r where r.target_type = '{$type}' and r.target_id = {$col})";
        $pending = fn (string $type, string $col) => "(select count(*) from starttoo_reports r where r.target_type = '{$type}' and r.target_id = {$col} and r.status = 'pending')";
        $parts = [];
        // 무빙 탭: 게시된 영상이 있는 작품 · 게시물만
        $video = fn (string $type, string $col) => fn ($w) => $w->selectRaw('1')->from('starttoo_videos as vd')
            ->where('vd.published_type', $type)->whereColumn('vd.published_id', $col)->where('vd.status', 'published');
        if (in_array($tab, ['전체', '작품', '도안', '피팅 도안', '무빙'], true)) {
            $q = $db->table('starttoo_artworks as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
                ->selectRaw("'artwork' as ctype, CAST(a.id AS CHAR(36)) as cid, a.title as title, a.user_id as author_id, u.nickname as author, a.created_at as created_at,"
                    . " a.moderation_hidden as hidden, a.moderation_removed_at as removed_at, a.kind as kind, a.fit_blocked as fit_blocked, a.recommend_excluded as recommend_excluded,"
                    . " (select count(*) from starttoo_artwork_interactions x where x.artwork_id = a.id and x.kind = 'like') as likes,"
                    . " (select count(*) from starttoo_fit_results f where f.artwork_id = a.id) as fits, NULL as images,"
                    . " {$reports('artwork', 'a.id')} as reports, {$pending('artwork', 'a.id')} as pending");
            if ($tab === '작품') $q->where('a.kind', 'work');
            if (in_array($tab, ['도안', '피팅 도안'], true)) $q->where('a.kind', 'design');
            if ($tab === '무빙') $q->whereExists($video('artwork', 'a.id'));
            $parts[] = [$q, 'a.title', 'a.id', true, 'a.user_id'];
        }
        if (in_array($tab, ['전체', '게시물', '무빙'], true)) {
            $q = $db->table('starttoo_posts as p')->join('starttoo_users as u', 'u.id', '=', 'p.user_id')
                ->selectRaw("'post' as ctype, CAST(p.id AS CHAR(36)) as cid, SUBSTRING(p.content, 1, 80) as title, p.user_id as author_id, u.nickname as author, p.created_at as created_at,"
                    . " p.moderation_hidden as hidden, p.moderation_removed_at as removed_at, NULL as kind, 0 as fit_blocked, 0 as recommend_excluded,"
                    . " (select count(*) from starttoo_post_likes x where x.post_id = p.id) as likes, 0 as fits, NULL as images,"
                    . " {$reports('post', 'p.id')} as reports, {$pending('post', 'p.id')} as pending");
            if ($tab === '무빙') $q->whereExists($video('post', 'p.id'));
            $parts[] = [$q, 'p.content', 'p.id', true, 'p.user_id'];
        }
        if (in_array($tab, ['전체', '리뷰'], true)) {
            $q = $db->table('starttoo_reviews as v')->join('starttoo_users as u', 'u.id', '=', 'v.customer_id')
                ->selectRaw("'review' as ctype, CAST(v.id AS CHAR(36)) as cid, SUBSTRING(v.content, 1, 80) as title, v.customer_id as author_id, u.nickname as author, v.created_at as created_at,"
                    . " v.moderation_hidden as hidden, v.moderation_removed_at as removed_at, NULL as kind, 0 as fit_blocked, 0 as recommend_excluded,"
                    . " v.helpful_count as likes, 0 as fits, v.images as images,"
                    . " {$reports('review', 'v.id')} as reports, {$pending('review', 'v.id')} as pending");
            $parts[] = [$q, 'v.content', 'v.id', false, 'v.customer_id'];
        }
        if (in_array($tab, ['전체', '커뮤니티'], true)) {
            $q = $db->table('starttoo_community_posts as c')->join('starttoo_users as u', 'u.id', '=', 'c.user_id')
                ->selectRaw("'community' as ctype, CAST(c.id AS CHAR(36)) as cid, c.title as title, c.user_id as author_id, u.nickname as author, c.created_at as created_at,"
                    . " c.moderation_hidden as hidden, c.moderation_removed_at as removed_at, NULL as kind, 0 as fit_blocked, 0 as recommend_excluded,"
                    . " c.like_count as likes, 0 as fits, c.images as images,"
                    . " {$reports('community', 'c.id')} as reports, {$pending('community', 'c.id')} as pending");
            $parts[] = [$q, 'c.title', 'c.id', false, 'c.user_id'];
        }
        $out = [];
        foreach ($parts as [$q, $titleCol, $idCol, $uuid, $authorCol]) {
            // 회원 관리에서 오면: 그 회원이 쓴 것만
            if ($author) $q->where($authorCol, $author);
            if ($term !== '') {
                $like = '%' . addcslashes(mb_substr($term, 0, 40), '%_\\') . '%';
                $id = ltrim($term, '#');
                $q->where(function ($w) use ($like, $titleCol, $idCol, $id, $uuid) {
                    $w->where($titleCol, 'like', $like)->orWhere('u.nickname', 'like', $like);
                    if ($uuid ? \Illuminate\Support\Str::isUuid($id) : ctype_digit($id)) $w->orWhere($idCol, $uuid ? $id : (int) $id);
                });
            }
            $out[] = $q;
        }
        return $out;
    }

    public function contents(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::CONTENT_TABS, true) ? $request->query('tab') : '전체';
        $state = in_array($request->query('state'), self::CONTENT_STATES, true) ? $request->query('state') : '전체';
        $sort = in_array($request->query('sort'), self::CONTENT_SORTS, true) ? $request->query('sort') : '최신 등록순';
        $term = trim((string) $request->query('q', ''));
        $page = $this->page($request);
        $isFit = $tab === '피팅 도안';

        $author = ctype_digit((string) $request->query('author', '')) ? (int) $request->query('author') : null;
        $queries = $this->contentQueries($tab, $term, $author);
        $union = array_shift($queries);
        foreach ($queries as $q) $union->unionAll($q);
        $base = $this->db()->query()->fromSub($union, 'x');
        match ($state) {
            '노출' => $base->where('x.hidden', 0),
            '숨김' => $base->where('x.hidden', 1)->whereNull('x.removed_at'),
            '삭제됨' => $base->whereNotNull('x.removed_at'),
            default => null,
        };
        $total = (clone $base)->count();
        $sort === '신고 많은순' ? $base->orderByDesc('x.reports')->orderByDesc('x.created_at') : $base->orderByDesc('x.created_at');
        $rows = $base->offset(($page - 1) * self::CONTENT_PAGE)->limit(self::CONTENT_PAGE)->get();

        // 첫 사진(작품 · 게시물은 사진 표, 리뷰 · 커뮤니티는 JSON)
        $artworkIds = $rows->where('ctype', 'artwork')->pluck('cid')->all();
        $postIds = $rows->where('ctype', 'post')->pluck('cid')->all();
        $thumbs = ($artworkIds ? $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $artworkIds)->where('position', 0)->pluck('path', 'artwork_id')->all() : [])
            + ($postIds ? $this->db()->table('starttoo_post_images')->whereIn('post_id', $postIds)->where('position', 0)->pluck('path', 'post_id')->all() : []);
        // 무빙: 영상이 붙은 작품 · 게시물(카드에 ▶ 길이 · 영상 보기)
        $videos = [];
        if ($artworkIds || $postIds) {
            foreach ($this->db()->table('starttoo_videos')->where('status', 'published')
                ->where(fn ($w) => $w->where(fn ($a) => $a->where('published_type', 'artwork')->whereIn('published_id', $artworkIds ?: ['']))
                    ->orWhere(fn ($p) => $p->where('published_type', 'post')->whereIn('published_id', $postIds ?: [''])))
                ->get(['id', 'published_type', 'published_id', 'duration_ms']) as $v) {
                $s = (int) round($v->duration_ms / 1000);
                $videos["{$v->published_type}:{$v->published_id}"] = ['href' => route('admin.videos.play', $v->id),
                    'label' => intdiv($s, 60) . ':' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT)];
            }
        }
        $urls = app(MediaUrls::class);
        $tones = ['#D9D4CB', '#CFCAC1', '#E4E0D8', '#C9C4BA'];
        $kinds = ['노출' => 'green', '검토 중' => 'amber', '숨김' => 'gray', '삭제됨' => 'gray', '피팅 허용' => 'blue', '피팅 차단' => 'red', '추천 제외' => 'gray', '판매자 숨김' => 'gray'];

        $items = [];
        foreach ($rows->values() as $i => $x) {
            $path = $thumbs[$x->cid] ?? ((json_decode((string) $x->images, true) ?: [])[0] ?? null);
            $label = match (true) {
                $x->removed_at !== null => '삭제됨',
                (bool) $x->hidden => '숨김',
                $isFit => $x->fit_blocked ? '피팅 차단' : '피팅 허용',
                (bool) $x->recommend_excluded => '추천 제외',
                (int) $x->pending > 0 => '검토 중',
                default => '노출',
            };
            $kind = $x->ctype === 'artwork' ? ($x->kind === 'design' ? ($isFit ? '피팅 도안' : '도안') : '작품') : self::KIND_LABEL[$x->ctype];
            $video = $videos["{$x->ctype}:{$x->cid}"] ?? null;
            if ($video) $kind = '무빙 · ' . $kind;
            $title = trim(preg_replace('/\s+/u', ' ', (string) $x->title)) ?: '(내용 없음)';
            $items[] = [
                'video' => $video,
                'id' => "{$x->ctype}:{$x->cid}",
                'code' => $x->ctype === 'artwork' || $x->ctype === 'post' ? '#' . substr($x->cid, 0, 8) : '#' . $x->cid,
                'kind' => $kind, 'title' => mb_strimwidth($title, 0, 80, '…'),
                'author' => $x->author ?? '-', 'date' => Ui::date($x->created_at, 'm.d'),
                'authorHref' => Ui::memberUrl($x->author_id),
                // 공개 미리보기(앱 밖 공유 페이지): 숨김이 아닌 작품 · 게시물 · 커뮤니티 글만
                'publicHref' => !$x->hidden ? Ui::publicUrl($x->ctype, $x->cid) : null,
                'state' => $label, 'pill' => Ui::pill($kinds[$label] ?? 'gray'),
                'likesLabel' => ($isFit ? '피팅 ' . number_format((int) $x->fits) . '회' : ($x->ctype === 'review' ? '도움 ' : '좋아요 ') . number_format((int) $x->likes)),
                'reports' => number_format((int) $x->reports),
                'reportsHref' => (int) $x->reports > 0 ? route('admin.reports', ['st' => '전체', 'target' => "{$x->ctype}:{$x->cid}"]) : null,
                'aria' => mb_strimwidth($title, 0, 40, '…') . ' 선택',
                'href' => route('admin.contents.show', [$x->ctype, $x->cid]),
                'image' => $urls->url($path, 600),
                'thumb' => 'position: relative; aspect-ratio: 4 / 3; overflow: hidden; background: ' . $tones[$i % 4],
            ];
        }

        $cycle = fn (array $list, string $cur) => $list[(array_search($cur, $list, true) + 1) % count($list)];
        return view('admin.contents', [
            'tabs' => Ui::tabs(self::CONTENT_TABS, $tab, 'tab', ['page']),
            'items' => $items,
            'q' => $term,
            'stateLabel' => '노출 상태: ' . $state,
            'stateHref' => Ui::url(['state' => ($n = $cycle(self::CONTENT_STATES, $state)) === '전체' ? null : $n, 'page' => null]),
            'sortLabel' => $sort,
            'sortHref' => Ui::url(['sort' => ($n = $cycle(self::CONTENT_SORTS, $sort)) === '최신 등록순' ? null : $n, 'page' => null]),
            'isFit' => $isFit,
            'can' => [
                'hide' => $this->can($request, 'content.hide'),
                'delete' => $this->can($request, 'content.delete'),
                'recommend' => $this->can($request, 'content.recommend') && in_array($tab, ['전체', '작품', '도안'], true),
                'fit' => $this->can($request, 'content.fit') && $isFit,
            ],
            'pages' => Ui::pages($page, false, (int) ceil($total / self::CONTENT_PAGE)),
            'totalLabel' => '총 ' . number_format($total) . '개',
            'bulkAction' => route('admin.contents.bulk'),
        ]);
    }

    /**
     * 콘텐츠 상세: 사진 전체 · 본문 · 작성자 · 반응 수 · 노출 상태 · 받은 신고(최근 20건).
     * 숨김 · 다시 노출 · 삭제 · 추천 제외는 목록의 일괄 처리(contents.bulk)를 그대로 쓴다.
     */
    public function contentShow(Request $request, string $type, string $id): View
    {
        $moderation = app(Moderation::class);
        abort_unless(in_array($type, ['artwork', 'post', 'review', 'community', 'used'], true) && ($parsed = $moderation->parseKey("{$type}:{$id}")), 404);
        $id = $parsed[1];
        $db = $this->db();
        $urls = app(MediaUrls::class);
        $json = fn ($v) => json_decode((string) $v, true) ?: [];
        $meta = [];
        $images = [];
        switch ($type) {
            case 'artwork':
                $row = $db->table('starttoo_artworks')->where('id', $id)->first();
                abort_unless($row, 404);
                $authorId = $row->user_id;
                $title = (string) $row->title;
                $body = (string) ($row->description ?? '');
                $images = $db->table('starttoo_artwork_images')->where('artwork_id', $id)->orderBy('position')->pluck('path')->all();
                $meta = [
                    '종류' => $row->kind === 'design' ? '도안' : '작품',
                    '좋아요' => number_format($db->table('starttoo_artwork_interactions')->where('artwork_id', $id)->where('kind', 'like')->count()),
                    '저장' => number_format($db->table('starttoo_artwork_interactions')->where('artwork_id', $id)->where('kind', 'save')->count()),
                    '피팅' => number_format($db->table('starttoo_fit_results')->where('artwork_id', $id)->count()) . '회',
                    '피팅 · 추천' => ($row->fit_blocked ? '피팅 차단' : '피팅 허용') . ' · ' . ($row->recommend_excluded ? '추천 제외' : '추천 대상'),
                ];
                break;
            case 'post':
                $row = $db->table('starttoo_posts')->where('id', $id)->first();
                abort_unless($row, 404);
                $authorId = $row->user_id;
                $title = '게시물';
                $body = (string) $row->content;
                $images = $db->table('starttoo_post_images')->where('post_id', $id)->orderBy('position')->pluck('path')->all();
                $meta = [
                    '좋아요' => number_format($db->table('starttoo_post_likes')->where('post_id', $id)->count()),
                    '댓글' => number_format($db->table('starttoo_post_comments')->where('post_id', $id)->count()),
                    '태그' => implode(' ', array_map(fn ($t) => '#' . $t, $json($row->tags))) ?: '-',
                ];
                break;
            case 'review':
                $row = $db->table('starttoo_reviews')->where('id', $id)->first();
                abort_unless($row, 404);
                $authorId = $row->customer_id;
                $title = '리뷰 · ' . str_repeat('★', (int) $row->rating) . str_repeat('☆', 5 - (int) $row->rating);
                $body = (string) $row->content;
                $images = $json($row->images);
                $artist = $db->table('starttoo_users')->where('id', $row->artist_id)->value('nickname');
                $meta = [
                    '작가' => ['label' => $artist ?? '-', 'href' => Ui::memberUrl($row->artist_id)],
                    '시술' => (string) ($row->work ?: '-'),
                    '도움' => number_format((int) $row->helpful_count),
                    '작가 답글' => $row->reply ? mb_strimwidth((string) $row->reply, 0, 200, '…') : '-',
                ];
                break;
            case 'community':
                $row = $db->table('starttoo_community_posts')->where('id', $id)->first();
                abort_unless($row, 404);
                $authorId = $row->user_id;
                $title = (string) $row->title;
                $body = (string) $row->content;
                $images = $json($row->images);
                $meta = [
                    '카테고리' => ['question' => '질문', 'review' => '후기', 'free' => '자유'][$row->category] ?? $row->category,
                    '좋아요 · 댓글 · 조회' => number_format((int) $row->like_count) . ' · ' . number_format((int) $row->comment_count) . ' · ' . number_format((int) $row->view_count),
                ];
                break;
            default: // used
                $row = $db->table('starttoo_used_items')->where('id', $id)->first();
                abort_unless($row, 404);
                $authorId = $row->user_id;
                $title = (string) $row->title;
                $body = (string) $row->content;
                $images = $json($row->images);
                $meta = [
                    '품목 · 상태' => (self::USED_CATEGORY[$row->item_category] ?? $row->item_category) . ' · '
                        . (['sealed' => '미개봉', 'like_new' => '거의 새것', 'used' => '사용감 있음', 'broken' => '고장 · 부품용'][$row->condition] ?? $row->condition),
                    '가격' => ((int) $row->price === 0 ? '나눔' : number_format((int) $row->price) . '원') . ($row->offer ? ' · 가격 제안 받음' : ''),
                    '거래' => (self::USED_STATUS[$row->status] ?? $row->status) . ' · '
                        . (['direct' => '직거래', 'delivery' => '택배', 'both' => '직거래 · 택배'][$row->trade_method] ?? $row->trade_method) . ' · ' . ($row->region ?: '-'),
                    '채팅 · 관심 · 조회' => number_format((int) $row->chat_count) . ' · ' . number_format((int) $row->like_count) . ' · ' . number_format((int) $row->view_count),
                    '끌어올림' => number_format((int) $row->bump_count) . '회' . ($row->bumped_at ? ' · 최근 ' . Ui::date($row->bumped_at, 'm.d H:i') : ''),
                    '판매자 숨김 · 정지 숨김' => ($row->owner_hidden ? '판매자 숨김' : '-') . ' · ' . (($row->ban_hidden ?? false) ? '정지로 숨김' : '-'),
                ];
                if (in_array($row->review_flag ?? null, ['banned_word', 'duplicate'], true)) {
                    $meta['검토 필요'] = ['label' => ($row->review_flag === 'banned_word' ? '금지 품목 단어' : '중복 글') . ' · ' . $row->review_note, 'href' => route('admin.used')];
                }
                $meta['거래 채팅'] = ['label' => '이 글의 거래 채팅 보기', 'href' => route('admin.used', ['tab' => '거래 채팅', 'q' => '#' . $id])];
                break;
        }

        $author = $db->table('starttoo_users')->where('id', $authorId)->first(['id', 'nickname', 'status', 'artist_status']);
        $removed = $row->moderation_removed_at ?? null;
        $label = match (true) {
            $removed !== null => '삭제됨',
            (bool) $row->moderation_hidden => '숨김',
            default => '노출',
        };
        $reports = $db->table('starttoo_reports as r')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.reporter_id')
            ->where('r.target_type', $type)->where('r.target_id', (string) $id)->orderByDesc('r.id')->limit(20)
            ->get(['r.id', 'r.reason', 'r.details', 'r.status', 'r.created_at', 'u.nickname'])
            ->map(fn ($r) => [
                'reason' => self::REASON_LABEL[$r->reason] ?? $r->reason, 'details' => mb_strimwidth((string) $r->details, 0, 160, '…'),
                'who' => $r->nickname ?? '-', 'at' => Ui::date($r->created_at, 'm.d H:i'),
                'state' => self::REPORT_STATE[$r->status][0] ?? $r->status, 'pill' => Ui::pill(self::REPORT_STATE[$r->status][1] ?? 'gray'),
                'href' => route('admin.reports', ['st' => '전체', 'sel' => $r->id]),
            ])->all();
        // 영상(무빙)
        $video = in_array($type, ['artwork', 'post'], true)
            ? $db->table('starttoo_videos')->where('published_type', $type)->where('published_id', (string) $id)->where('status', 'published')->value('id') : null;

        return view('admin.content', [
            'key' => "{$type}:{$id}", 'code' => '#' . $id,
            'kind' => self::KIND_LABEL[$type] . ($video ? ' · 무빙' : ''),
            'title' => trim($title) ?: '(제목 없음)', 'body' => $body,
            'images' => array_values(array_filter(array_map(fn ($p) => $urls->url($p, 1200), $images))),
            'meta' => $meta,
            'author' => ($author->nickname ?? '-') . ' (' . Ui::ref('U', $authorId) . ')' . (($author->status ?? '') === 'withdrawn' ? ' · 탈퇴' : ''),
            'authorHref' => Ui::memberUrl($authorId),
            'authorItemsHref' => $type === 'used' ? route('admin.used', ['author' => $authorId])
                : route('admin.contents', ['tab' => ['artwork' => '전체', 'post' => '게시물', 'review' => '리뷰', 'community' => '커뮤니티'][$type], 'author' => $authorId]),
            'created' => Ui::date($row->created_at, 'Y.m.d H:i'),
            'updated' => isset($row->updated_at) && $row->updated_at ? Ui::date($row->updated_at, 'Y.m.d H:i') : null,
            'state' => $label, 'pill' => Ui::pill(['노출' => 'green', '숨김' => 'gray', '삭제됨' => 'gray'][$label]),
            'removedAt' => $removed ? Ui::date($removed, 'Y.m.d H:i') : null,
            'publicHref' => !$row->moderation_hidden ? Ui::publicUrl($type, $id) : null,
            'videoHref' => $video ? route('admin.videos.play', $video) : null,
            'reports' => $reports,
            // 중고거래 글은 「중고거래 관리」로 돌아간다
            'backHref' => url()->previous() !== url()->current() && str_contains(url()->previous(), $type === 'used' ? '/used' : '/contents')
                ? url()->previous() : ($type === 'used' ? route('admin.used') : route('admin.contents')),
            'backLabel' => $type === 'used' ? '← 중고거래 관리' : '← 콘텐츠 목록',
            'can' => [
                'hide' => $this->can($request, 'content.hide'),
                'delete' => $this->can($request, 'content.delete') && $removed === null,
                'recommend' => $type === 'artwork' && $this->can($request, 'content.recommend') && !$row->recommend_excluded,
                'restore' => $removed === null || $this->can($request, 'content.restore'),
            ],
            'hidden' => (bool) $row->moderation_hidden,
            'bulkAction' => route('admin.contents.bulk'),
        ]);
    }

    public function bulkContents(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['string', 'max:60'],
            'action' => ['required', 'in:hide,show,delete,unrecommend,fit_block,fit_allow'],
        ], ['ids.required' => '처리할 콘텐츠를 선택해주세요.']);
        $this->need($request, match ($data['action']) {
            'hide', 'show' => 'content.hide', 'delete' => 'content.delete', 'unrecommend' => 'content.recommend', default => 'content.fit',
        });
        $moderation = app(Moderation::class);
        $canRestore = $this->can($request, 'content.restore');
        $operator = $this->operator($request);
        $changed = [];
        foreach (array_unique($data['ids']) as $key) {
            $parsed = $moderation->parseKey($key);
            if (!$parsed) continue;
            [$type, $id] = $parsed;
            $done = $moderation->apply($type, $id, $data['action'], $operator, $canRestore);
            // 「다시 노출」은 추천 제외도 함께 되돌린다
            if ($data['action'] === 'show') $done = $moderation->apply($type, $id, 'recommend', $operator, $canRestore) || $done;
            if ($done) $changed[] = $key;
        }
        $what = ['hide' => '콘텐츠 숨김', 'show' => '콘텐츠 다시 노출', 'delete' => '콘텐츠 삭제', 'unrecommend' => '추천 제외',
            'fit_block' => '피팅 차단', 'fit_allow' => '피팅 허용'][$data['action']];
        if ($changed) {
            Ui::forgetBadges();
            $this->audit($request, '콘텐츠', $what, mb_strimwidth(implode(', ', $changed), 0, 200, '…'), ['ids' => $changed]);
        }
        $skipped = count(array_unique($data['ids'])) - count($changed);
        $msg = count($changed) . "개 콘텐츠 · {$what} 처리했어요";
        if ($skipped > 0) {
            $msg .= " (바뀌지 않은 {$skipped}개" . ($data['action'] === 'show' && !$canRestore ? ' · 삭제된 콘텐츠는 최고 관리자만 되돌릴 수 있어요' : '') . ')';
        }
        return back()->with('status', $msg);
    }

    // ================================================================ M-26 신고함(모든 신고를 한곳에서 · 2026-12-16)
    // 오픈견적 · 상담 채팅 · 중고거래 화면은 신고를 직접 처리하지 않고 「신고 N건 → 신고함」으로 이어 준다.

    /** 상태 탭(?st=). 예전 주소의 ?tab=(전체 등)도 같은 이름이면 받는다. 저장값 dismissed 는 화면에서 「조치 없음」 */
    private const REPORT_STATES = ['미처리' => ['pending'], '처리 완료' => ['resolved'], '조치 없음' => ['dismissed'], '전체' => null];
    private const REPORT_STATE = ['pending' => ['미처리', 'amber'], 'resolved' => ['처리 완료', 'green'], 'dismissed' => ['조치 없음', 'gray']];
    /** 대상 종류 칩(?tg=). 회원 · 작가는 신고된 회원이 승인 작가인지로 나눈다(결제 예약 신고도 상대 회원 기준) */
    private const REPORT_KINDS = ['콘텐츠' => ['artwork', 'post', 'review', 'community'], '댓글' => ['comment', 'post_comment', 'community_comment'],
        '상담 채팅' => ['consultation', 'message'], '중고거래' => ['used', 'used_message'], '오픈견적' => ['open_request'], '오픈견적 견적' => ['open_quote'],
        '회원' => ['user', 'reservation'], '작가' => ['user', 'reservation']];
    /** 처리 방법 · 안내(디자인 M-26, 제재 안내는 2026-12-16 결정 A안 문구) */
    private const REPORT_ACTS = ['hide' => '숨김', 'sanction' => '제재', 'dismiss' => '조치 없음'];
    private const REPORT_ACT_HINT = [
        'hide' => '대상 글 · 사진을 숨겨요. 작성자는 이의를 낼 수 있어요.',
        'sanction' => '종류 · 기간을 골라 바로 적용해요. 소명은 1:1 문의로 받아 제재 현황에서 해제해요.',
        'dismiss' => '신고는 「조치 없음」으로 닫고 대상은 그대로 둬요.',
    ];
    /** 신고자 결과 알림 미리보기: 앱 알림(PushSender report_result)과 같은 문구. 알림 문구를 바꾸면 여기도 맞춘다 */
    private const REPORT_RESULT_TEXT = [
        'resolved' => '신고가 처리됐어요 · 운영팀이 확인하고 조치했어요. 신고 내역에서 확인할 수 있어요.',
        'dismissed' => '신고 검토가 끝났어요 · 운영 정책 위반이 확인되지 않아 조치 없이 종료됐어요.',
    ];
    /** 가릴 대상이 없는 신고(대화 전체 · 결제 예약): 숨김 대신 제재 · 조치 없음 */
    private const REPORT_NO_HIDE = ['consultation', 'reservation'];
    /** 종류별로 더 필요한 권한(예전 화면과 같은 기준). 없으면 행은 보이고 처리만 막는다 */
    private const REPORT_KIND_ABILITY = [
        'consultation' => ['chat.view', '상담 채팅 신고는 채팅 열람 권한이 있는 운영자만 처리할 수 있어요.'],
        'message' => ['chat.view', '상담 채팅 신고는 채팅 열람 권한이 있는 운영자만 처리할 수 있어요.'],
        'used' => ['used.review', '중고거래 신고는 중고거래 검토 권한이 있어야 처리할 수 있어요.'],
        'used_message' => ['used.review', '중고거래 신고는 중고거래 검토 권한이 있어야 처리할 수 있어요.'],
        'open_request' => ['report.hide', '오픈견적 신고는 숨김 권한이 있어야 처리할 수 있어요.'],
        'open_quote' => ['report.hide', '오픈견적 신고는 숨김 권한이 있어야 처리할 수 있어요.'],
    ];
    /** 중고거래 이용 정지 기간(회원 상세 「중고거래 정지」와 같은 값) */
    private const USED_BAN_DAYS = [3, 7, 30, 90];
    /** 상담 채팅 · 오픈견적 원문 열람 유효 시간(각 화면의 열람과 같은 30분 · 같은 세션 키) */
    private const VIEW_GRANT_MINUTES = 30;
    private const TYPE_LABEL = ['user' => '회원', 'artwork' => '작품', 'post' => '게시물', 'comment' => '작품 댓글', 'post_comment' => '게시물 댓글',
        'message' => '채팅', 'consultation' => '상담 채팅', 'review' => '리뷰', 'community' => '커뮤니티', 'community_comment' => '커뮤니티 댓글',
        'used' => '중고거래', 'used_message' => '거래 채팅', 'reservation' => '결제 예약', 'open_request' => '오픈견적 요청', 'open_quote' => '오픈견적 견적'];
    public const REASON_LABEL = ['child' => '아동 · 청소년 안전(우선 처리)', 'spam' => '스팸 · 광고', 'harassment' => '욕설 · 혐오 · 괴롭힘', 'sexual' => '음란 · 불쾌한 콘텐츠', 'violence' => '폭력적인 내용',
        'illegal' => '불법 정보', 'rights' => '저작권 침해', 'fraud' => '사기 · 외부 거래 유도', 'privacy' => '개인정보 노출', 'other' => '기타',
        'banned_item' => '금지 품목(중고거래)', 'deposit_unreturned' => '예약금을 돌려주지 않아요(작가)'];

    /** 금전 분쟁 신고 상세 안내(R2): 회사는 금전 판정을 하지 않고 작가 제재만 한다 */
    public const MONEY_NOTE = '금전 분쟁(예약금 반환 등)은 회사가 판정하지 않아요. 확인되면 작가 제재만 하고, 고객에게는 한국소비자원(국번 없이 1372) 등 피해 구제 기관을 안내해요.';

    /** 중고거래 신고 배지: 「금지 품목」 · 「사기」(사기 · 미입금 · 미발송)는 따로 구분해 먼저 확인한다(기획안 「운영 콘솔」) */
    private function usedBadge(string $type, string $reason): ?string
    {
        if (!in_array($type, ['used', 'used_message'], true)) return null;
        return match ($reason) { 'banned_item' => '금지 품목', 'fraud' => '사기 · 미입금 · 미발송', default => null };
    }

    /**
     * 중고거래 「금지 품목 · 사기」 신고 처리 기한: 접수 + 영업일 2일(주말 제외). 미처리면 기한 · 지남 표시.
     * 분쟁 처리 절차(기획안): 거래 채팅 확인 → 판매자 소명(1:1 문의 안내) → 중고거래 정지 또는 조치 없음
     */
    private function usedDue(object $r): ?array
    {
        if (!$this->usedBadge($r->target_type, (string) $r->reason) || $r->status !== 'pending') return null;
        $due = Carbon::parse($r->created_at)->addWeekdays(2);
        return ['label' => '기한 ' . $due->format('m.d H:i'), 'late' => $due->isPast()];
    }

    /** 중고거래 글의 판매 글 번호(거래 채팅 메시지면 그 방의 글) */
    private function usedItemId(string $type, string $id): ?int
    {
        if ($type === 'used') return (int) $id;
        if ($type !== 'used_message') return null;
        $item = $this->db()->table('starttoo_used_messages as m')->join('starttoo_used_rooms as r', 'r.id', '=', 'm.room_id')
            ->where('m.id', (int) $id)->value('r.item_id');
        return $item ? (int) $item : null;
    }

    /** 신고된 중고거래 글의 거래 채팅 기록(최근 방 5개 · 방마다 최근 20개). 분쟁 판단용, 사진은 「(사진)」으로만 */
    private function usedTradeLog(int $itemId, ?int $roomId = null): array
    {
        $db = $this->db();
        $rooms = $db->table('starttoo_used_rooms as r')->join('starttoo_users as b', 'b.id', '=', 'r.buyer_id')
            ->where('r.item_id', $itemId)->when($roomId, fn ($q) => $q->where('r.id', $roomId))
            ->orderByDesc('r.last_message_at')->limit(5)->get(['r.id', 'r.seller_id', 'r.buyer_id', 'b.nickname as buyer']);
        $seller = $db->table('starttoo_used_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.user_id')->where('i.id', $itemId)->value('u.nickname');
        $out = [];
        foreach ($rooms as $room) {
            $messages = $db->table('starttoo_used_messages')->where('room_id', $room->id)->orderByDesc('id')->limit(20)
                ->get(['sender_id', 'kind', 'body', 'moderation_hidden', 'created_at'])->reverse()->values();
            $out[] = [
                'title' => '판매자 ' . ($seller ?? '-') . ' ↔ 문의 ' . ($room->buyer ?? '-') . ' (' . Ui::ref('U', $room->buyer_id) . ')',
                'lines' => $messages->map(fn ($m) => Ui::date($m->created_at, 'm.d H:i') . ' '
                    . ($m->sender_id === null ? '[안내]' : ((int) $m->sender_id === (int) $room->seller_id ? '판매자' : '문의자')) . ': '
                    // 계좌 · 전화번호는 가린다
                    . ($m->kind === 'image' ? '(사진)' : UsedOperations::maskContacts((string) $m->body)) . ($m->moderation_hidden ? ' (숨김)' : ''))->all(),
            ];
        }
        return $out;
    }

    /** 신고 대상으로 가는 콘솔 링크: 콘텐츠는 콘텐츠 화면, 회원은 회원 관리 */
    private function targetHref(string $type, string $id): ?string
    {
        // 상담 채팅 신고 → 상담 채팅 화면의 그 방(탭 없이 = 전체 상담 채팅)
        if ($type === 'consultation') return route('admin.chats', ['sel' => (int) $id]);
        if ($type === 'message') {
            $room = $this->db()->table('starttoo_messages')->where('id', (int) $id)->value('consultation_id');
            return $room ? route('admin.chats', ['sel' => (int) $room]) : null;
        }
        // 오픈견적 요청 · 견적 → 오픈견적 운영 화면의 그 요청
        if ($type === 'open_request') return route('admin.open-quotes', ['tab' => '전체', 'sel' => (int) $id]);
        if ($type === 'open_quote') {
            $req = $this->db()->table('starttoo_open_quotes')->where('id', (int) $id)->value('request_id');
            return $req ? route('admin.open-quotes', ['tab' => '전체', 'sel' => (int) $req]) : null;
        }
        // 중고거래 글 · 거래 채팅 메시지 → 그 글의 콘텐츠 상세
        if ($type === 'used' || $type === 'used_message') {
            $item = $this->usedItemId($type, $id);
            return $item ? Ui::contentUrl('used', $item) : null;
        }
        return $type === 'user' ? Ui::memberUrl((int) $id) : Ui::contentUrl($type, $id);
    }

    /**
     * 신고 대상 표시: 화면은 「회원 #12」 · 「상담 채팅 #5」 꼴.
     * $stored = true 면 감사 로그 대상(저장값)용 옛 코드(「회원 U-12」)로 — 예전 기록과 같은 형식으로 검색되게 둔다.
     */
    private function targetLabel(string $type, string $id, bool $stored = false): string
    {
        if (!$stored && in_array($type, ['user', 'consultation'], true)) return Ui::ref($type === 'user' ? 'U' : 'C', $id);
        $code = match ($type) {
            'user' => 'U-' . $id, 'consultation' => 'C-' . $id,
            'artwork', 'post' => '#' . substr($id, 0, 8),
            default => '#' . $id,
        };
        return (self::TYPE_LABEL[$type] ?? $type) . ' ' . $code;
    }

    /** 대상 종류 칩 이름(회원 · 작가는 신고된 회원이 승인 작가인지로) */
    private function reportKind(string $type, bool $artist): string
    {
        if (in_array($type, ['user', 'reservation'], true)) return $artist ? '작가' : '회원';
        foreach (self::REPORT_KINDS as $label => $types) {
            if (in_array($type, $types, true)) return $label;
        }
        return '콘텐츠';
    }

    /** 긴급 안전 신고: 미성년자 · 사진 · 개인정보(오픈견적 24시간 기준과 같은 사유 · 기한) — 모든 대상 종류 */
    private function reportUrgency(object $r): ?string
    {
        if ($r->status !== 'pending' || !in_array($r->reason, OpenRequests::URGENT_REPORT_REASONS, true)) return null;
        $mins = now()->diffInMinutes(Carbon::parse($r->created_at)->addHours(OpenRequests::URGENT_REPORT_HOURS), false);
        return $mins <= 0 ? '긴급 · 기한 지남' : '긴급 · ' . max(1, (int) ceil($mins / 60)) . '시간 남음';
    }

    /** 이 종류의 신고를 처리할 권한이 없으면 짧은 이유(행은 보이고 처리만 막는다) */
    private function reportKindBlock(Request $request, string $type): ?string
    {
        [$ability, $note] = self::REPORT_KIND_ABILITY[$type] ?? [null, null];
        return $ability && !$this->can($request, $ability) ? $note : null;
    }

    /** 제재 종류 · 기간 고르기: 일반 제재 + 중고거래 신고면 중고거래 정지 */
    private function reportPenaltyOptions(Request $request, string $type): array
    {
        $out = [];
        foreach (array_keys(Sanctions::PENALTIES) as $p) {
            $out[] = ['value' => $p, 'label' => $p, 'ok' => $this->can($request, $p === '경고' ? 'report.warn' : 'report.suspend')];
        }
        if (in_array($type, ['used', 'used_message'], true)) {
            foreach (self::USED_BAN_DAYS as $d) $out[] = ['value' => "used:{$d}", 'label' => "중고거래 정지 {$d}일", 'ok' => $this->can($request, 'used.ban')];
        }
        return $out;
    }

    public function reports(Request $request): View
    {
        $db = $this->db();
        $stQuery = (string) $request->query('st', (string) $request->query('tab', ''));
        $st = array_key_exists($stQuery, self::REPORT_STATES) ? $stQuery : '미처리';
        // 예전 주소의 ?tg=중고 도 받는다(12-16 칩 이름 「중고거래」)
        $tgQuery = (string) $request->query('tg') === '중고' ? '중고거래' : (string) $request->query('tg');
        $tg = array_key_exists($tgQuery, self::REPORT_KINDS) ? $tgQuery : '전체';
        $page = $this->page($request);
        $urgentIn = "'" . implode("', '", OpenRequests::URGENT_REPORT_REASONS) . "'";
        $isArtist = "(su.artist_status = 'approved')";
        $base = fn () => $db->table('starttoo_reports as r')->leftJoin('starttoo_users as su', 'su.id', '=', 'r.subject_user_id');

        $sameTarget = '(select count(*) from starttoo_reports s where s.target_type = r.target_type and s.target_id = r.target_id)';
        $q = $base()->select('r.*')->selectRaw("$isArtist as subject_is_artist, $sameTarget as same_count");
        if (self::REPORT_STATES[$st]) $q->whereIn('r.status', self::REPORT_STATES[$st]);
        if ($tg !== '전체') {
            $q->whereIn('r.target_type', self::REPORT_KINDS[$tg]);
            if ($tg === '작가') $q->where('su.artist_status', 'approved');
            if ($tg === '회원') $q->where(fn ($w) => $w->whereNull('su.artist_status')->orWhere('su.artist_status', '!=', 'approved'));
        }
        // 콘텐츠 · 댓글 화면에서 「신고 N」으로 들어왔을 때: 그 대상의 신고만
        if ($target = app(Moderation::class)->parseKey((string) $request->query('target', ''))) {
            $q->where('r.target_type', $target[0])->where('r.target_id', (string) $target[1]);
        }
        // 회원 관리 「신고 누적」에서 오면: 그 회원이 받은 신고만
        if (ctype_digit((string) $request->query('subject', ''))) $q->where('r.subject_user_id', (int) $request->query('subject'));
        $total = (clone $q)->count();
        // 긴급(미성년자 · 사진 · 개인정보, 24시간) 미처리 신고는 맨 위에 · 기한이 가까운 순,
        // 그다음 중고거래 「금지 품목」 · 「사기」 신고(기획안: 사기 신고는 운영 콘솔에서 먼저 확인)
        $urgentExpr = "(r.status = 'pending' and r.reason in ($urgentIn))";
        $list = $q->orderByRaw("$urgentExpr desc")
            ->orderByRaw("case when $urgentExpr then r.created_at end asc")
            ->orderByRaw("(r.target_type in ('used', 'used_message') and r.reason in ('banned_item', 'fraud') and r.status = 'pending') desc")
            ->orderByDesc('r.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        // 칩 숫자: 종류별 미처리 신고(쿼리 1번)
        $kindCounts = array_fill_keys(['전체', ...array_keys(self::REPORT_KINDS)], 0);
        foreach ($base()->where('r.status', 'pending')->groupBy('r.target_type')->groupByRaw($isArtist)
            ->selectRaw("r.target_type, $isArtist as subject_is_artist, count(*) as n")->get() as $g) {
            $kindCounts[$this->reportKind($g->target_type, (bool) $g->subject_is_artist)] += (int) $g->n;
            $kindCounts['전체'] += (int) $g->n;
        }
        $kinds = array_map(fn ($k) => [
            'label' => $k . ($kindCounts[$k] ? ' ' . $kindCounts[$k] : ''),
            'href' => Ui::url(['tg' => $k === '전체' ? null : $k, 'sel' => null, 'page' => null]),
            'on' => $k === $tg,
            'style' => 'height: 32px; padding: 0 12px; border-radius: 16px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; '
                . ($k === $tg ? 'background: #FFF1D6; color: #7A4F00; border: 1px solid #E8C36A' : 'background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8'),
        ], array_keys($kindCounts));

        // 선택한 신고(?sel=, 없으면 목록 첫 줄). 목록 필터와 관계없이 연다
        $selId = (int) $request->query('sel', 0) ?: (int) ($list->first()->id ?? 0);
        $selRow = $selId ? $base()->select('r.*', 'su.nickname as subject_name', 'su.status as subject_status', 'su.suspended_until as subject_until')
            ->selectRaw("$isArtist as subject_is_artist")->where('r.id', $selId)->first() : null;

        $subjectRef = fn ($r) => ((bool) $r->subject_is_artist ? '작가 ' : '') . Ui::ref('U', $r->subject_user_id);
        $rows = $list->map(fn ($r) => [
            'date' => Ui::date($r->created_at, 'm.d H:i'),
            'reason' => self::REASON_LABEL[$r->reason] ?? $r->reason,
            'target' => $r->target_type === 'user' ? $subjectRef($r) : $this->targetLabel($r->target_type, (string) $r->target_id) . ' · ' . $subjectRef($r),
            'kind' => $this->reportKind($r->target_type, (bool) $r->subject_is_artist),
            'count' => (int) $r->same_count . '건',
            'urgent' => $this->reportUrgency($r),
            'badge' => $this->usedBadge($r->target_type, (string) $r->reason),
            'due' => $this->usedDue($r),
            'state' => self::REPORT_STATE[$r->status][0] ?? $r->status,
            'pill' => Ui::pill(self::REPORT_STATE[$r->status][1] ?? 'gray'),
            'href' => Ui::url(['sel' => $r->id]),
            'rowStyle' => Ui::rowBg($selRow && (int) $r->id === (int) $selRow->id),
        ])->all();

        return view('admin.reports', [
            'states' => Ui::tabs(array_keys(self::REPORT_STATES), $st, 'st', ['sel', 'page', 'tab']),
            'kinds' => $kinds, 'rows' => $rows,
            'sel' => $selRow ? $this->reportPanel($request, $selRow) : null,
            'filtered' => $request->query('target') || $request->query('subject'),
            'pages' => Ui::pages($page, false, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /** 오른쪽 신고 상세 · 처리 패널 */
    private function reportPanel(Request $request, object $r): array
    {
        $db = $this->db();
        $type = $r->target_type;
        $tid = (string) $r->target_id;
        $snapshot = json_decode((string) $r->snapshot, true) ?: [];
        // 같은 대상의 신고(이 신고 포함, 신고자 이름까지 쿼리 1번)
        $same = $db->table('starttoo_reports as o')->leftJoin('starttoo_users as u', 'u.id', '=', 'o.reporter_id')
            ->where('o.target_type', $type)->where('o.target_id', $tid)->orderByDesc('o.id')->limit(200)
            ->get(['o.id', 'o.reporter_id', 'o.reason', 'o.status', 'o.created_at', 'u.nickname']);
        $me = $same->first(fn ($o) => (int) $o->id === (int) $r->id);
        $others = $same->filter(fn ($o) => (int) $o->id !== (int) $r->id)->values();

        // 상담 채팅 · 오픈견적 원문은 각 화면과 같게 열람 사유를 남긴 뒤 30분만 본다(같은 세션 키 · 같은 열람 주소 → 감사 로그)
        $granted = function (string $key) use ($request): bool {
            $g = $request->session()->get($key);
            return $g && time() - (int) $g['at'] <= self::VIEW_GRANT_MINUTES * 60;
        };
        $lock = null;
        if (in_array($type, ['consultation', 'message'], true)) {
            $room = $type === 'consultation' ? (int) $tid : (int) ($snapshot['consultation_id'] ?? 0);
            if ($room && !$granted('admin_chat_open.' . $room)) {
                $lock = ['what' => '상담 채팅 내용', 'action' => route('admin.chats.open', $room), 'can' => $this->can($request, 'chat.view')];
            }
        } elseif ($type === 'open_request' && !$granted('admin_openq_open.' . (int) $tid)) {
            $lock = ['what' => '오픈견적 사진 · 고객 원문', 'action' => route('admin.open-quotes.open', (int) $tid), 'can' => $this->can($request, 'chat.view')];
        }

        $block = $this->reportKindBlock($request, $type);
        $penalties = $this->reportPenaltyOptions($request, $type);
        $canHide = !$block && $this->can($request, 'report.hide');
        $noHide = in_array($type, self::REPORT_NO_HIDE, true);
        $acts = [
            'hide' => ['ok' => $canHide && !$noHide, 'off' => $noHide ? '숨길 대상이 없어요' : '권한 없음'],
            'sanction' => ['ok' => $canHide && collect($penalties)->contains('ok', true), 'off' => '권한 없음'],
            'dismiss' => ['ok' => !$block && $this->can($request, 'report.dismiss'), 'off' => '권한 없음'],
        ];
        $default = collect($acts)->filter(fn ($a) => $a['ok'])->keys()->first();
        $acts = array_map(fn ($key) => $acts[$key] + ['key' => $key, 'label' => self::REPORT_ACTS[$key], 'on' => $key === $default,
            'hint' => self::REPORT_ACT_HINT[$key]], array_keys($acts));
        $subjectName = $r->subject_status === 'withdrawn' ? '(탈퇴 회원)' : ($r->subject_name ?? '-');
        $item = $this->usedItemId($type, $tid);

        return [
            'id' => '신고 #' . $r->id,
            'reason' => self::REASON_LABEL[$r->reason] ?? $r->reason,
            'urgent' => $this->reportUrgency($r),
            'badge' => $this->usedBadge($type, (string) $r->reason),
            'due' => $this->usedDue($r),
            'moneyNote' => $r->reason === 'deposit_unreturned' ? self::MONEY_NOTE : null,
            'state' => self::REPORT_STATE[$r->status][0] ?? $r->status,
            'pill' => Ui::pill(self::REPORT_STATE[$r->status][1] ?? 'gray'),
            'target' => $type === 'user' ? Ui::ref('U', $tid) : $this->targetLabel($type, $tid),
            'author' => ((bool) $r->subject_is_artist ? '작가 ' : '') . $subjectName . ' · ' . Ui::ref('U', $r->subject_user_id)
                . ($r->subject_status === 'suspended' ? ' · ' . ($r->subject_until ? Ui::date($r->subject_until, 'm.d') . '까지 정지 중' : '영구 정지') : ''),
            'authorHref' => Ui::memberUrl($r->subject_user_id),
            'authorReportsHref' => Ui::memberReportsUrl((int) $r->subject_user_id),
            'reporter' => ($me->nickname ?? '-') . ' · ' . Ui::ref('U', $r->reporter_id),
            'reporterHref' => Ui::memberUrl($r->reporter_id),
            'details' => trim((string) $r->details) !== '' ? trim((string) $r->details) : '(신고자가 적은 내용 없음)',
            'lock' => $lock,
            'excerpt' => $lock ? null : $this->excerpt($type, $snapshot),
            'images' => $lock ? [] : $this->reportImages($type, $tid, $snapshot),
            'targetHref' => $this->targetHref($type, $tid),
            'publicHref' => Ui::publicUrl($type, $tid),
            // 중고거래: 그 글의 거래 채팅 기록(계좌 · 전화번호 가림 · 분쟁 판단용)
            'tradeLog' => $item && !$block ? $this->usedTradeLog($item, $type === 'used_message' ? ($snapshot['room_id'] ?? null) : null) : [],
            'otherCount' => $others->count(),
            'others' => $others->take(10)->map(fn ($o) => Ui::date($o->created_at, 'm.d H:i') . ' · ' . ($o->nickname ?? '-') . ' (' . Ui::ref('U', $o->reporter_id) . ') · '
                . (self::REASON_LABEL[$o->reason] ?? $o->reason) . ' · ' . (self::REPORT_STATE[$o->status][0] ?? $o->status))->all(),
            'pendingCount' => $same->where('status', 'pending')->count(),
            'open' => $r->status === 'pending',
            'block' => $block,
            'acts' => $acts, 'canAct' => $default !== null,
            'penalties' => $penalties,
            'openNote' => in_array($type, ['open_request', 'open_quote'], true) ? '오픈견적을 숨기면 이 사유가 숨김 사유로 남고 고객 · 관련 작가에게 알림이 가요.' : null,
            'resultText' => self::REPORT_RESULT_TEXT,
            'resolveAction' => route('admin.reports.resolve', $r->id),
        ];
    }

    /** 대상 미리보기 사진(최대 3장): 중고거래 글은 접수 때 사진, 오픈견적 요청은 지금 남은 사진(열람한 뒤에만) */
    private function reportImages(string $type, string $id, array $s): array
    {
        $paths = match ($type) {
            'used' => is_array($s['images'] ?? null) ? $s['images'] : [],
            'open_request' => ($req = $this->db()->table('starttoo_open_requests')->where('id', (int) $id)->first(['ref_images', 'body_images']))
                ? [...(json_decode($req->ref_images ?? '[]', true) ?: []), ...(json_decode($req->body_images ?? '[]', true) ?: [])] : [],
            default => [],
        };
        $urls = app(MediaUrls::class);
        return array_values(array_filter(array_map(fn ($p) => is_string($p) ? $urls->url($p, 300) : null, array_slice($paths, 0, 3))));
    }

    /**
     * 신고 접수 때 남긴 내용(상담은 신고 시 첨부된 최근 메시지만 · 상담 채팅 전체는 열지 않는다).
     * 채팅 메시지의 계좌 · 전화번호는 운영자에게도 가린다(상담 채팅 · 거래 채팅 열람과 같게).
     */
    private function excerpt(string $type, array $s): string
    {
        // 메시지 종류는 영어 값(image 등) 대신 한글로 보여 준다
        $kind = fn (?string $k) => '(' . (['image' => '사진', 'artwork' => '작품 공유', 'system' => '안내'][$k] ?? '메시지') . ')';
        if ($type === 'consultation') {
            // 예전 신고 스냅샷은 칸이 빠져 있을 수 있다
            $lines = array_map(fn ($m) => (($m['sender_id'] ?? null) === null ? '[안내]' : Ui::ref('U', $m['sender_id'])) . ': '
                . (($m['kind'] ?? 'text') === 'text' ? UsedOperations::maskContacts((string) ($m['body'] ?? '')) : $kind($m['kind'] ?? null)),
                array_filter(array_slice($s['messages'] ?? [], -10), 'is_array'));
            return $lines ? implode("\n", $lines) : '(첨부된 메시지 없음)';
        }
        if ($type === 'message' || $type === 'used_message') {
            return ($s['kind'] ?? 'text') === 'text' ? UsedOperations::maskContacts((string) ($s['body'] ?? '')) : $kind($s['kind'] ?? null);
        }
        // 오픈견적 요청(열람한 뒤에만 부름): 종류 · 접수 때 고객 메모 / 견적: 금액 · 작가 한마디
        if ($type === 'open_request') {
            return implode("\n", array_filter([OpenRequests::KINDS[$s['kind'] ?? ''] ?? null, trim((string) ($s['memo'] ?? '')) ?: '(메모 없음)']));
        }
        if ($type === 'open_quote') {
            return '견적 총액 ' . Ui::won((int) ($s['total'] ?? 0)) . ' · 예약금 ' . Ui::won((int) ($s['deposit'] ?? 0))
                . (trim((string) ($s['message'] ?? '')) !== '' ? "\n" . trim((string) $s['message']) : '');
        }
        if ($type === 'reservation') {
            return Ui::ref('R', $s['id'] ?? null) . ' · 총 ' . Ui::won((int) ($s['total'] ?? 0)) . ' · ' . Ui::date($s['starts_at'] ?? null, 'm.d H:i') . ' · '
                . (($s['by'] ?? '') === 'artist' ? '작가가 신고' : '고객이 신고');
        }
        // 중고거래 글: 제목 · 품목 · 가격 · 설명
        if ($type === 'used') {
            $price = isset($s['price']) ? ((int) $s['price'] === 0 ? '나눔' : number_format((int) $s['price']) . '원') : null;
            $head = implode(' · ', array_filter([self::USED_CATEGORY[$s['item_category'] ?? ''] ?? null, $price]));
            return implode("\n", array_filter([$s['title'] ?? null, $head, $s['content'] ?? null], fn ($v) => is_string($v) && trim($v) !== '')) ?: '(남은 내용 없음)';
        }
        $parts = array_filter([$s['title'] ?? null, $s['nickname'] ?? null, $s['content'] ?? null, $s['description'] ?? null, $s['bio'] ?? null,
            isset($s['rating']) ? '평점 ' . $s['rating'] : null], fn ($v) => is_string($v) && trim($v) !== '');
        return $parts ? implode("\n", $parts) : '(남은 내용 없음)';
    }

    /**
     * 신고 처리: 숨김 · 제재 · 조치 없음. 같은 대상의 미처리 신고를 함께 처리한다(신고한 회원마다 결과 알림, 끌 수 있음).
     * 상태 전이는 미처리 → 처리 완료(resolved) · 조치 없음(dismissed)만. 한 트랜잭션에서 회원 → 대상 → 신고 순으로 잠그고(Reports::moderate 와 같은 순서),
     * 잠근 뒤 이 신고가 아직 미처리인지 다시 확인한다(다른 운영자가 먼저 처리했으면 거절).
     */
    public function resolveReport(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'act' => ['required', 'in:' . implode(',', array_keys(self::REPORT_ACTS))],
            'reason' => ['required', 'string', 'max:500'],
            'penalty' => ['nullable', 'required_if:act,sanction', 'string', 'max:20'],
            'notify' => ['nullable', 'boolean'],
        ], ['act.required' => '처리 방법을 골라 주세요.', 'reason.required' => '처리 사유를 적어 주세요.', 'penalty.required_if' => '제재 종류 · 기간을 골라 주세요.']);
        $db = $this->db();
        $report = $db->table('starttoo_reports')->where('id', $id)->first();
        abort_unless($report, 404);
        $type = $report->target_type;
        $act = $data['act'];
        $reason = trim($data['reason']);
        $notify = $request->boolean('notify');
        // 권한: 종류별 권한(상담 채팅 · 중고거래 · 오픈견적) → 처리 방법 → 제재 종류
        if ($block = $this->reportKindBlock($request, $type)) abort(403, $block);
        $this->need($request, $act === 'dismiss' ? 'report.dismiss' : 'report.hide');
        if ($act === 'hide' && in_array($type, self::REPORT_NO_HIDE, true)) {
            return back()->withErrors(['act' => '이 신고는 숨길 대상이 없어요. 제재나 조치 없음으로 처리해 주세요.'])->withInput();
        }
        $penalty = $act === 'sanction' ? $this->reportPenalty($request, $type, (string) $data['penalty']) : null;

        $operator = $this->operator($request);
        // 서비스 기록(안전 감사 · 제재 이력)에 남는 사유
        $logReason = '운영 콘솔 · 신고함 · ' . self::REPORT_ACTS[$act] . ($penalty ? ' ' . $penalty['label'] : '') . ' · ' . $reason;
        try {
            [$ids, $sanction, $nick] = $db->transaction(function () use ($db, $request, $report, $type, $act, $reason, $notify, $penalty, $operator, $logReason, $id) {
                $subject = $db->table('starttoo_users')->where('id', $report->subject_user_id)->lockForUpdate()->first(['id', 'nickname', 'status']);
                $db->table(Reports::table($type))->where('id', $report->target_id)->lockForUpdate()->first();
                $ids = $db->table('starttoo_reports')->where('target_type', $type)->where('target_id', $report->target_id)
                    ->where('status', 'pending')->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($v) => (int) $v)->all();
                if (!in_array($id, $ids, true)) throw new \DomainException('이미 처리된 신고예요. 목록을 새로 고쳐 확인해 주세요.');
                if ($penalty && $penalty['used'] && ($subject->status ?? 'withdrawn') === 'withdrawn') {
                    throw new \DomainException('탈퇴한 회원은 중고거래 정지를 할 수 없어요.');
                }
                if ($act === 'dismiss') {
                    // 오픈견적 요청 「문제없음」: 24시간 미처리로 자동 숨김된 요청이면 되돌린다(운영이 직접 숨긴 건 그대로)
                    if ($type === 'open_request') app(OpenRequests::class)->moderate((int) $report->target_id, 'dismiss', $reason);
                } else {
                    $this->hideOpenTarget($report, $reason);
                }
                // 숨김 · 제재 → hide(대상 숨김 + 처리 완료), 조치 없음 → dismiss. 대상 숨김 칸이 없는 종류는 신고만 기록된다(Reports::moderate)
                foreach ($ids as $rid) app(Reports::class)->moderate($rid, $act === 'dismiss' ? 'dismiss' : 'hide', $operator, $logReason, $notify);
                $sanction = $penalty ? $this->applyReportSanction($request, $report, $penalty, $logReason) : null;
                return [$ids, $sanction, $subject->nickname ?? null];
            }, 3);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return back()->withErrors(['act' => $e->getMessage()])->withInput();
        }
        Ui::forgetBadges();

        // 감사 로그 대상은 저장값이라 옛 코드 형식(U-12)을 그대로 쓴다(표시할 때 바뀐다)
        $target = $this->targetLabel($type, (string) $report->target_id, true);
        $who = ($nick ?? '회원') . " (U-{$report->subject_user_id})";
        $noHide = in_array($type, self::REPORT_NO_HIDE, true);
        $what = match ($act) {
            'dismiss' => '신고 조치 없음',
            'hide' => '콘텐츠 숨김',
            default => ($noHide ? '' : '콘텐츠 숨김 + ') . $penalty['label'],
        };
        $this->audit($request, '제재', $what, "{$target} · {$who}", ['reports' => $ids, 'reason' => $reason, 'notify' => $notify,
            'penalty' => $penalty['label'] ?? null, 'until' => $sanction['until'] ?? null]);
        $n = count($ids);
        $tail = ($notify ? ' · 신고자에게 결과 알림을 보냈어요' : ' · 신고자 알림 없이 처리했어요')
            . ($sanction && !($sanction['applied'] ?? true) ? ' (탈퇴 회원이라 이력만 남겼어요)' : '');
        $msg = match ($act) {
            'dismiss' => "신고 {$n}건을 조치 없음으로 닫았어요",
            'hide' => "신고 {$n}건 처리 · 대상을 숨겼어요",
            default => "신고 {$n}건 처리 · " . ($nick ?? Ui::ref('U', $report->subject_user_id)) . ' · ' . ($noHide ? '' : '숨김 + ') . $penalty['label'] . ' 적용했어요',
        };
        return back()->with('status', $msg . $tail);
    }

    /** 제재 종류 · 기간 확인(+ 권한): 일반 제재(Sanctions::PENALTIES) 또는 중고거래 신고의 중고거래 정지(used:일수) */
    private function reportPenalty(Request $request, string $type, string $value): array
    {
        if (isset(Sanctions::PENALTIES[$value])) {
            $this->need($request, $value === '경고' ? 'report.warn' : 'report.suspend');
            return ['used' => false, 'label' => $value, 'days' => null];
        }
        if (preg_match('/^used:(\d+)$/', $value, $m) && in_array((int) $m[1], self::USED_BAN_DAYS, true) && in_array($type, ['used', 'used_message'], true)) {
            $this->need($request, 'used.ban');
            return ['used' => true, 'label' => "중고거래 정지 {$m[1]}일", 'days' => (int) $m[1]];
        }
        throw \Illuminate\Validation\ValidationException::withMessages(['penalty' => '제재 종류 · 기간을 확인해 주세요.']);
    }

    /**
     * 오픈견적 요청 · 견적 숨김(hidden_at · 고객 · 작가 알림은 OpenRequests::moderate). 다른 종류는 Reports::moderate 가 숨긴다.
     * 운영이 이미 숨긴 것은 다시 숨기지 않는다(알림 중복 방지). 24시간 자동 숨김 요청은 운영 숨김으로 바꾼다.
     */
    private function hideOpenTarget(object $report, string $reason): void
    {
        $db = $this->db();
        if ($report->target_type === 'open_request') {
            $req = $db->table('starttoo_open_requests')->where('id', (int) $report->target_id)->first(['hidden_at', 'hide_auto']);
            if ($req && ($req->hidden_at === null || $req->hide_auto)) app(OpenRequests::class)->moderate((int) $report->target_id, 'hide', $reason);
        } elseif ($report->target_type === 'open_quote') {
            $quote = $db->table('starttoo_open_quotes')->where('id', (int) $report->target_id)->first(['request_id', 'hidden_at']);
            if ($quote && $quote->hidden_at === null) app(OpenRequests::class)->moderate((int) $quote->request_id, 'quote_hide', $reason, (int) $report->target_id);
        }
    }

    /**
     * 「제재」 적용(2026-12-16 결정 A안: 고른 종류 · 기간을 바로 적용 · 소명은 1:1 문의 → 제재 현황에서 해제).
     * 제재 흐름이 바뀌면(예: 제재 현황으로 넘겨 적용 예정) 이 메서드만 바꾼다.
     */
    private function applyReportSanction(Request $request, object $report, array $penalty, string $reason): array
    {
        $adminId = (int) $this->admin($request)->id;
        if ($penalty['used']) {
            // 회원 상세 「중고거래 정지」와 같은 처리(판매 글 숨김 · 제재 이력 · 안내 알림)
            $until = app(UsedOperations::class)->ban((int) $report->subject_user_id, $penalty['days'], $reason, $adminId);
            return ['applied' => true, 'until' => $until?->toIso8601String()];
        }
        return app(Sanctions::class)->apply((int) $report->subject_user_id, $penalty['label'], $reason, (int) $report->id, $adminId);
    }
}
