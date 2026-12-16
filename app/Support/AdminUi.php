<?php

namespace App\Support;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 디자인(STARTTOO 운영 콘솔 · M-01~M-09)의 상태 알약 · 탭 · 스위치 스타일을 그대로 옮긴 헬퍼.
 * 뷰는 디자인과 같은 inline style 을 쓰므로, 상태에 따라 바뀌는 스타일만 여기서 만든다.
 */
final class AdminUi
{
    private const PILL = [
        'green' => 'background: #E3F4E9; color: #1D6B3A',
        'amber' => 'background: #FFF1D6; color: #7A4F00',
        'red' => 'background: #FDE4DE; color: #A3301A',
        'gray' => 'background: #ECEAE5; color: #55524C',
        'blue' => 'background: #E3EEFF; color: #1F4F99',
        'ink' => 'background: #141413; color: #F2EFEA',
    ];

    public static function pill(string $kind): string
    {
        return 'display: inline-flex; align-items: center; height: 24px; padding: 0 9px; border-radius: 12px; '
            . 'font-size: 12px; font-weight: 700; white-space: nowrap; ' . (self::PILL[$kind] ?? self::PILL['gray']);
    }

    public static function tab(bool $on): string
    {
        return 'height: 36px; padding: 0 14px; border-radius: 18px; font-size: 13px; font-weight: 700; '
            . ($on ? 'background: #141413; color: #FFFFFF; border: 1px solid #141413'
                   : 'background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8');
    }

    /** 탭 목록: [label, href, style] — 현재 쿼리를 유지하고 $key 만 바꿈(페이지 · 선택은 초기화) */
    public static function tabs(array $labels, string $current, string $key = 'tab', array $reset = ['sel', 'page']): array
    {
        return array_map(fn (string $label) => [
            'label' => $label,
            'href' => self::url([$key => $label] + array_fill_keys($reset, null)),
            'style' => self::tab($label === $current),
        ], $labels);
    }

    /**
     * 화면 안 설정 항목 탭(?section=): [현재 항목, 탭 목록]. 첫 항목이 기본.
     * 목록 필터(?tab=)와 따로 움직이고, 항목을 바꾸면 선택 · 페이지만 초기화한다. 저장은 back() 이라 같은 항목으로 돌아온다.
     * $counts: [항목 => 숫자] — 0보다 크면 탭에 숫자 배지(partials.sections)
     */
    public static function sections(array $labels, array $counts = [], ?string $force = null): array
    {
        $q = request()->query('section');
        $current = $force ?? (in_array($q, $labels, true) ? $q : $labels[0]);
        $tabs = array_map(fn (array $t) => $t + [
            'on' => $t['label'] === $current,
            'count' => (int) ($counts[$t['label']] ?? 0),
        ], self::tabs($labels, $current, 'section'));

        return [$current, $tabs];
    }

    /** 현재 URL 에 쿼리만 바꾼 주소 (null 이면 제거) */
    public static function url(array $query): string
    {
        $merged = array_filter(array_merge(request()->query(), $query), fn ($v) => $v !== null && $v !== '');

        return request()->url() . ($merged ? '?' . http_build_query($merged) : '');
    }

    public static function switchTrack(bool $on, bool $locked = false, int $pad = 3, int $width = 44): string
    {
        $base = "width: {$width}px; height: 26px; border-radius: 13px; border: 0; padding: {$pad}px; display: flex; flex-shrink: 0; ";
        if ($locked) {
            return $base . ($on ? 'background: #141413; justify-content: flex-end; opacity: 0.6' : 'background: #ECEAE5; justify-content: flex-start; opacity: 0.6');
        }

        return $base . ($on ? 'background: #141413; justify-content: flex-end' : 'background: #D9D4CB; justify-content: flex-start');
    }

    public const KNOB = 'width: 20px; height: 20px; border-radius: 50%; background: #FFFFFF; display: block';

    public static function chip(bool $on): string
    {
        return 'height: 30px; padding: 0 12px; border-radius: 15px; font-size: 12px; font-weight: 700; '
            . ($on ? 'background: #141413; color: #FFFFFF; border: 1px solid #141413'
                   : 'background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8');
    }

