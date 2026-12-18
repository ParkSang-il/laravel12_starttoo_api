<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * F17 오픈견적(서비스 약관 제15조의2, 2026-12-15 결정).
 * - 고객만 올린다(승인 작가 계정은 못 올림). 본인인증 만 19세(Bookings::ageState 와 같은 규칙) · 동의 2개 기록.
 * - 활동 중 작가(정지 · 철회 소명 중 · 운영 숨김 제외, 셀러 등록은 조건 아님)가 본다. 피드 기본은 상점 지역이고 다른 시 · 도도 골라 보고
 *   견적을 보낼 수 있다(R6). 새 요청 알림 · 홈 카드 · 스튜디오 배지는 상점 지역만.
 * - 작가 견적 = 기존 직접 거래 견적과 같은 필드 · 검증 + 한마디 · 비슷한 작업 3개. 요청당 작가 1개(고치면 v2).
 * - 고객이 반응(「이 견적으로 예약」 · 「문의하기」)하기 전까지 작가에게 고객 정보를 주지 않는다.
 *   반응하면 Consultations::attachOpenQuote 로 방 · 요청서 · 견적을 붙이고, 예약이면 Bookings::request 를 그대로 부른다.
 * - 올린 날부터 N일 뒤 자동 마감 · 마감 1일 전 알림 · 마감 M일 뒤 사진 삭제(채팅방에 붙은 요청서 사진은 보관).
 * - 연락처 감지는 하지 않는다.
 */
class OpenRequests
{
    public const KINDS = ['new' => '새 타투', 'cover' => '커버업'];
    public const SIZES = ['S' => '5cm 이하', 'M' => '5~15cm', 'L' => '15cm 이상'];
    public const TIMINGS = ['this_month' => '이번 달', 'in_2_months' => '1~2달 안', 'later' => '3달 이후', 'any' => '상관없음'];
    public const UNKNOWN_STYLE = 'unknown';
    // 1차 뒤 agree_publish 문구가 바뀌었다(받는 작가 범위): 같은 날 두 번째 판
    public const CONSENT_TEXT_VERSION = '2026-12-15b';
    public const CONSENTS = [
        'agree_publish' => '요청 사진과 내용이 오픈견적을 보는 작가에게 보이는 데 동의해요(이 지역 작가에게 알림이 가고, 다른 지역 작가도 볼 수 있어요)',
        'agree_reference' => '참고 이미지는 참고용이며, 다른 작가 도안의 복제를 요청하지 않아요',
    ];

    /** 「agree_publish」 동의 고지(예약 요청의 제3자 제공 고지와 같은 틀: 받는 자 · 목적 · 항목 · 보유 기간 · 거부 시 불이익) */
    public function provideNotice(): array
    {
        $keep = $this->rules()->int('openq.photo_keep_days');
        return ['to' => '오픈견적을 보는 작가(고른 지역 작가에게는 새 요청 알림이 가요)', 'purpose' => '타투 견적 작성 · 제안',
            'items' => '요청 사진(참고 이미지 · 부위 사진), 작업 종류 · 부위 · 크기 · 스타일 · 지역 · 예산 · 희망 시기 · 요청 내용(닉네임 · 연락처는 주지 않아요)',
            'retention' => "요청 마감 후 {$keep}일(그 뒤 사진과 요청 내용 삭제)",
            'refuse' => '동의하지 않으면 오픈견적을 올릴 수 없어요.'];
    }

    private function db() { return app(ProjectDatabase::class)->database(); }
    private function rules(): RuleValues { return app(RuleValues::class); }

    // ── 공통 ─────────────────────────────────────

    private function regionLabels(): array
    {
        return collect(app(Profiles::class)->options()['regions'])->reject(fn ($r) => $r['id'] === 'all')->pluck('label', 'id')->all();
    }

    private function styleLabels(): array
    {
        return collect(app(Artworks::class)->options()['styles'])->pluck('label', 'id')->all();
    }

    private function partLabels(): array
    {
        return collect(app(Artworks::class)->options()['body_parts'])->pluck('label', 'id')->all();
    }