    /** 칩 목록: [label, href, style] — 쿼리 $key 를 바꾸는 링크. $labels 는 [값 => 표시] 도 된다 */
    public static function chips(array $labels, string $current, string $key, array $reset = []): array
    {
        $out = [];
        $isList = array_is_list($labels);
        foreach ($labels as $value => $label) {
            // 그냥 목록이면 표시 글자가 값, [값 => 표시] 면 키가 값(숫자 키 '0' 도 문자열로)
            $value = $isList ? $label : (string) $value;
            $out[] = ['label' => $label, 'href' => self::url([$key => $value] + array_fill_keys($reset, null)), 'style' => self::chip((string) $value === $current)];
        }
        return $out;
    }

    public static function rowBg(bool $on): string
    {
        return $on ? 'background: #F4F2EE' : 'background: #FFFFFF';
    }

    public static function pillColors(string $kind): string
    {
        return self::PILL[$kind] ?? self::PILL['gray'];
    }

    /** KPI 보조 문구 스타일: up(초록) · down(빨강) · muted(회색) */
    public static function sub(string $tone): string
    {
        return match ($tone) {
            'up' => 'font-size: 12px; font-weight: 700; color: #1D6B3A',
            'down' => 'font-size: 12px; font-weight: 700; color: #A3301A',
            default => 'font-size: 12px; font-weight: 500; color: #66625B',
        };
    }

    /** 디자인 페이지 버튼(‹ 1 2 3 ›): 현재 페이지 주변 5개 */
    public static function pages(int $page, bool $hasMore, int $lastPage): array
    {
        $last = max(1, $lastPage);
        $from = max(1, min($page - 2, $last - 4));
        $out = [];
        for ($p = $from; $p <= min($last, $from + 4); $p++) {
            $out[] = ['n' => $p, 'href' => self::url(['page' => $p > 1 ? $p : null]), 'on' => $p === $page];
        }
        return [
            'items' => $out,
            'prev' => $page > 1 ? self::url(['page' => $page - 1 > 1 ? $page - 1 : null]) : null,
            'next' => $page < $last ? self::url(['page' => $page + 1]) : null,
        ];
    }