    /** 오픈견적을 볼 · 견적을 보낼 수 있는 작가(활동 중 · 승인 · 운영 숨김 아님 · 철회 소명 중 아님) */
    private function activeArtists(bool $withoutTestSeeds = false)
    {
        $q = $this->db()->table('starttoo_users as au')->join('starttoo_shops as ash', 'ash.user_id', '=', 'au.id')
            ->where('au.status', 'active')->where('au.artist_status', 'approved')->where('au.moderation_hidden', false)
            ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('starttoo_artist_applications as aa')
                ->whereColumn('aa.user_id', 'au.id')->whereNotNull('aa.revoke_requested_at'));
        // 기기 테스트 더미 작가는 지역 작가 수 · 새 요청 알림 대상에서만 뺀다(그 견적에 반응 · 예약하는 테스트는 되게)
        if ($withoutTestSeeds) $this->hideTestSeeds($q, 'au.id');
        return $q;
    }

    /**
     * 기기 테스트 더미(starttoo:seed-test)를 가린다: 더미 회원($userCol)이나 추적된 요청($requestCol)이면 뺀다.
     * $viewer 를 주면 그 작가가 B 인 살아 있는 실행의 것은 보여 준다. 추적 표가 없으면(000097 전 배포 · 롤백) 건너뛴다.
     */
    private function hideTestSeeds($q, string $userCol, ?string $requestCol = null, ?int $viewer = null): void
    {
        if (!TestSeeds::enabled()) return;
        $q->whereNotExists(fn ($t) => $t->selectRaw('1')->from('starttoo_test_seeds as ts')->join('starttoo_test_seed_runs as tr', 'tr.id', '=', 'ts.run_id')
            ->when($viewer !== null, fn ($w) => $w->where('tr.artist_id', '<>', $viewer))
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('ts.table_name', 'starttoo_users')->whereColumn('ts.row_id', $userCol))
                ->when($requestCol !== null, fn ($o) => $o->orWhere(fn ($x) => $x->where('ts.table_name', 'starttoo_open_requests')->whereColumn('ts.row_id', $requestCol)))));
    }

    private function artistActive(int $artist): bool
    {
        return $this->activeArtists()->where('au.id', $artist)->exists();
    }

    /** 지역별 활동 작가 수 */
    public function supply(?string $region = null): array
    {
        $q = $this->activeArtists(true)->whereNotNull('ash.region');
        if ($region !== null) $q->where('ash.region', $region);
        return $q->groupBy('ash.region')->selectRaw('ash.region, count(*) as n')->pluck('n', 'region')->map(fn ($n) => (int) $n)->all();
    }

    /** 지역 작가 수는 앱에 주지 않는다(2026-12-16 결정): 기준(openq.min_artists) 이하면 「적어요」 안내만 */
    private function fewArtists(int $count): bool { return $count <= $this->rules()->int('openq.min_artists'); }

    public const FEW_ARTISTS_NOTE = '이 지역은 아직 작가가 적어요 · 견적이 적게 올 수 있어요';

    private function supplyNote(string $region): array
    {
        $few = $this->fewArtists($this->supply($region)[$region] ?? 0);
        return ['artist_few' => $few, 'artist_note' => $few ? self::FEW_ARTISTS_NOTE : null];
    }

    /** 예산 표시(앱 · 관리자 · 채팅 요청서 공통): 20~40만 원 · 20만 원 이상 · 15만 원 이하 · 상관없음 */
    public function budgetLabel(object $r): string
    {
        $won = fn (int $v) => $v % 10000 === 0 ? number_format($v / 10000).'만 원' : number_format($v).'원';
        if ($r->budget_min === null && $r->budget_max === null) return '상관없음';
        if ($r->budget_min !== null && $r->budget_max !== null) {
            $a = (int) $r->budget_min; $b = (int) $r->budget_max;
            return ($a % 10000 === 0 && $b % 10000 === 0) ? number_format($a / 10000).'~'.number_format($b / 10000).'만 원' : number_format($a).'~'.number_format($b).'원';
        }
        return $r->budget_min !== null ? $won((int) $r->budget_min).' 이상' : $won((int) $r->budget_max).' 이하';
    }

    private function images(object $r, string $column, int $width): array
    {
        $paths = json_decode($r->{$column} ?? '[]', true) ?: [];
        return array_values(array_map(fn ($p) => app(MediaUrls::class)->url($p, $width), $paths));
    }

    /** 요청 한 건(작가 · 고객 공통, 요청자 정보 없음) */
    private function requestView(object $r, int $width = 600): array
    {
        $parts = $this->partLabels();
        $styles = $this->styleLabels();
        $regions = $this->regionLabels();
        $style = $r->style ? ($styles[$r->style] ?? $r->style) : null;
        $part = $parts[$r->body_part] ?? $r->body_part;
        $open = $r->status === 'open';
        $daysLeft = $open ? max(0, (int) ceil(now()->diffInMinutes(Carbon::parse($r->closes_at), false) / 1440)) : 0;
        $ref = $this->images($r, 'ref_images', $width);
        $body = $this->images($r, 'body_images', $width);
        return [
            'id' => (int) $r->id, 'kind' => $r->kind, 'kind_label' => self::KINDS[$r->kind] ?? $r->kind,
            'body_part' => $r->body_part, 'body_part_label' => $part, 'size' => $r->size, 'size_label' => $r->size.'('.(self::SIZES[$r->size] ?? '').')',
            'style' => $r->style ?? self::UNKNOWN_STYLE, 'style_label' => $style ?? '스타일 미정',
            'region' => $r->region, 'region_label' => $regions[$r->region] ?? $r->region,
            'budget_min' => $r->budget_min !== null ? (int) $r->budget_min : null, 'budget_max' => $r->budget_max !== null ? (int) $r->budget_max : null,
            'budget_label' => $this->budgetLabel($r), 'timing' => $r->timing, 'timing_label' => self::TIMINGS[$r->timing] ?? $r->timing,
            'title' => ($r->text_purged_at ?? null) !== null ? '보관 기간이 지나 내용이 삭제된 요청'
                : implode(' · ', array_filter([$part, $r->size, $r->kind === 'cover' ? '커버업' : ($style ?? '스타일 미정')])),
            'purged' => ($r->text_purged_at ?? null) !== null,
            'memo' => $r->memo, 'ref_images' => $ref, 'body_images' => $body, 'photo_count' => count($ref) + count($body),
            'cover_url' => $ref[0] ?? $body[0] ?? null,
            'status' => $open ? 'open' : 'closed', 'close_reason' => $r->close_reason, 'hidden' => $this->operatorHidden($r),
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(), 'closes_at' => Carbon::parse($r->closes_at)->toIso8601String(),
            'closed_at' => $r->closed_at ? Carbon::parse($r->closed_at)->toIso8601String() : null, 'days_left' => $daysLeft,
            'fresh' => Carbon::parse($r->created_at)->gt(now()->subDay()),
        ];
    }

    // ── 고객: 올리기 ─────────────────────────────

    /** C-REQ-01 작성 화면 선택지 · 본인인증 상태 · 동의 문구 */
    public function form(int $viewer): array
    {
        $supply = $this->supply();
        return [
            'can_post' => !$this->isArtist($viewer), 'age_state' => app(Bookings::class)->ageState($viewer),
            'identity_provider' => app(IdentityVerifications::class)->provider(),
            'kinds' => $this->pairs(self::KINDS), 'sizes' => collect(self::SIZES)->map(fn ($hint, $id) => ['id' => $id, 'label' => $id, 'hint' => $hint])->values()->all(),
            'body_parts' => app(Artworks::class)->options()['body_parts'],
            'styles' => [...app(Artworks::class)->options()['styles'], ['id' => self::UNKNOWN_STYLE, 'label' => '잘 모르겠어요']],
            'regions' => collect($this->regionLabels())
                ->map(fn ($label, $id) => ['id' => $id, 'label' => $label, 'few' => $this->fewArtists($supply[$id] ?? 0)])->values()->all(),
            'few_note' => self::FEW_ARTISTS_NOTE,
            'timings' => $this->pairs(self::TIMINGS),
            'consents' => collect(self::CONSENTS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'provide' => $this->provideNotice(),
            'close_days' => $this->rules()->int('openq.close_days'),
        ];
    }

    private function pairs(array $map): array
    {
        return collect($map)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values()->all();
    }

    /** 작가 계정(승인 · 활동 종료 처리 중 leaving 포함)은 오픈견적을 올리지 못한다 */
    private function isArtist(int $viewer): bool
    {
        return in_array($this->db()->table('starttoo_users')->where('id', $viewer)->value('artist_status'), ['approved', 'leaving'], true);
    }

    /** 열린 요청: status open 이고 마감 시각 전 */
    private function isOpen(object $r): bool
    {
        return $r->status === 'open' && Carbon::parse($r->closes_at)->isFuture();
    }

    public function create(int $viewer, array $input): array
    {
        $v = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'body_part' => ['required', Rule::in(array_keys($this->partLabels()))],
            'size' => ['required', Rule::in(array_keys(self::SIZES))],
            'style' => ['required', Rule::in([...array_keys($this->styleLabels()), self::UNKNOWN_STYLE])],
            'region' => ['required', Rule::in(array_keys($this->regionLabels()))],
            'budget_min' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'budget_max' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'timing' => ['required', Rule::in(array_keys(self::TIMINGS))],
            'memo' => ['nullable', 'string', 'max:1000'],
            'ref_media_ids' => ['sometimes', 'array', 'max:5'], 'ref_media_ids.*' => ['uuid', 'distinct'],
            'body_media_ids' => ['sometimes', 'array', 'max:3'], 'body_media_ids.*' => ['uuid', 'distinct'],
            'agree_publish' => ['required', 'accepted'], 'agree_reference' => ['required', 'accepted'],
        ]);
        if ($v->fails()) {
            $missing = array_values(array_intersect(array_keys($v->errors()->toArray()), array_keys(self::CONSENTS)));
            if ($missing) $this->fail(422, 'CONSENT_REQUIRED', '안내에 동의해야 올릴 수 있어요.');
            $this->fail(422, 'INVALID_OPEN_REQUEST', '오픈견적 내용을 확인해주세요.');
        }
        $in = $v->validated();
        $done = $this->db()->table('starttoo_open_requests')->where('customer_id', $viewer)->where('client_id', $in['client_id'])->first();
        if ($done) return $this->showMine($viewer, (int) $done->id);
        // 요청 내용(메모)은 필수(2026-12-16 결정)
        if (trim((string) ($in['memo'] ?? '')) === '') $this->fail(422, 'OPEN_REQUEST_MEMO', '요청 내용을 적어야 올릴 수 있어요.');
        $this->assertNoContact(['memo' => $in['memo'] ?? null]);
        if ($this->isArtist($viewer)) $this->fail(403, 'OPEN_REQUEST_CUSTOMER_ONLY', '오픈견적은 고객 계정만 올릴 수 있어요.');
        match (app(Bookings::class)->ageState($viewer)) {
            'identity_required' => $this->fail(403, 'IDENTITY_REQUIRED', '오픈견적을 올리려면 본인인증이 필요해요.'),
            'underage' => $this->fail(403, 'OPEN_REQUEST_UNDERAGE', '만 19세 이상만 오픈견적을 올릴 수 있어요.'),
            default => null,
        };
        $min = $in['budget_min'] ?? null;
        $max = $in['budget_max'] ?? null;
        if ($min !== null && $max !== null && $min > $max) $this->fail(422, 'INVALID_OPEN_REQUEST', '예산 범위를 확인해주세요.');
        $ref = array_values($in['ref_media_ids'] ?? []);
        $body = array_values($in['body_media_ids'] ?? []);
        // 커버업(R7): 지금 있는 문신 사진과 참고 이미지 둘 다 1장 이상
        if ($in['kind'] === 'cover' && (!$body || !$ref)) $this->fail(422, 'OPEN_REQUEST_COVER_PHOTO', '커버업은 지금 있는 문신 사진과 참고 이미지가 각각 1장 이상 필요해요.');
        // 새 타투도 참고 이미지 1장 이상(디자인 OpenRequestWrite · 2026-12-16), 부위 사진은 선택
        if (!$ref) $this->fail(422, 'OPEN_REQUEST_PHOTO', '참고 이미지를 1장 이상 넣어주세요.');
        $key = 'starttoo:openq:create:'.$viewer;
        if (RateLimiter::tooManyAttempts($key, 5)) $this->fail(429, 'OPEN_REQUEST_RATE_LIMIT', '잠시 후 다시 올려주세요.');
        RateLimiter::hit($key, 3600);
        $id = $this->db()->transaction(function () use ($viewer, $in, $min, $max, $ref, $body) {
            $this->db()->table('starttoo_users')->where('id', $viewer)->lockForUpdate()->first();
            $this->assertCap($viewer);
            $now = now();
            // 사진은 기존 작품 업로드와 같은 변환(EXIF · 위치 정보 제거, 긴 변 1600px)을 거친 것만 받는다
            $refPaths = array_values(app(ArtworkUploads::class)->claim($viewer, $ref));
            $bodyPaths = array_values(app(ArtworkUploads::class)->claim($viewer, $body));
            return $this->db()->table('starttoo_open_requests')->insertGetId([
                'customer_id' => $viewer, 'client_id' => $in['client_id'], 'kind' => $in['kind'], 'body_part' => $in['body_part'], 'size' => $in['size'],
                'style' => $in['style'] === self::UNKNOWN_STYLE ? null : $in['style'], 'region' => $in['region'],
                'budget_min' => $min, 'budget_max' => $max, 'timing' => $in['timing'], 'memo' => trim((string) ($in['memo'] ?? '')) ?: null,
                'ref_images' => json_encode($refPaths), 'body_images' => json_encode($bodyPaths),
                'status' => 'open', 'closes_at' => $now->copy()->addDays($this->rules()->int('openq.close_days')),
                'consent' => json_encode(['agreed_at' => $now->toIso8601String(), 'consent_text_version' => self::CONSENT_TEXT_VERSION,
                    'items' => self::CONSENTS, 'provide' => $this->provideNotice(), 'policy_versions' => app(Reservations::class)->policyVersions()], JSON_UNESCAPED_UNICODE),
                'age_check' => 'identity', 'age_checked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }, 3);
        $this->announce((int) $id);
        return $this->showMine($viewer, (int) $id);
    }

    /** 상한(기본 꺼짐): 켜져 있으면 진행 중인 오픈견적이 N개 미만일 때만 올리거나 다시 열 수 있다 */
    private function assertCap(int $viewer, ?int $except = null): void
    {
        if (!$this->rules()->get('openq.cap_enabled')) return;
        $cap = $this->rules()->int('openq.cap');
        $q = $this->db()->table('starttoo_open_requests')->where('customer_id', $viewer)->where('status', 'open')->where(fn ($w) => $w->whereNull('hidden_at')->orWhere('hide_auto', true));
        if ($except) $q->where('id', '<>', $except);
        if ($q->count() >= $cap) $this->fail(409, 'OPEN_REQUEST_CAP', "진행 중인 오픈견적은 {$cap}개까지 올릴 수 있어요. 하나를 마감한 뒤 올려주세요.");
    }

    /** 새 요청 → 같은 지역 활동 작가에게 즉시 알림(「새 오픈견적 요청」 설정을 끄면 알림함에만) */
    private function announce(int $id): void
    {
        $r = $this->db()->table('starttoo_open_requests')->where('id', $id)->first();
        if (!$r) return;
        $prefs = app(UserPreferences::class);
        $artists = $this->activeArtists(true)->where('ash.region', $r->region)->where('au.id', '<>', $r->customer_id)->pluck('au.id');
        foreach ($artists as $artist) {
            if (app(Blocks::class)->between((int) $artist, (int) $r->customer_id)) continue;
            try {
                app(Notifications::class)->notice((int) $artist, 'open_req_new', 'open_request', (string) $id, 'new',
                    $prefs->pushAllowed((int) $artist, 'open_req_new'));
            } catch (\Throwable $e) { report($e); }
        }
    }

    private function noticeCustomer(object $r, string $variant): void
    {
        try {
            app(Notifications::class)->notice((int) $r->customer_id, 'open_quote', 'open_request', (string) $r->id, $variant,
                app(UserPreferences::class)->pushAllowed((int) $r->customer_id, 'open_quote'));
        } catch (\Throwable $e) { report($e); }
    }

    private function noticeArtist(int $artist, int $requestId, string $variant): void
    {
        try {
            app(Notifications::class)->notice($artist, 'open_artist', 'open_request', (string) $requestId, $variant,
                app(UserPreferences::class)->pushAllowed($artist, 'open_artist'));
        } catch (\Throwable $e) { report($e); }
    }

    // ── 고객: 내 오픈견적 ────────────────────────

    /** C-REQ-03 내 오픈견적(tab: open 진행 중 · closed 마감 · all) */
    public function mine(int $viewer, array $input): array
    {
        if (Validator::make($input, ['tab' => ['nullable', Rule::in(['open', 'closed', 'all'])], 'page' => ['nullable', 'integer', 'min:1']])->fails()) {
            $this->fail(422, 'INVALID_OPEN_REQUEST', '목록 조건을 확인해주세요.');
        }
        $tab = $input['tab'] ?? 'open';
        $page = (int) ($input['page'] ?? 1);
        $q = $this->db()->table('starttoo_open_requests')->where('customer_id', $viewer);
        if ($tab !== 'all') $q->where('status', $tab);
        $rows = $q->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * 20)->limit(21)->get();
        $counts = $this->visibleQuotes()->whereIn('oq.request_id', $rows->pluck('id'))->groupBy('oq.request_id')
            ->selectRaw('oq.request_id, count(*) as n')->pluck('n', 'request_id');
        $all = $this->db()->table('starttoo_open_requests')->where('customer_id', $viewer);
        return ['items' => $rows->take(20)->map(fn ($r) => $this->requestView($r, 300) + ['quote_count' => (int) ($counts[$r->id] ?? 0)])->values()->all(),
            'has_more' => $rows->count() > 20, 'page' => $page,
            'counts' => ['open' => (clone $all)->where('status', 'open')->count(), 'closed' => (clone $all)->where('status', 'closed')->count(), 'all' => (clone $all)->count(),
                // MY 메뉴 「받은 견적 M」: 진행 중인 내 오픈견적 전체에 받은 견적 수(첫 페이지만 세지 않는다)
                'open_quotes' => $this->visibleQuotes()->join('starttoo_open_requests as mr', 'mr.id', '=', 'oq.request_id')
                    ->where('mr.customer_id', $viewer)->where('mr.status', 'open')->count()]];
    }

    /** 고객에게 보이는 견적: 거두지 않음 · 운영 숨김 아님 · 작가가 활동 중 */
    private function visibleQuotes()
    {
        return $this->db()->table('starttoo_open_quotes as oq')->whereIn('oq.status', ['sent', 'reacted'])->whereNull('oq.hidden_at')
            ->whereExists(fn ($a) => $a->selectRaw('1')->from('starttoo_users as qa')->whereColumn('qa.id', 'oq.artist_id')
                ->where('qa.status', 'active')->where('qa.artist_status', 'approved')->where('qa.moderation_hidden', false)
                ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('starttoo_artist_applications as qaa')
                    ->whereColumn('qaa.user_id', 'qa.id')->whereNotNull('qaa.revoke_requested_at')));
    }

    private function mineRow(int $viewer, int $id, bool $lock = false): object
    {
        $q = $this->db()->table('starttoo_open_requests')->where('id', $id)->where('customer_id', $viewer);
        $r = ($lock ? $q->lockForUpdate() : $q)->first();
        if (!$r) $this->fail(404, 'OPEN_REQUEST_NOT_FOUND', '오픈견적을 찾을 수 없어요.');
        return $r;
    }

    /** C-REQ-02 받은 견적(sort: arrived 도착순 · price 낮은 금액순) */
    public function showMine(int $viewer, int $id, array $input = []): array
    {
        $r = $this->mineRow($viewer, $id);
        $sort = ($input['sort'] ?? 'arrived') === 'price' ? 'price' : 'arrived';
        $q = $this->visibleQuotes()->where('oq.request_id', $id);
        $sort === 'price' ? $q->orderBy('oq.total')->orderBy('oq.sent_at')->orderBy('oq.id') : $q->orderBy('oq.sent_at')->orderBy('oq.id');
        $quotes = $q->get(['oq.*']);
        $blocked = app(Blocks::class)->blockedAmong($viewer, $quotes->pluck('artist_id')->map(fn ($v) => (int) $v)->all());
        $quotes = $quotes->reject(fn ($o) => in_array((int) $o->artist_id, $blocked, true));
        $ctx = $this->customerQuoteContext($quotes);
        return ['request' => $this->requestView($r) + $this->supplyNote($r->region) + [
                'can_extend' => !$this->operatorHidden($r) && $r->close_reason !== 'admin' && $r->photos_deleted_at === null
                    && ($this->rules()->int('openq.extend_max') <= 0 || (int) $r->extend_count < $this->rules()->int('openq.extend_max')),
                'can_close' => $r->status === 'open',
                'can_reopen' => $r->status === 'closed' && !$this->operatorHidden($r) && $r->close_reason !== 'admin' && $r->photos_deleted_at === null,
                'extend_days' => $this->rules()->int('openq.extend_days'), 'close_days' => $this->rules()->int('openq.close_days')],
            'quotes' => $quotes->map(fn ($o) => $this->quoteForCustomer($o, $ctx, $this->operatorHidden($r)))->values()->all(), 'sort' => $sort];
    }

    /**
     * 운영자가 직접 숨긴 요청인가. 신고 24시간 미처리 자동 숨김(hide_auto)은 작가 피드 · 홈 카드 · 새 견적만 막고
     * 고객이 이미 받은 견적의 예약 · 문의는 막지 않는다(결정 S2 보완).
     */
    private function operatorHidden(object $r): bool
    {
        return $r->hidden_at !== null && !($r->hide_auto ?? false);
    }

    /**
     * 받은 견적 목록에 필요한 작가 정보를 한 번에(견적마다 따로 조회하지 않는다):
     * 작가 · 상점, 리뷰 수 · 평균, 최근 작품 20개의 대표 스타일, 견적에 붙인 작품 대표 사진.
     */
    private function customerQuoteContext($quotes): array
    {
        $ids = $quotes->pluck('artist_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        if (!$ids) return ['artists' => collect(), 'stats' => collect(), 'styles' => [], 'images' => collect()];
        $artists = $this->db()->table('starttoo_users as u')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'u.id')->whereIn('u.id', $ids)
            ->get(['u.id', 'u.nickname', 'u.avatar_path', 's.studio_name', 's.region'])->keyBy('id');
        $stats = $this->db()->table('starttoo_reviews')->whereIn('artist_id', $ids)->where('moderation_hidden', false)
            ->groupBy('artist_id')->selectRaw('artist_id, count(*) as n, avg(rating) as avg')->get()->keyBy('artist_id');
        // 작가별 최근 작품 20개(창 함수)
        $recent = $this->db()->query()->fromSub($this->db()->table('starttoo_artworks')->whereIn('user_id', $ids)
            ->selectRaw('user_id, styles, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY created_at DESC) as rn'), 'w')
            ->where('rn', '<=', 20)->orderBy('rn')->get(['user_id', 'styles'])->groupBy('user_id');
        $styles = [];
        foreach ($ids as $id) {
            $styles[$id] = collect($recent[$id] ?? [])->pluck('styles')->flatMap(fn ($s) => json_decode($s ?? '[]', true) ?: [])
                ->countBy()->sortDesc()->keys()->take(2)->map(fn ($s) => $this->styleLabels()[$s] ?? $s)->all();
        }
        $works = $quotes->flatMap(fn ($o) => json_decode($o->artwork_ids ?? '[]', true) ?: [])->unique()->values()->all();
        $images = $works ? $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $works)->where('position', 0)->pluck('path', 'artwork_id') : collect();
        return ['artists' => $artists, 'stats' => $stats, 'styles' => $styles, 'images' => $images];
    }

    /** $ctx: customerQuoteContext. $requestHidden: 운영이 요청을 숨겼으면 받은 견적으로 예약 · 문의할 수 없다 */
    private function quoteForCustomer(object $o, array $ctx, bool $requestHidden = false): array
    {
        $artist = $ctx['artists'][(int) $o->artist_id] ?? null;
        $stats = $ctx['stats'][(int) $o->artist_id] ?? null;
        $styles = $ctx['styles'][(int) $o->artist_id] ?? [];
        $expired = Carbon::parse($o->valid_until)->isPast();
        return $this->quoteFields($o, $ctx['images']) + [
            'artist' => ['id' => (int) $o->artist_id, 'nickname' => $artist->nickname ?? '', 'studio_name' => $artist->studio_name ?? null,
                'avatar_url' => app(MediaUrls::class)->url($artist->avatar_path ?? null, 120),
                'region_label' => $this->regionLabels()[$artist->region ?? ''] ?? null, 'styles' => $styles,
                'rating' => $stats && $stats->n ? round((float) $stats->avg, 1) : null, 'review_count' => (int) ($stats->n ?? 0)],
            'expired' => $expired, 'reacted' => $o->status === 'reacted', 'reaction' => $o->reaction,
            'consultation_id' => $o->consultation_id ? (int) $o->consultation_id : null,
            'can_book' => !$requestHidden && $o->status === 'sent' && !$expired, 'can_ask' => !$requestHidden && $o->status === 'sent',
        ];
    }

    /** 견적 필드(작가 · 고객 공통). $images: 목록에서 미리 모은 작품 대표 사진(없으면 이 견적 것만 조회) */
    private function quoteFields(object $o, $images = null): array
    {
        $works = json_decode($o->artwork_ids ?? '[]', true) ?: [];
        $images ??= $works ? $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $works)->where('position', 0)->pluck('path', 'artwork_id') : collect();
        return [
            'id' => (int) $o->id, 'request_id' => (int) $o->request_id, 'version' => (int) $o->version, 'status' => $o->status,
            'subject' => $o->subject, 'items' => json_decode($o->items, true) ?: [], 'total' => (int) $o->total, 'deposit' => (int) $o->deposit,
            'duration' => $o->duration, 'cancel_terms' => $o->cancel_terms, 'deposit_method' => $o->deposit_method, 'deposit_method_note' => $o->deposit_method_note,
            'deposit_method_label' => Consultations::depositMethodLabel($o->deposit_method, $o->deposit_method_note),
            'valid_days' => (int) $o->valid_days, 'valid_until' => Carbon::parse($o->valid_until)->toIso8601String(), 'message' => $o->message,
            'works' => collect($works)->filter(fn ($w) => isset($images[$w]))->map(fn ($w) => ['id' => $w, 'image_url' => app(MediaUrls::class)->url($images[$w], 300)])->values()->all(),
            'sent_at' => Carbon::parse($o->sent_at)->toIso8601String(), 'reacted_at' => $o->reacted_at ? Carbon::parse($o->reacted_at)->toIso8601String() : null,
        ];
    }

    /** 14일 연장(마감했어도 연장하면 다시 열린다). 운영이 마감 · 숨김한 요청은 못 한다. */
    public function extend(int $viewer, int $id): array
    {
        $this->db()->transaction(function () use ($viewer, $id) {
            $r = $this->mineRow($viewer, $id, true);
            if ($this->operatorHidden($r) || $r->close_reason === 'admin') $this->fail(409, 'OPEN_REQUEST_LOCKED', '운영 정책에 따라 처리된 오픈견적은 연장할 수 없어요.');
            if ($r->photos_deleted_at !== null) $this->fail(409, 'OPEN_REQUEST_EXPIRED', '보관 기간이 지나 연장할 수 없어요. 새로 올려주세요.');
            // 연장 횟수 상한(openq.extend_max, 0 = 무제한)
            $maxExtend = $this->rules()->int('openq.extend_max');
            if ($maxExtend > 0 && (int) $r->extend_count >= $maxExtend) $this->fail(409, 'OPEN_REQUEST_EXTEND_LIMIT', "연장은 {$maxExtend}번까지 할 수 있어요.");
            if ($r->status !== 'open') $this->assertCap($viewer, $id);
            $from = Carbon::parse($r->closes_at)->max(now());
            $this->db()->table('starttoo_open_requests')->where('id', $id)->update(['status' => 'open', 'close_reason' => null, 'closed_at' => null,
                'closes_at' => $from->addDays($this->rules()->int('openq.extend_days')), 'extend_count' => (int) $r->extend_count + 1,
                'remind_sent_at' => null, 'updated_at' => now()]);
        }, 3);
        return $this->showMine($viewer, $id);
    }

    /** 직접 마감. 받은 견적은 유효기간 안이면 계속 예약할 수 있다. */
    public function close(int $viewer, int $id): array
    {
        $this->db()->transaction(function () use ($viewer, $id) {
            $r = $this->mineRow($viewer, $id, true);
            if ($r->status !== 'open') return;
            $this->db()->table('starttoo_open_requests')->where('id', $id)->update(['status' => 'closed', 'close_reason' => 'self', 'closed_at' => now(), 'updated_at' => now()]);
        }, 3);
        return $this->showMine($viewer, $id);
    }

    /** 다시 열기: 마감 시각이 지났으면 오늘부터 다시 N일 */
    public function reopen(int $viewer, int $id): array
    {
        $this->db()->transaction(function () use ($viewer, $id) {
            $r = $this->mineRow($viewer, $id, true);
            if ($r->status === 'open') return;
            if ($this->operatorHidden($r) || $r->close_reason === 'admin') $this->fail(409, 'OPEN_REQUEST_LOCKED', '운영 정책에 따라 처리된 오픈견적은 다시 열 수 없어요.');
            if ($r->photos_deleted_at !== null) $this->fail(409, 'OPEN_REQUEST_EXPIRED', '사진 보관 기간이 지나 다시 열 수 없어요. 새로 올려주세요.');
            $this->assertCap($viewer, $id);
            $closes = Carbon::parse($r->closes_at);
            $this->db()->table('starttoo_open_requests')->where('id', $id)->update(['status' => 'open', 'close_reason' => null, 'closed_at' => null,
                'closes_at' => $closes->isPast() ? now()->addDays($this->rules()->int('openq.close_days')) : $closes, 'remind_sent_at' => null, 'updated_at' => now()]);
        }, 3);
        return $this->showMine($viewer, $id);
    }

    // ── 고객: 반응 ───────────────────────────────

    /**
     * 「이 견적으로 예약」 화면에 필요한 것(대화방 없이): 견적 · 작가 · 판매자 표시 · 나이 확인 · 제3자 제공 문구.
     * 이 화면을 열기만 해서는 아무것도 바뀌지 않는다(반응 · 닉네임 공개는 예약 요청을 보낼 때).
     */
    public function bookingInfo(int $viewer, int $quoteId): array
    {
        $o = $this->db()->table('starttoo_open_quotes')->where('id', $quoteId)->where('customer_id', $viewer)->first();
        if (!$o) $this->fail(404, 'OPEN_QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
        $r = $this->db()->table('starttoo_open_requests')->where('id', $o->request_id)->first();
        if ($o->status !== 'sent' || $o->hidden_at !== null || !$r || $this->operatorHidden($r) || !$this->artistActive((int) $o->artist_id)) {
            $this->fail(409, 'OPEN_QUOTE_UNAVAILABLE', '이 견적은 더 이상 이용할 수 없어요.');
        }
        // 유효기간이 지난 견적은 예약 화면을 열지 않는다(react 와 같은 기준)
        if (Carbon::parse($o->valid_until)->isPast()) $this->fail(409, 'OPEN_QUOTE_EXPIRED', '유효기간이 지난 견적이에요. 예약하려면 작가에게 문의해 주세요.');
        return ['quote' => $this->quoteFields($o) + ['balance' => max(0, (int) $o->total - (int) $o->deposit), 'state' => 'active', 'latest_id' => (int) $o->id],
            'artist_id' => (int) $o->artist_id,
            'seller' => app(Reservations::class)->seller((int) $o->artist_id),
            'age_state' => app(Bookings::class)->ageState($viewer),
            'identity_provider' => app(IdentityVerifications::class)->provider(),
            'privacy_provide' => app(Bookings::class)->privacyProvide()];
    }

    /**
     * 「이 견적으로 예약」(action=book) · 「문의하기」(action=ask). 반응한 견적은 잠기고(작가가 못 고침) 대화방이 열리며,
     * 그 견적이 방의 최신 견적이 된다(같은 작가의 이전 견적은 대체, Q6).
     * book 은 예약 요청을 실제로 보낼 때 한 번에 처리한다(기존 예약 요청과 같은 입력: date · time · client_id · agree_privacy_provide).
     * 예약 화면을 열고 나가기만 하면 아무것도 바뀌지 않는다(2026-12-15 결정 D3).
     * version: 고객이 본 견적 버전. 작가가 그새 고쳤으면 409 OPEN_QUOTE_CHANGED(앱이 새 버전을 다시 보여 준다).
     */
    public function react(int $viewer, int $quoteId, array $input): array
    {
        // 예약(book)은 고객이 본 견적 버전이 꼭 있어야 한다(작가가 그새 고친 견적으로 예약되지 않게)
        if (Validator::make($input, ['action' => ['required', Rule::in(['book', 'ask'])], 'version' => ['required_if:action,book', 'nullable', 'integer', 'min:1']])->fails()) {
            $this->fail(422, 'INVALID_OPEN_REQUEST', '요청을 확인해주세요.');
        }
        $action = $input['action'];
        $o = $this->db()->table('starttoo_open_quotes')->where('id', $quoteId)->where('customer_id', $viewer)->first();
        if (!$o) $this->fail(404, 'OPEN_QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
        // 이미 반응한 견적: 대화방으로 보낸다(예약은 채팅의 견적에서)
        if ($o->status === 'reacted') {
            // 같은 예약 요청을 다시 보낸 경우(응답을 못 받고 재시도): 그때 만든 예약을 돌려준다
            $done = !empty($input['client_id']) ? $this->db()->table('starttoo_bookings')->where('customer_id', $viewer)->where('client_id', $input['client_id'])->value('id') : null;
            return ['consultation_id' => (int) $o->consultation_id, 'quote_id' => (int) $o->quote_id,
                'booking' => $done ? app(Bookings::class)->detail($viewer, (int) $done) : null, 'already' => true];
        }
        if ($action === 'book' && (empty($input['date']) || empty($input['time']))) $this->fail(422, 'INVALID_OPEN_REQUEST', '예약할 날짜와 시간을 골라주세요.');
        $direct = $action === 'book';
        if ($direct) {
            // 동의 · 본인인증은 Bookings::request 가 그대로 확인하지만, 방을 만들기 전에 먼저 막는다
            if (($input['agree_privacy_provide'] ?? false) !== true) {
                throw new HttpResponseException(response()->json(['code' => 'CONSENT_REQUIRED', 'missing' => 'agree_privacy_provide',
                    'message' => '작가에게 내 정보를 제공하는 데 동의해야 예약할 수 있어요.'], 422));
            }
            if ($state = app(Bookings::class)->ageState($viewer)) {
                $state === 'identity_required' ? $this->fail(403, 'IDENTITY_REQUIRED', '예약하려면 본인인증이 필요해요.') : $this->fail(403, 'BOOKING_UNDERAGE', '만 19세 이상만 예약할 수 있어요.');
            }
        }
        $requestId = (int) $o->request_id;
        $result = $this->db()->transaction(function () use ($viewer, $quoteId, $requestId, $action, $input, $direct) {
            // 잠금 순서: 요청 → 견적(sendQuote · withdraw 와 같다, 교착 방지)
            $r = $this->db()->table('starttoo_open_requests')->where('id', $requestId)->lockForUpdate()->first();
            $o = $this->db()->table('starttoo_open_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            if (isset($input['version']) && (int) $input['version'] !== (int) $o->version && $o->status === 'sent') {
                $this->fail(409, 'OPEN_QUOTE_CHANGED', '작가가 견적을 고쳤어요. 바뀐 견적을 확인해 주세요.');
            }
            if ($o->status !== 'sent' || $o->hidden_at !== null || $this->operatorHidden($r) || !$this->artistActive((int) $o->artist_id)
                || app(Blocks::class)->between($viewer, (int) $o->artist_id)) {
                $this->fail(409, 'OPEN_QUOTE_UNAVAILABLE', '이 견적은 더 이상 이용할 수 없어요.');
            }
            if ($action === 'book' && Carbon::parse($o->valid_until)->isPast()) {
                $this->fail(409, 'OPEN_QUOTE_EXPIRED', '유효기간이 지난 견적이에요. 예약하려면 작가에게 문의해 주세요.');
            }
            $refs = json_decode($r->ref_images ?? '[]', true) ?: [];
            $bodies = json_decode($r->body_images ?? '[]', true) ?: [];
            $attached = app(Consultations::class)->attachOpenQuote($viewer, (int) $o->artist_id, [
                'open_request_id' => (int) $r->id, 'body_part' => $r->body_part, 'size' => $r->size, 'budget' => $this->budgetLabel($r),
                'preferred_time' => self::TIMINGS[$r->timing] ?? null,
                'memo' => trim(implode("\n", array_filter(['[오픈견적] '.(self::KINDS[$r->kind] ?? '').' · '.($r->style ? ($this->styleLabels()[$r->style] ?? $r->style) : '스타일 미정'), $r->memo]))),
                'images' => [...$refs, ...$bodies],
            ], [
                'subject' => $o->subject, 'items' => $o->items, 'total' => (int) $o->total, 'deposit' => (int) $o->deposit, 'duration' => $o->duration,
                'cancel_terms' => $o->cancel_terms, 'deposit_method' => $o->deposit_method, 'deposit_method_note' => $o->deposit_method_note,
                'valid_until' => $o->valid_until, 'memo' => $o->message,
            ]);
            $this->db()->table('starttoo_open_quotes')->where('id', $o->id)->update(['status' => 'reacted', 'reaction' => $action, 'reacted_at' => now(),
                'quote_id' => $attached['quote_id'], 'consultation_id' => $attached['consultation_id'], 'updated_at' => now()]);
            $booking = null;
            if ($direct) {
                $booking = app(Bookings::class)->request($viewer, ['consultation_id' => $attached['consultation_id'], 'quote_id' => $attached['quote_id']]
                    + array_intersect_key($input, array_flip(['client_id', 'date', 'time', 'agree_privacy_provide'])));
            }
            return ['consultation_id' => $attached['consultation_id'], 'quote_id' => $attached['quote_id'], 'booking' => $booking, 'already' => false,
                'artist_id' => (int) $o->artist_id];
        }, 3);
        // 커밋 뒤에 알린다(예약 요청이 실패해 되돌려졌으면 알리지 않는다)
        $this->noticeArtist((int) $result['artist_id'], $requestId, 'reacted');
        unset($result['artist_id']);
        return $result;
    }

    // ── 작가 ─────────────────────────────────────

    private function assertArtist(int $artist): object
    {
        $shop = $this->activeArtists()->where('au.id', $artist)->first(['au.id', 'ash.region']);
        if (!$shop) $this->fail(403, 'OPEN_REQUEST_ARTIST_ONLY', '활동 중인 작가만 오픈견적을 볼 수 있어요.');
        if (!$shop->region) $this->fail(409, 'SHOP_REGION_REQUIRED', '상점 지역을 먼저 정해주세요. 같은 지역 오픈견적이 보여요.');
        return $shop;
    }

    /** 작가에게 보이는 요청: 열림(또는 내가 견적을 보낸 것) · 숨김 아님 · 내 상점 지역 · 차단 아님 · 고객 활동 중 */
    /**
     * 작가가 볼 수 있는 요청. $region null = 모든 지역(R6: 피드에서 다른 시 · 도를 골라 보고 견적도 보낼 수 있다).
     * 알림 · 홈 카드 · 스튜디오 배지는 상점 지역만 넘긴다.
     */
    private function artistScope(int $artist, ?string $region, bool $openOnly = true)
    {
        $q = $this->db()->table('starttoo_open_requests as r')->when($region !== null, fn ($w) => $w->where('r.region', $region))->whereNull('r.hidden_at')->where('r.customer_id', '<>', $artist)
            ->whereExists(fn ($u) => $u->selectRaw('1')->from('starttoo_users as ru')->whereColumn('ru.id', 'r.customer_id')->where('ru.status', 'active'));
        app(Blocks::class)->filter($q, 'r.customer_id', $artist);
        // 기기 테스트(starttoo:seed-test)의 더미 고객 요청 · A 이름으로 만든 테스트 요청은 그 실행의 작가 B 에게만 보인다
        $this->hideTestSeeds($q, 'r.customer_id', 'r.id', $artist);
        // 열린 요청 = status open 이고 마감 시각 전(자동 마감 배치가 돌기 전 틈도 막는다)
        if ($openOnly) $q->where('r.status', 'open')->where('r.closes_at', '>', now());
        return $q;
    }

    /** A-REQ-01 오픈견적 피드(kind: all · new · cover, style: all · 스타일 id. 「잘 모르겠어요」는 모든 스타일에 보임) */
    public function feed(int $artist, array $input): array
    {
        $shop = $this->assertArtist($artist);
        $regions = $this->regionLabels();
        if (Validator::make($input, ['kind' => ['nullable', Rule::in(['all', 'new', 'cover'])], 'style' => ['nullable', 'string', 'max:30'],
            'region' => ['nullable', Rule::in(array_keys($regions))],
            'page' => ['nullable', 'integer', 'min:1']])->fails()) $this->fail(422, 'INVALID_OPEN_REQUEST', '목록 조건을 확인해주세요.');
        $page = (int) ($input['page'] ?? 1);
        // 지역 필터(R6): 기본은 상점 지역, 다른 시 · 도를 골라 볼 수 있다
        $region = $input['region'] ?? $shop->region;
        $q = $this->artistScope($artist, $region);
        if (($input['kind'] ?? 'all') !== 'all') $q->where('r.kind', $input['kind']);
        if (($style = $input['style'] ?? 'all') !== 'all') $q->where(fn ($w) => $w->where('r.style', $style)->orWhereNull('r.style'));
        $rows = $q->orderByDesc('r.created_at')->orderByDesc('r.id')->offset(($page - 1) * 20)->limit(21)->get(['r.*']);
        $ids = $rows->pluck('id');
        $counts = $this->visibleQuotes()->whereIn('oq.request_id', $ids)->groupBy('oq.request_id')->selectRaw('oq.request_id, count(*) as n')->pluck('n', 'request_id');
        $mine = $this->db()->table('starttoo_open_quotes')->where('artist_id', $artist)->whereIn('request_id', $ids)->get()->keyBy('request_id');
        return ['region' => $region, 'region_label' => $regions[$region] ?? $region,
            'shop_region' => $shop->region, 'regions' => $this->pairs($regions),
            'close_days' => $this->rules()->int('openq.close_days'),
            'styles' => [['id' => 'all', 'label' => '전체 스타일'], ...app(Artworks::class)->options()['styles']],
            'items' => $rows->take(20)->map(fn ($r) => $this->requestView($r, 300) + ['quote_count' => (int) ($counts[$r->id] ?? 0),
                'my_quote' => isset($mine[$r->id]) ? $mine[$r->id]->status : null])->values()->all(),
            'has_more' => $rows->count() > 20, 'page' => $page];
    }

    /** 스튜디오 관리 「오픈견적」 배지: 내 지역 열린 요청 중 아직 견적을 안 보낸 것 */
    public function newCount(int $artist): int
    {
        $shop = $this->activeArtists()->where('au.id', $artist)->first(['ash.region']);
        if (!$shop || !$shop->region) return 0;
        return $this->artistScope($artist, $shop->region)
            ->whereNotExists(fn ($m) => $m->selectRaw('1')->from('starttoo_open_quotes as mq')->whereColumn('mq.request_id', 'r.id')->where('mq.artist_id', $artist))
            ->count();
    }

    /** A-REQ-02 요청 상세 + 내 견적 + 비슷한 작업 고르기(내 작품 최근 24개) */
    public function forArtist(int $artist, int $id): array
    {
        $shop = $this->assertArtist($artist);
        $mine = $this->db()->table('starttoo_open_quotes')->where('request_id', $id)->where('artist_id', $artist)->first();
        // 마감됐어도 내가 견적을 보낸 요청은 볼 수 있다
        $r = $this->artistScope($artist, null, !$mine)->where('r.id', $id)->first(['r.*']);
        if (!$r) $this->fail(404, 'OPEN_REQUEST_NOT_FOUND', '오픈견적을 찾을 수 없어요. 마감됐거나 내려간 요청이에요.');
        $count = $this->visibleQuotes()->where('oq.request_id', $id)->count();
        $works = $this->db()->table('starttoo_artworks as a')->join('starttoo_artwork_images as i', fn ($j) => $j->on('i.artwork_id', '=', 'a.id')->where('i.position', 0))
            ->where('a.user_id', $artist)->orderByDesc('a.created_at')->limit(24)->get(['a.id', 'a.title', 'i.path'])
            ->map(fn ($w) => ['id' => $w->id, 'title' => $w->title, 'image_url' => app(MediaUrls::class)->url($w->path, 300)])->all();
        $defaults = app(Bookings::class)->settings($artist);
        $open = $this->isOpen($r);
        // 고객 닉네임은 고객이 내 견적에 반응(예약 요청 · 문의)한 뒤에만 준다(D5). 반응 전에는 절대 주지 않는다
        $customer = $mine && $mine->status === 'reacted'
            ? $this->db()->table('starttoo_users')->where('id', $r->customer_id)->value('nickname') : null;
        return ['request' => $this->requestView($r) + ['quote_count' => $count, 'customer_nickname' => $customer],
            'my_quote' => $mine ? $this->quoteFields($mine) + ['hidden' => $mine->hidden_at !== null, 'reaction' => $mine->reaction,
                'consultation_id' => $mine->consultation_id ? (int) $mine->consultation_id : null] : null,
            // 고치기 · 거두기 · 다시 보내기는 요청이 열려 있는 동안만(D6)
            'can_send' => $open && (!$mine || $mine->status === 'withdrawn') && $mine?->hidden_at === null,
            'can_edit' => $open && $mine && $mine->status === 'sent' && $mine->hidden_at === null,
            'works' => $works, 'quote_days' => Consultations::QUOTE_DAYS,
            'deposit_methods' => collect(Consultations::DEPOSIT_METHODS)->map(fn ($l, $k) => ['id' => $k, 'label' => $l])->values()->all(),
            'defaults' => ['cancel_terms' => $defaults['cancel_terms'] ?? null, 'deposit_method' => $defaults['deposit_method'] ?? null,
                'deposit_method_note' => $defaults['deposit_method_note'] ?? null]];
    }

    /**
     * 견적 보내기 · 고치기(v2) · 거둔 뒤 다시 보내기. 기존 직접 거래 견적과 같은 필드 · 검증
     * (예약금 받는 방법 · 취소 기준 필수, 예약금 ≤ 총액) + 한마디 · 비슷한 작업 3개. 예산 밖이어도 막지 않는다.
     */
    public function sendQuote(int $artist, int $id, array $input): array
    {
        $shop = $this->assertArtist($artist);
        $v = Validator::make($input, [
            'subject' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1', 'max:10'], 'items.*.label' => ['required', 'string', 'max:30'],
            'items.*.amount' => ['required', 'integer', 'min:0', 'max:100000000'],
            'deposit' => ['required', 'integer', 'min:0'], 'duration' => ['nullable', 'string', 'max:40'],
            'valid_days' => ['required', Rule::in(Consultations::QUOTE_DAYS)],
            'cancel_terms' => ['required', 'string', 'max:500'],
            'deposit_method' => ['required', Rule::in(array_keys(Consultations::DEPOSIT_METHODS))], 'deposit_method_note' => ['nullable', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:500'],
            'artwork_ids' => ['sometimes', 'array', 'max:3'], 'artwork_ids.*' => ['uuid', 'distinct'],
            // 고치기(v2~): 고친 화면이 본 버전. 보낸 견적을 이 값 없이(새로 보내기로) 덮어쓰지 않는다
            'base_version' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($v->fails()) {
            $errors = array_keys($v->errors()->toArray());
            if (in_array('cancel_terms', $errors, true)) $this->fail(422, 'QUOTE_CANCEL_TERMS_REQUIRED', '취소 · 환불 기준을 적어주세요.');
            if (in_array('deposit_method', $errors, true)) $this->fail(422, 'QUOTE_DEPOSIT_METHOD_REQUIRED', '예약금 받는 방법을 골라주세요.');
            $this->fail(422, 'INVALID_QUOTE', '견적 내용을 확인해주세요.');
        }
        $in = $v->validated();
        if (trim($in['cancel_terms']) === '') $this->fail(422, 'QUOTE_CANCEL_TERMS_REQUIRED', '취소 · 환불 기준을 적어주세요.');
        if ($in['deposit_method'] === 'other' && trim((string) ($in['deposit_method_note'] ?? '')) === '') $this->fail(422, 'QUOTE_DEPOSIT_METHOD_REQUIRED', '예약금 받는 방법을 적어주세요.');
        $items = array_map(fn ($i) => ['label' => trim($i['label']), 'amount' => (int) $i['amount']], $in['items']);
        $total = array_sum(array_column($items, 'amount'));
        if ($total < 1 || $total > 100000000) $this->fail(422, 'INVALID_QUOTE', '총액을 확인해주세요.');
        if ((int) $in['deposit'] > $total) $this->fail(422, 'INVALID_QUOTE', '예약금은 총액보다 클 수 없어요.');
        $works = array_values($in['artwork_ids'] ?? []);
        if ($works && $this->db()->table('starttoo_artworks')->where('user_id', $artist)->whereIn('id', $works)->count() !== count($works)) {
            $this->fail(422, 'INVALID_QUOTE', '비슷한 작업은 내 작품에서 골라주세요.');
        }
        $this->db()->transaction(function () use ($artist, $id, $shop, $in, $items, $total, $works) {
            $r = $this->artistScope($artist, null)->where('r.id', $id)->lockForUpdate()->first(['r.*']);
            if (!$r) $this->fail(409, 'OPEN_REQUEST_CLOSED', '마감됐거나 볼 수 없는 오픈견적이에요.');
            $mine = $this->db()->table('starttoo_open_quotes')->where('request_id', $id)->where('artist_id', $artist)->lockForUpdate()->first();
            if ($mine && $mine->status === 'reacted') $this->fail(409, 'OPEN_QUOTE_LOCKED', '고객이 반응한 견적은 고칠 수 없어요. 채팅에서 조율해 주세요.');
            if ($mine && $mine->hidden_at !== null) $this->fail(409, 'OPEN_QUOTE_HIDDEN', '운영 정책에 따라 숨김 처리된 견적이에요.');
            // 허용 전이: 없음 → sent(v1) · withdrawn → sent(다시 보내기) · sent → sent(고치기, 본 버전이 맞을 때만)
            if ($mine && $mine->status === 'sent' && (int) ($in['base_version'] ?? 0) !== (int) $mine->version) {
                $this->fail(409, 'OPEN_QUOTE_STALE', '이미 보낸 견적이 있어요. 보낸 견적을 다시 불러올게요.');
            }
            $now = now();
            $fields = [
                'subject' => trim((string) ($in['subject'] ?? '')) ?: mb_substr(($this->partLabels()[$r->body_part] ?? '').' '.$r->size.' '.(self::KINDS[$r->kind] ?? ''), 0, 100),
                'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'total' => $total, 'deposit' => (int) $in['deposit'],
                'duration' => trim((string) ($in['duration'] ?? '')) ?: null, 'cancel_terms' => trim($in['cancel_terms']),
                'deposit_method' => $in['deposit_method'], 'deposit_method_note' => $in['deposit_method'] === 'other' ? trim((string) $in['deposit_method_note']) : null,
                'valid_days' => (int) $in['valid_days'], 'valid_until' => $now->copy()->addDays((int) $in['valid_days'])->endOfDay(),
                'message' => trim((string) ($in['message'] ?? '')) ?: null, 'artwork_ids' => json_encode($works),
                'status' => 'sent', 'sent_at' => $now, 'updated_at' => $now,
            ];
            if ($mine) {
                $this->db()->table('starttoo_open_quotes')->where('id', $mine->id)->update($fields + ['version' => (int) $mine->version + 1]);
            } else {
                $this->db()->table('starttoo_open_quotes')->insert($fields + ['request_id' => $id, 'artist_id' => $artist, 'customer_id' => $r->customer_id,
                    'version' => 1, 'created_at' => $now]);
            }
            app(Bookings::class)->rememberQuoteDefaults($artist, ['cancel_terms' => $fields['cancel_terms'], 'deposit_method' => $fields['deposit_method'],
                'deposit_method_note' => $fields['deposit_method_note']]);
            // 새로 보낼 때만 고객에게 알린다(고친 v2는 화면에서 바뀐다)
            if (!$mine || $mine->status === 'withdrawn') $this->noticeCustomer($r, 'new_quote');
        }, 3);
        return $this->forArtist($artist, $id);
    }

    /** 견적 거두기(고객이 반응하기 전까지). 열려 있으면 다시 보낼 수 있다. */
    public function withdraw(int $artist, int $id): array
    {
        $this->assertArtist($artist);
        $this->db()->transaction(function () use ($artist, $id) {
            // 잠금 순서: 요청 → 견적(react · sendQuote 와 같다)
            $r = $this->db()->table('starttoo_open_requests')->where('id', $id)->lockForUpdate()->first();
            $mine = $this->db()->table('starttoo_open_quotes')->where('request_id', $id)->where('artist_id', $artist)->lockForUpdate()->first();
            if (!$mine || !$r) $this->fail(404, 'OPEN_QUOTE_NOT_FOUND', '보낸 견적이 없어요.');
            if ($mine->status === 'reacted') $this->fail(409, 'OPEN_QUOTE_LOCKED', '고객이 반응한 견적은 거둘 수 없어요.');
            if (!$this->isOpen($r)) $this->fail(409, 'OPEN_REQUEST_CLOSED', '마감된 오픈견적의 견적은 거둘 수 없어요.');
            $this->db()->table('starttoo_open_quotes')->where('id', $mine->id)->update(['status' => 'withdrawn', 'updated_at' => now()]);
        }, 3);
        return $this->forArtist($artist, $id);
    }

    /**
     * A-REQ-03 작가 홈 피드 카드 1장(작가 계정에만). 내 지역 열린 요청 중 내가 견적을 안 보냈고 「그만 보기」하지 않았으며
     * 오늘 아직 카드로 안 본 것 → 견적 0건 먼저, 그다음 최신 순. 보낼 요청이 없으면 null. 알림 설정과 관계없다.
     */
    public function homeCard(int $artist): array
    {
        $shop = $this->activeArtists()->where('au.id', $artist)->first(['ash.region']);
        $every = $this->rules()->int('openq.home_every');
        if (!$shop || !$shop->region) return ['card' => null, 'every' => $every];
        $quoteCount = '(select count(*) from starttoo_open_quotes cq where cq.request_id = r.id and cq.status in (\'sent\', \'reacted\') and cq.hidden_at is null)';
        $q = $this->artistScope($artist, $shop->region)
            ->whereNotExists(fn ($m) => $m->selectRaw('1')->from('starttoo_open_quotes as mq')->whereColumn('mq.request_id', 'r.id')->where('mq.artist_id', $artist))
            ->whereNotExists(fn ($v) => $v->selectRaw('1')->from('starttoo_open_request_views as v')->whereColumn('v.request_id', 'r.id')->where('v.artist_id', $artist)
                ->where(fn ($w) => $w->whereNotNull('v.hidden_at')->orWhere('v.card_on', today()->toDateString())));
        $r = $q->orderByRaw("$quoteCount = 0 desc")->orderByDesc('r.created_at')->first(['r.*']);
        if (!$r) return ['card' => null, 'every' => $every];
        $this->db()->table('starttoo_open_request_views')->upsert([['artist_id' => $artist, 'request_id' => $r->id, 'card_on' => today()->toDateString()]],
            ['artist_id', 'request_id'], ['card_on']);
        $more = $this->artistScope($artist, $shop->region)->count();
        return ['card' => $this->requestView($r, 900) + ['quote_count' => $this->visibleQuotes()->where('oq.request_id', $r->id)->count(), 'region_total' => $more],
            'every' => $every, 'region_label' => $this->regionLabels()[$shop->region] ?? $shop->region];
    }

    /** 홈 카드 「그만 보기」 · 되돌리기 */
    public function hideCard(int $artist, int $id, bool $hide): array
    {
        $this->assertArtist($artist);
        $this->db()->table('starttoo_open_request_views')->upsert([['artist_id' => $artist, 'request_id' => $id, 'hidden_at' => $hide ? now() : null]],
            ['artist_id', 'request_id'], ['hidden_at']);
        return ['hidden' => $hide];
    }

    // ── 신고 대상 확인(Reports::submit) ──────────

    /** open_request: 볼 수 있는 작가만(다른 시 · 도 요청도 볼 수 있으니 지역 제한 없음) · 대상 = 요청 고객 / open_quote: 그 요청의 고객만 · 대상 = 견적 작가 */
    public function reportSubject(int $viewer, string $type, int $id): int
    {
        if ($type === 'open_request') {
            $this->assertArtist($viewer);
            $r = $this->artistScope($viewer, null, false)->where('r.id', $id)->first(['r.customer_id']);
            if (!$r) $this->fail(404, 'OPEN_REQUEST_NOT_FOUND', '오픈견적을 찾을 수 없어요.');
            return (int) $r->customer_id;
        }
        $o = $this->db()->table('starttoo_open_quotes')->where('id', $id)->where('customer_id', $viewer)->first(['artist_id']);
        if (!$o) $this->fail(404, 'OPEN_QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
        return (int) $o->artist_id;
    }

    // ── 배치(매시) ───────────────────────────────

    /** 마감 1일 전 알림 · 자동 마감 · 마감 N일 뒤 사진 삭제 */
    public function sweep(): array
    {
        $reminded = 0; $closed = 0; $purged = 0;
        $rows = $this->db()->table('starttoo_open_requests')->where('status', 'open')->where(fn ($w) => $w->whereNull('hidden_at')->orWhere('hide_auto', true))->whereNull('remind_sent_at')
            ->where('closes_at', '>', now())->where('closes_at', '<=', now()->addDay())->get();
        foreach ($rows as $r) {
            $n = $this->db()->table('starttoo_open_requests')->where('id', $r->id)->whereNull('remind_sent_at')->update(['remind_sent_at' => now()]);
            if ($n) { $this->noticeCustomer($r, 'closing'); $reminded++; }
        }
        foreach ($this->db()->table('starttoo_open_requests')->where('status', 'open')->where('closes_at', '<=', now())->get() as $r) {
            $n = $this->db()->table('starttoo_open_requests')->where('id', $r->id)->where('status', 'open')->where('closes_at', '<=', now())
                ->update(['status' => 'closed', 'close_reason' => 'auto', 'closed_at' => now(), 'updated_at' => now()]);
            if ($n) { if (!$this->operatorHidden($r)) $this->noticeCustomer($r, 'closed'); $closed++; }
        }
        $keep = $this->rules()->int('openq.photo_keep_days');
        foreach ($this->db()->table('starttoo_open_requests')->where('status', 'closed')->whereNull('text_purged_at')
            ->where('closed_at', '<=', now()->subDays($keep))->limit(200)->get() as $r) {
            $this->deletePhotos($r, true);
            $purged++;
        }
        $autoHidden = $this->autoHideLateUrgent();
        return compact('reminded', 'closed', 'purged', 'autoHidden');
    }

    // ── 미성년자 · 사진 · 개인정보 신고(목표 24시간) ────────

    /** 오픈견적 요청 신고 중 24시간 안에 판단해야 하는 사유: child = 미성년자 · sexual = 신체가 드러난 사진 · privacy = 얼굴 · 연락처 등 개인정보 */
    public const URGENT_REPORT_REASONS = ['child', 'sexual', 'privacy'];
    public const URGENT_REPORT_HOURS = 24;

    /** 미처리 긴급 신고: 요청 번호 → 가장 오래된 접수 시각 */
    public function urgentReports(): array
    {
        return $this->db()->table('starttoo_reports')->where('target_type', 'open_request')->where('status', 'pending')
            ->whereIn('reason', self::URGENT_REPORT_REASONS)->groupBy('target_id')
            ->selectRaw('target_id, min(created_at) as first_at')->pluck('first_at', 'target_id')->all();
    }

    /** 대시보드 「오늘 처리할 일」: 미처리 긴급 신고 요청 수 · 24시간 넘은 수 */
    public function urgentReportCounts(): array
    {
        $rows = $this->urgentReports();
        $cut = now()->subHours(self::URGENT_REPORT_HOURS);
        return ['open' => count($rows), 'late' => count(array_filter($rows, fn ($at) => Carbon::parse($at)->lte($cut)))];
    }

    /**
     * 긴급 신고가 24시간 안에 처리되지 않으면 요청을 자동 숨김(결정 S2 보완). 작가 피드 · 홈 카드 · 새 견적만 막고
     * 고객이 이미 받은 견적의 예약 · 문의는 그대로 둔다(operatorHidden). 알림은 보내지 않는다. 감사 로그를 남긴다.
     */
    private function autoHideLateUrgent(): int
    {
        $cut = now()->subHours(self::URGENT_REPORT_HOURS);
        $ids = array_keys(array_filter($this->urgentReports(), fn ($at) => Carbon::parse($at)->lte($cut)));
        if (!$ids) return 0;
        $ids = $this->db()->table('starttoo_open_requests')->whereIn('id', array_map('intval', $ids))->whereNull('hidden_at')->pluck('id')->all();
        $system = (object) ['id' => null, 'name' => '시스템(자동)'];
        $n = 0;
        foreach ($ids as $id) {
            $done = $this->db()->table('starttoo_open_requests')->where('id', $id)->whereNull('hidden_at')
                ->update(['hidden_at' => now(), 'hidden_reason' => '신고 접수 후 24시간 미처리 자동 숨김', 'hide_auto' => true, 'updated_at' => now()]);
            if (!$done) continue;
            app(AdminAudit::class)->record($system, '콘텐츠', '오픈견적 자동 숨김 · 아동 · 청소년 안전 · 사진 · 개인정보 신고 24시간 미처리', "OQ-{$id}", '-');
            $n++;
        }
        return $n;
    }

    /** 사진 삭제. 채팅방에 붙은 요청서(반응한 견적이 있는 요청)의 사진 파일은 대화 기록이라 남긴다. */
    /**
     * 사진 삭제.
     * - 자동(보관 기간 끝, $expire): 사진 + 요청 원문(메모 · 예산 · 부위 · 지역 · 스타일 · 크기 · 시기)까지 지운다(D4).
     *   채팅방에 붙은 요청서 사본(메시지 · 상담 요청서)은 그대로 둔다(사진 파일도 채팅이 쓰면 남긴다). 신고 · 조치 기록은 그대로.
     * - 운영 조치(!$expire): 사진만 지우되 채팅방에 붙은 사본의 사진도 함께 지운다(P3).
     */
    public function deletePhotos(object $r, bool $expire = false): void
    {
        $paths = [...(json_decode($r->ref_images ?? '[]', true) ?: []), ...(json_decode($r->body_images ?? '[]', true) ?: [])];
        $rooms = $this->db()->table('starttoo_open_quotes')->where('request_id', $r->id)->where('status', 'reacted')->whereNotNull('consultation_id')
            ->pluck('consultation_id')->map(fn ($v) => (int) $v)->all();
        if (!$expire && $rooms) {
            // 채팅방에 붙은 요청서 메시지의 사진 목록도 비운다
            foreach ($this->db()->table('starttoo_messages')->whereIn('consultation_id', $rooms)->where('kind', 'request')->get(['id', 'payload']) as $m) {
                $p = json_decode($m->payload ?? '{}', true) ?: [];
                if ((int) ($p['open_request_id'] ?? 0) !== (int) $r->id) continue;
                $p['images'] = [];
                $p['images_removed'] = true;
                $this->db()->table('starttoo_messages')->where('id', $m->id)->update(['payload' => json_encode($p, JSON_UNESCAPED_UNICODE)]);
            }
        }
        if ($paths && ($expire ? !$rooms : true)) {
            try {
                Storage::disk('starttoo')->delete($paths);
                app(ArtworkUploads::class)->forget($paths);
            } catch (\Throwable $e) { report($e); return; }
        }
        $set = ['ref_images' => json_encode([]), 'body_images' => json_encode([]), 'photos_deleted_at' => $r->photos_deleted_at ?? now(), 'updated_at' => now()];
        if ($expire) {
            $set += ['memo' => null, 'budget_min' => null, 'budget_max' => null, 'style' => null, 'body_part' => '', 'region' => '', 'size' => '', 'timing' => '',
                'text_purged_at' => now()];
        }
        $this->db()->table('starttoo_open_requests')->where('id', $r->id)->update($set);
    }

    // ── 운영(M-OQ-01) ────────────────────────────

    /** 운영 조치. action: cover_ok · cover_reject(숨김) · hide · unhide · close · photos · quote_hide · quote_unhide */
    public function moderate(int $id, string $action, string $reason, ?int $quoteId = null): void
    {
        $this->db()->transaction(function () use ($id, $action, $reason, $quoteId) {
            $r = $this->db()->table('starttoo_open_requests')->where('id', $id)->lockForUpdate()->first();
            if (!$r) throw new \InvalidArgumentException('오픈견적을 찾을 수 없어요.');
            $now = now();
            $set = fn (array $v) => $this->db()->table('starttoo_open_requests')->where('id', $id)->update($v + ['updated_at' => $now]);
            switch ($action) {
                case 'cover_ok':
                    $set(['cover_verdict' => 'ok']);
                    break;
                case 'cover_reject':
                case 'hide':
                    $set(['hidden_at' => $now, 'hidden_reason' => $reason, 'hide_auto' => false] + ($action === 'cover_reject' ? ['cover_verdict' => 'reject'] : []));
                    $this->noticeCustomer($r, 'admin_hide');
                    // 견적만 보내고 아직 반응을 못 받은 작가에게만(반응한 견적은 이미 채팅방으로 이어져 그대로 간다)
                    foreach ($this->db()->table('starttoo_open_quotes')->where('request_id', $id)->where('status', 'sent')->pluck('artist_id') as $artist) {
                        $this->noticeArtist((int) $artist, $id, 'request_hidden');
                    }
                    break;
                case 'unhide':
                    $set(['hidden_at' => null, 'hidden_reason' => null, 'hide_auto' => false]);
                    break;
                case 'dismiss':
                    // 신고 「문제없음」 판정: 24시간 미처리로 자동 숨김된 요청이면 되돌린다(운영이 직접 숨긴 건 그대로)
                    if ($r->hide_auto) $set(['hidden_at' => null, 'hidden_reason' => null, 'hide_auto' => false]);
                    break;
                case 'close':
                    $set(['status' => 'closed', 'close_reason' => 'admin', 'closed_at' => $r->closed_at ?? $now]);
                    $this->noticeCustomer($r, 'admin_close');
                    break;
                case 'photos':
                    $this->deletePhotos($r);
                    $this->noticeCustomer($r, 'admin_photo');
                    break;
                case 'quote_hide':
                case 'quote_unhide':
                    $o = $this->db()->table('starttoo_open_quotes')->where('id', $quoteId)->where('request_id', $id)->first();
                    if (!$o) throw new \InvalidArgumentException('견적을 찾을 수 없어요.');
                    $hide = $action === 'quote_hide';
                    $this->db()->table('starttoo_open_quotes')->where('id', $o->id)->update(['hidden_at' => $hide ? $now : null, 'hidden_reason' => $hide ? $reason : null, 'updated_at' => $now]);
                    if ($hide) {
                        $this->noticeArtist((int) $o->artist_id, $id, 'quote_hidden');
                        $this->noticeCustomer($r, 'quote_hidden');
                    }
                    break;
                default:
                    throw new \InvalidArgumentException('조치를 골라주세요.');
            }
        }, 3);
    }

    /**
     * 고객이 쓰는 글 칸(지금은 메모 하나, 칸이 늘면 여기에 함께 넘긴다)에 전화번호 · 메신저 아이디 · 이메일이 있으면 422.
     * 모두에게 보이는 글이라 결제 설정 · 채팅 감지(결제 끈 동안 꺼짐)와 관계없이 항상 막는다(2026-12-15 결정).
     */
    private function assertNoContact(array $fields): void
    {
        $guard = app(ChatContactGuard::class);
        foreach ($fields as $field => $text) {
            $kinds = $guard->publicContactKinds($text);
            if (!$kinds) continue;
            $what = implode(' · ', array_map(fn ($k) => ChatContactGuard::PUBLIC_BLOCK_KINDS[$k], $kinds));
            $this->fail(422, 'OPEN_REQUEST_CONTACT_BLOCKED', "연락처({$what})는 적을 수 없어요. 해당 내용을 지우고 다시 올려주세요.", ['field' => $field, 'kinds' => $kinds]);
        }
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