    /**
     * 처리 대기 건수(1분 캐시). 사이드바 배지 · 대시보드 「오늘 할 일」이 같은 숫자를 쓴다(2026-12-16: 배지는 모두 처리 대기 기준).
     * 한 건은 한 곳에서만 센다: 오픈견적 신고는 「오픈견적」, 상담 · 메시지 신고는 「상담 채팅」,
     * 중고거래 금지 품목 · 사기 신고는 「중고거래」에서 세고 「신고함」(reportsInbox)에서는 뺀다.
     */
    public static function navBadges(): array
    {
        return Cache::remember('starttoo:admin:badges', 60, function () {
            $db = app(ProjectDatabase::class)->database();
            $schema = \Illuminate\Support\Facades\Schema::connection($db->getName());
            $cases = $schema->hasTable('starttoo_booking_cases') ? app(\App\Services\Starttoo\BookingCases::class) : null;
            $direct = $cases ? $cases->queueCounts() : ['noshow' => 0, 'done_claim' => 0, 'deposit' => 0];
            $restrict = $cases ? [
                'restrictCandidates' => count($cases->noShowRestrictionQueue()),
                'restrictReady' => count(array_filter($cases->plannedRestrictions(), fn ($r) => !$r['appeal_open'])),
                'artistCancel' => count($cases->artistCancelQueue()),
            ] : ['restrictCandidates' => 0, 'restrictReady' => 0, 'artistCancel' => 0];
            return [
                'artistReview' => $db->table('starttoo_artist_applications')->whereIn('status', ['submitted', 'reviewing'])->count(),
                // 2단계: 모든 신고는 신고함 하나에서 처리한다(다른 화면은 「신고 N건 → 신고함」 링크만). 대상 종류별 수는 오늘 할 일 칩
                'reportsInbox' => $db->table('starttoo_reports')->where('status', 'pending')->count(),
                // 오늘 할 일 「신고」 묶음 칩(긴급 신고는 「긴급 안전」 묶음에서만 센다)
                'reportKinds' => $db->table('starttoo_reports')->where('status', 'pending')
                    ->whereNotIn('reason', \App\Services\Starttoo\OpenRequests::URGENT_REPORT_REASONS)->groupBy('target_type')
                    ->selectRaw('target_type, count(*) as n')->pluck('n', 'target_type')->map(fn ($n) => (int) $n)->all(),
                // 긴급 안전(미성년자 · 성적 · 사진 · 개인정보): 모든 대상, 접수 뒤 24시간 기한. 신고함과 같은 기준
                ...(function () use ($db) {
                    $u = $db->table('starttoo_reports')->where('status', 'pending')
                        ->whereIn('reason', \App\Services\Starttoo\OpenRequests::URGENT_REPORT_REASONS)
                        ->selectRaw('reason, count(*) as n, min(created_at) as first_at')->groupBy('reason')->get();
                    return ['urgentReports' => (int) $u->sum('n'), 'urgentChild' => (int) $u->where('reason', 'child')->sum('n'),
                        'urgentFirstAt' => $u->min('first_at')];
                })(),
                // 예약 확인 건: 노쇼 판정 · 시술 완료 확인(+ 결제 켜면 예약금 반환)
                'direct' => $direct, ...$restrict,
                'bookingChecks' => (int) $direct['noshow'] + (int) $direct['done_claim'] + (self::paymentsOn() ? (int) $direct['deposit'] : 0),
                // 제재 현황: 예약 제한 후보 + 확정 대기 + 작가 취소 누적 후보
                'sanctions' => array_sum($restrict),
                // 예약: 작가 응답을 기다리는 변경 요청
                'bookingChanges' => $db->table('starttoo_bookings')->where('status', 'change_requested')->count(),
                // 채팅 감지 자동 건(같은 상담 채팅 3회 이상). 상담 · 메시지 신고는 신고함에서 센다
                'chatDetect' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_chat_detection_cases')
                    ? $db->table('starttoo_chat_detection_cases')->where('status', 'pending')->count() : 0,
                // 노쇼 · 분쟁 판정 대기(이의 · 신고)
                'cases' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_rsv_appeals')
                    ? $db->table('starttoo_rsv_appeals')->where('status', 'pending')->count() : 0,
                // 오늘 실패한 AI 생성(원인 확인용)
                'aiJobs' => $db->table('starttoo_fit_results')->where('status', 'failed')->where('cost_units', '>', 0)->where('created_at', '>=', today())->count(),
                // 숨김 처리 후 재검토를 기다리는 콘텐츠(삭제 확정 전 · 대시보드 「숨김 처리 콘텐츠 재검토」와 같은 기준)
                'contents' => collect(['starttoo_artworks', 'starttoo_posts', 'starttoo_reviews', 'starttoo_community_posts'])
                    ->sum(fn ($t) => $db->table($t)->where('moderation_hidden', true)->whereNull('moderation_removed_at')->count()),
                // 미처리 신고가 걸린 댓글 수(게시물 · 작품 → 「댓글」 탭 배지)
                'comments' => $db->table('starttoo_reports')->where('status', 'pending')
                    ->whereIn('target_type', ['comment', 'post_comment', 'community_comment'])
                    ->count(\Illuminate\Support\Facades\DB::raw('distinct target_type, target_id')),
                // 작가 광고 심사 대기: 새 신청 + 변경 요청(작가 광고 심사 목록과 같은 기준)
                'adReview' => $db->table('starttoo_ads')->whereNotNull('product')
                    ->where(fn ($q) => $q->where('status', 'reviewing')->orWhereNotNull('pending'))->count(),
                // 답변을 기다리는 1:1 문의(테이블이 생기기 전에는 0)
                'inquiries' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_inquiries')
                    ? $db->table('starttoo_inquiries')->where('status', 'waiting')->count() : 0,
                // 외부 광고: 새 문의 + 입금 확인이 필요한 계약(테이블이 생기기 전에는 0)
                'adSales' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_ad_contracts')
                    ? $db->table('starttoo_ad_inquiries')->where('status', 'new')->count()
                        + $db->table('starttoo_ad_contracts')->where('status', 'payment_reported')->count() : 0,
            ] + (\Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_videos') ? [
                // 무빙: 오늘 변환 · 업로드 실패, 신고 누적으로 숨겨진(검토 중) 영상 게시물
                'videoFailed' => $db->table('starttoo_videos')->whereIn('status', ['encode_failed', 'upload_failed'])->where('created_at', '>=', today())->count(),
                'videoHeld' => $db->table('starttoo_videos as v')->where('v.status', 'published')
                    ->where(fn ($w) => $w->whereExists(fn ($q) => $q->selectRaw('1')->from('starttoo_artworks as a')->where('v.published_type', 'artwork')->whereColumn('a.id', 'v.published_id')->where('a.moderation_hidden', true)->whereNull('a.moderation_removed_at'))
                        ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('starttoo_posts as p')->where('v.published_type', 'post')->whereColumn('p.id', 'v.published_id')->where('p.moderation_hidden', true)->whereNull('p.moderation_removed_at')))
                    ->count(),
            ] : ['videoFailed' => 0, 'videoHeld' => 0]) + [
                // 중고거래 검토 필요 글(감시어 · 중복). 신고는 신고함에서 센다
                'used' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasColumn('starttoo_used_items', 'review_flag')
                    ? $db->table('starttoo_used_items')->whereIn('review_flag', ['banned_word', 'duplicate'])->where('moderation_hidden', false)->count() : 0,
            ] + [
                // 특집: 게시 중 · 예약 특집 가운데 블록 최소 개수가 모자란 특집(작가가 빼거나 원본이 숨겨짐)
                'features' => \Illuminate\Support\Facades\Schema::connection($db->getName())->hasTable('starttoo_features')
                    ? app(\App\Services\Starttoo\Features::class)->alerts() : 0,
            ];
        });
    }

    public static function forgetBadges(): void
    {
        Cache::forget('starttoo:admin:badges');
    }

    // ── 화면끼리 잇는 링크 ─────────────────────────
    // 회원 · 콘텐츠 · 신고 · 예약 · 푸시를 서로 오가게 한다

    /** 회원 상세 */
    public static function memberUrl(int|string|null $userId): ?string
    {
        return $userId ? route('admin.members.show', (int) $userId) : null;
    }

    /** 이 회원이 받은 신고 · 이 회원의 예약 · 이 회원의 콘텐츠 */
    public static function memberReportsUrl(int $userId): string
    {
        return route('admin.reports', ['tab' => '전체', 'subject' => $userId]);
    }

    /** 회원의 예약 목록: 결제를 끈 동안은 직접 거래 예약 콘솔, 켜면 결제 예약 화면(둘 다 member 필터) */
    public static function memberBookingsUrl(int $userId): string
    {
        return \App\Services\Starttoo\Reservations::paymentsEnabled()
            ? route('admin.payments', ['member' => $userId])
            : route('admin.direct-bookings', ['tab' => '전체', 'member' => $userId]);
    }

    public static function memberContentsUrl(int $userId): string
    {
        return route('admin.contents', ['author' => $userId]);
    }

    /** 콘텐츠 상세(작품 · 게시물 · 리뷰 · 커뮤니티 · 중고거래) */
    public static function contentUrl(string $type, string|int $id): ?string
    {
        // 댓글(작품 · 게시물 · 커뮤니티) → 게시물 · 작품의 「댓글」 탭에서 그 댓글만
        if (in_array($type, ['comment', 'post_comment', 'community_comment'], true)) {
            return route('admin.contents.comments', ['target' => "{$type}:{$id}"]);
        }
        return in_array($type, ['artwork', 'post', 'review', 'community', 'used'], true)
            ? route('admin.contents.show', [$type, (string) $id]) : null;
    }

    /** 앱 밖 공개 미리보기 페이지(공유 링크와 같은 주소). 공개된 것만 열린다 */
    public static function publicUrl(string $type, string|int $id): ?string
    {
        $path = ['artwork' => '/artwork', 'post' => '/post', 'community' => '/community/post', 'user' => '/user', 'shop' => '/shop'][$type] ?? null;
        return $path ? url($path) . '?id=' . rawurlencode((string) $id) : null;
    }

    public static function date(mixed $at, string $format = 'Y.m.d'): string
    {
        return $at ? Carbon::parse($at)->timezone('Asia/Seoul')->format($format) : '-';
    }

    /** 방금 전 · 12분 전 · 3시간 전 · 어제 · 5일 전 · 2주 전 · 2026.05.03 */
    public static function ago(mixed $at): string
    {
        if (!$at) return '-';
        $t = Carbon::parse($at);
        $s = max(0, (int) abs(now()->diffInSeconds($t)));
        return match (true) {
            $s < 60 => '방금 전',
            $s < 3600 => intdiv($s, 60) . '분 전',
            $s < 86400 => intdiv($s, 3600) . '시간 전',
            $s < 172800 => '어제',
            $s < 604800 => intdiv($s, 86400) . '일 전',
            $s < 2592000 => intdiv($s, 604800) . '주 전',
            default => self::date($t),
        };
    }

    public static function won(int $amount): string
    {
        return number_format($amount) . '원';
    }

    // ── 번호 표기(2026-12-16): 화면에는 「대상 이름 #번호」, 저장(감사 로그 대상 등)은 예전 코드(U-12) 그대로 ──

    /** 내부 코드 접두사 → 대상 이름 */
    public const REF = ['U' => '회원', 'B' => '예약', 'R' => '결제 예약', 'OQ' => '오픈견적', 'Q' => '견적', 'I' => '문의',
        'C' => '상담 채팅', 'T' => '거래 채팅', 'VM' => '가상 모델', 'P' => '박스페이 프로젝트'];

    /** ref('U', 12) → 「회원 #12」 */
    public static function ref(string $prefix, int|string|null $id): string
    {
        if ($id === null || $id === '') return '-';
        return (self::REF[$prefix] ?? $prefix) . ' #' . $id;
    }

    /** 글 안의 옛 코드(U-12 · OQ-5 · B-34 …)를 「회원 #12」 꼴로(감사 로그 대상 · 저장된 문구 표시용) */
    public static function refText(?string $text): string
    {
        if ($text === null || $text === '') return '-';
        // 예전 기록의 「회원 U-12」처럼 앞에 같은 이름이 붙어 있으면 「회원 회원 #12」가 되지 않게 이름을 한 번만 쓴다
        $names = implode('|', array_map(fn ($n) => preg_quote($n, '/'), self::REF));
        return preg_replace_callback('/(?:(' . $names . ')\s+)?(?<![A-Za-z0-9])(OQ|VM|U|B|R|Q|I|C|T|P)-(\d+)(?![A-Za-z0-9-])/u',
            fn ($m) => ($m[1] !== '' && $m[1] !== (self::REF[$m[2]] ?? null) ? $m[1] . ' ' : '') . self::ref($m[2], $m[3]), $text) ?? $text;
    }

    /**
     * 검색 칸의 번호: 새 표기(회원 #12 · #12 · 12)와 옛 표기(U-12 · U12) 모두 받는다.
     * $prefix 가 다른 접두사(B-12 를 회원 검색에)면 null.
     */
    public static function parseId(?string $q, string $prefix): ?int
    {
        $q = trim((string) $q);
        if ($q === '') return null;
        $name = preg_quote(self::REF[$prefix] ?? $prefix, '/');
        $code = preg_quote($prefix, '/');
        if (preg_match('/^(?:(?:' . $code . ')-?|(?:' . $name . ')\s*#?\s*|#)?(\d{1,12})$/iu', $q, $m)) return (int) $m[1];
        return null;
    }

    /** 결제를 켜야 쓰는 칸 · 탭 표시(회색 + 안내) */
    public const PAYMENTS_OFF_NOTE = '결제 켜면 사용';
    public const PAYMENTS_OFF_STYLE = 'opacity: 0.5; filter: grayscale(1)';

    public static function paymentsOn(): bool
    {
        return (bool) config('starttoo.payments_enabled', false);
    }

    /** 「기술 정보」(큐 이름 · .env 변수 · 내부 코드 등)는 최고 관리자에게만 접어서 보여 준다 */
    public static function showTech(?object $admin): bool
    {
        return ($admin->role ?? null) === 'super';
    }

    /** 실명 가리기: 김하늘 → 김*늘, 이준 → 이* */
    public static function maskName(?string $name): string
    {
        if (!$name) return '-';
        $chars = mb_str_split($name);
        $n = count($chars);
        if ($n <= 1) return '*';
        if ($n === 2) return $chars[0] . '*';
        return $chars[0] . str_repeat('*', $n - 2) . $chars[$n - 1];
    }

    /** 면허 번호 가리기: 끝 2자리만 */
    public static function maskCode(?string $code): string
    {
        if (!$code) return '-';
        $len = mb_strlen($code);
        return $len <= 2 ? str_repeat('*', $len) : str_repeat('*', $len - 2) . mb_substr($code, -2);
    }
}
