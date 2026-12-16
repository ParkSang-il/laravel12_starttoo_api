<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 결제를 끈 직접 거래 예약의 확인 · 분쟁 건(2026-12-15, 표 starttoo_booking_cases). 기간은 모두 규칙 값(RuleValues).
 * - done_claim 「시술 받았어요」: 시술 시각이 지난 확정 예약에서 고객이 요청 → 작가가 「시술 완료」(완료) 또는 「분쟁 접수」(운영 큐).
 *   direct.done_claim_days(기본 7일) 무응답이어도 분쟁으로 운영 큐에 올라간다 → 운영 완료 처리 · 기각.
 * - noshow 고객 노쇼(작가 신고, 증빙 사진 필수): 시술 시각 30분 뒤 ~ 시술일 + 7일 안에 신고 → 고객 소명 direct.noshow_appeal_days(기본 3일).
 *   소명하면 운영 판정(인정 · 기각), 기한 안 소명이 없으면 인정. 인정만 서비스 제40조 제2항 집계(예약은 no_show), 운영이 인정을 되돌릴 수 있다.
 * - 제한(표 starttoo_booking_restrictions, kind booking = 고객 노쇼 예약 제한 · exposure = 작가 취소 노출 제한): 자동 적용 없음.
 *   status: planned(적용 예정, 대상에게 사유 · 소명 기한 sanction.appeal_days 알림) → 기한 뒤 운영이 소명(1:1 문의)을 보고
 *   active(확정) 또는 withdrawn(철회). active 는 운영이 사유를 적어 lifted(해제). 새 예정이 들어오면 이전 예정은 replaced.
 *   노쇼 인정이 운영 취소로 기준 미만이 되면 해제 후보(liftCandidates)로 표시만 한다.
 * - 노출 제한 확정은 회원 운영 숨김(moderation_hidden)을 건다. 그 숨김을 이 제한이 걸었는지 set_hidden 에 남기고,
 *   겹친 노출 제한은 숨김을 넘겨받아 마지막 건을 해제할 때만 숨김이 풀린다(이미 다른 이유로 숨겨져 있었으면 풀지 않는다).
 *   확정 · 해제는 제한 행 → 회원 행 순서로 잠근다.
 * - deposit 예약금 미반환: 결제를 켰을 때만(STARTTOO_PAYMENTS_ENABLED). 운영 큐 → 작가에게 반환 요청 → 반환 확인 종결 · 미반환 제재.
 *   결제를 끈 지금은 일반 신고 「예약금을 돌려주지 않아요」(그 작가와 예약한 고객만)로 받고 회사는 금전 판정을 하지 않는다.
 * - 결제 예약(Reservations) 경로에는 아직 노쇼 예약 제한 403이 없다: 결제 재개 전에 넣는다(Reservations::prepare TODO).
 */
class BookingCases
{
    public const KIND_LABEL = ['done_claim' => '시술 받았어요', 'noshow' => '고객 노쇼 신고', 'deposit' => '예약금 미반환'];
    public const STATUS_LABEL = [
        'waiting' => '작가 응답 대기', 'escalated' => '분쟁 접수', 'completed' => '완료 처리', 'appeal' => '고객 소명 대기', 'review' => '운영 판정',
        'accepted' => '노쇼 인정', 'pending' => '운영 확인', 'requested' => '작가에게 반환 요청', 'returned' => '반환 확인', 'unreturned' => '미반환 · 제재',
        'rejected' => '기각',
    ];
    public const OPEN = ['waiting', 'escalated', 'appeal', 'review', 'pending', 'requested'];
    public const APPEAL_REASONS = ['제시간에 갔는데 작가를 만나지 못했어요', '작가와 일정 변경을 합의했어요', '사고 · 질병 등 피할 수 없는 사정이 있었어요', '기타'];

    private function db() { return app(ProjectDatabase::class)->database(); }
    private function bookings(): Bookings { return app(Bookings::class); }
    private ?array $days = null;

    /** 앱 안내 문구에 쓰는 기간(목록에서 예약마다 다시 읽지 않게 한 번만) */
    private function caseDays(): array
    {
        return $this->days ??= ['done_claim_days' => app(RuleValues::class)->int('direct.done_claim_days'),
            'noshow_appeal_days' => app(RuleValues::class)->int('direct.noshow_appeal_days')];
    }

    /** 여러 예약의 확인 건을 한 번에(예약 id → 건 목록) */
    public function casesFor(array $bookingIds): \Illuminate\Support\Collection
    {
        if (!$bookingIds) return collect();
        return $this->db()->table('starttoo_booking_cases')->whereIn('booking_id', array_values(array_unique($bookingIds)))
            ->orderBy('id')->get()->groupBy('booking_id');
    }

    /** 예약 상세에 붙는 확인 건과 지금 할 수 있는 것 */
    public function forBooking(object $b, bool $asArtist, ?\Illuminate\Support\Collection $preloaded = null): array
    {
        // 목록은 casesFor()로 한 번에 읽어 넘긴다(예약마다 조회하지 않게)
        $cases = $preloaded ?? $this->db()->table('starttoo_booking_cases')->where('booking_id', $b->id)->orderBy('id')->get();
        // 결제를 끈 동안 회사는 금전(예약금) 판정을 하지 않는다(R2): 예약금 건은 보이지 않는다
        if (!$this->depositEnabled()) $cases = $cases->reject(fn ($c) => $c->kind === 'deposit')->values();
        $open = fn (string $kind) => $cases->first(fn ($c) => $c->kind === $kind && in_array($c->status, self::OPEN, true));
        $any = fn (string $kind) => $cases->contains(fn ($c) => $c->kind === $kind);
        $held = in_array($b->status, Bookings::HOLDING, true);
        $at = Carbon::parse($b->starts_at);
        $past = $at->isPast();
        $noshow = $open('noshow');
        $claim = $open('done_claim');
        // 12-16: 운영 판정 대기(분쟁 접수 · 노쇼 운영 판정)면 작가 · 고객 모두 상태를 바꾸는 동작을 막는다
        $review = $cases->contains(fn ($c) => in_array($c->status, self::OPERATOR_REVIEW[$c->kind] ?? [], true));
        [$noshowFrom, $noshowUntil] = $this->noShowWindow($b);
        return [
            'cases' => $cases->map(fn ($c) => $this->view($c))->values()->all(),
            'operator_review' => $review,
            // 작가의 확정 후 취소: 노쇼 신고 · 「시술 받았어요」 확인이 진행 중이면 막는다(Bookings::artistCancel 도 같은 기준)
            'can_artist_cancel' => $asArtist && $held && !$noshow && !$claim,
            'can_done_claim' => !$asArtist && $held && $past && !$claim && !$noshow,
            // 「시술 받았어요」에 작가 응답(R4): 완료 맞아요 = 기존 「시술 완료」, 분쟁 접수 = 운영 큐
            'can_done_dispute' => $asArtist && $held && $claim !== null && $claim->status === 'waiting',
            // 노쇼 신고(R3): 시술 시각 30분 뒤부터 시술일 + 7일(그날 끝)까지, 증빙 사진 1장 이상
            'can_noshow_report' => $asArtist && $held && !$review && !$any('noshow') && now()->between($noshowFrom, $noshowUntil),
            'noshow_report_from' => $noshowFrom->toIso8601String(), 'noshow_report_until' => $noshowUntil->toIso8601String(),
            // 「확인 필요」 탭: 노쇼 신고 기한까지 지난 확정 예약은 「기한 지남」으로 따로 보인다(시술 완료만 남음)
            'check_overdue' => $held && now()->gt($noshowUntil),
            // 앱 안내 문구의 기간(고정 「3일」 · 「7일」 대신 규칙 값)
            ...$this->caseDays(),
            'can_noshow_appeal' => !$asArtist && $noshow && $noshow->status === 'appeal' && Carbon::parse($noshow->due_at)->isFuture(),
            // 예약금 미반환 신고는 결제가 켜진 때만(R2, 지금은 일반 신고 「예약금을 돌려주지 않아요」로)
            'can_deposit_report' => $this->depositEnabled() && !$asArtist && (int) $b->deposit > 0 && $b->status === 'cancelled'
                && in_array($b->cancelled_by, ['artist', 'operator'], true) && !$open('deposit'),
        ];
    }

    /** 운영 판정 대기 상태(종류별): 이 상태의 건이 있으면 판정 전까지 예약 상태를 바꾸지 않는다 */
    public const OPERATOR_REVIEW = ['done_claim' => ['escalated'], 'noshow' => ['review']];

    public const REVIEW_MESSAGE = '운영이 확인하고 있어요. 판정이 나오면 알려 드려요.';

    /** 운영 판정 대기 건이 있는지. 상태를 바꾸는 처리에서 예약 행을 잠근 뒤 부르고, 건 줄도 잠가 판정과 겹치지 않게 한다 */
    public function underOperatorReview(int $bookingId): bool
    {
        return $this->db()->table('starttoo_booking_cases')->where('booking_id', $bookingId)->lockForUpdate()->get(['kind', 'status'])
            ->contains(fn ($c) => in_array($c->status, self::OPERATOR_REVIEW[$c->kind] ?? [], true));
    }

    /** 이 예약에 진행 중인 확인 건이 있는지(작가 확정 후 취소 막기) */
    public function hasOpen(int $bookingId, array $kinds): bool
    {
        return $this->db()->table('starttoo_booking_cases')->where('booking_id', $bookingId)->whereIn('kind', $kinds)
            ->whereIn('status', self::OPEN)->exists();
    }

    /** 결제를 켠 때만 예약금 미반환 신고 · 판정을 쓴다 */
    public function depositEnabled(): bool
    {
        return (bool) config('starttoo.payments_enabled', false);
    }

    /** 노쇼 신고 가능 기간: 시술 시각 + 30분 ~ 시술일 + 7일 23:59 */
    private function noShowWindow(object $b): array
    {
        $at = Carbon::parse($b->starts_at);
        return [$at->copy()->addMinutes(30), $at->copy()->startOfDay()->addDays(7)->endOfDay()];
    }

    public function view(object $c): array
    {
        $evidence = json_decode($c->evidence ?? '[]', true) ?: [];
        return ['id' => (int) $c->id, 'kind' => $c->kind, 'kind_label' => self::KIND_LABEL[$c->kind] ?? $c->kind,
            'status' => $c->status, 'status_label' => self::STATUS_LABEL[$c->status] ?? $c->status, 'note' => $c->note, 'appeal_note' => $c->appeal_note,
            'reply_note' => $c->reply_note ?? null,
            'evidence_urls' => array_map(fn ($p) => app(MediaUrls::class)->url($p, 600), $evidence),
            'appeal_evidence_urls' => array_map(fn ($p) => app(MediaUrls::class)->url($p, 600), json_decode($c->appeal_evidence ?? '[]', true) ?: []),
            'opened_by' => (int) $c->opened_by, 'appealed_at' => $c->appealed_at ? Carbon::parse($c->appealed_at)->toIso8601String() : null,
            'decided_at' => $c->decided_at ? Carbon::parse($c->decided_at)->toIso8601String() : null,
            // 운영 판정 결과인지(작가 「시술 완료」로 닫힌 건은 decided_by 없음) · 작가 분쟁 접수 시각
            'by_operator' => !empty($c->decided_by), 'replied_at' => !empty($c->replied_at) ? Carbon::parse($c->replied_at)->toIso8601String() : null,
            'due_at' => $c->due_at ? Carbon::parse($c->due_at)->toIso8601String() : null, 'decision_memo' => $c->decision_memo,
            'created_at' => Carbon::parse($c->created_at)->toIso8601String()];
    }

    private function booking(int $viewer, int $id, string $who): object
    {
        $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
        if (!$b || ((int) $b->customer_id !== $viewer && (int) $b->artist_id !== $viewer)) $this->fail(404, 'BOOKING_NOT_FOUND', '예약을 찾을 수 없어요.');
        if (($who === 'artist') !== ((int) $b->artist_id === $viewer)) $this->fail(403, 'BOOKING_FORBIDDEN', $who === 'artist' ? '아티스트만 할 수 있어요.' : '예약한 회원만 할 수 있어요.');
        return $b;
    }

    private function open(object $b, string $kind, int $by, string $status, ?string $note, ?Carbon $due): int
    {
        return $this->db()->table('starttoo_booking_cases')->insertGetId([
            'booking_id' => $b->id, 'kind' => $kind, 'status' => $status, 'opened_by' => $by, 'customer_id' => $b->customer_id, 'artist_id' => $b->artist_id,
            'note' => $note, 'due_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function note(?string $v): ?string
    {
        $v = trim((string) $v);
        if (mb_strlen($v) > 1000) $this->fail(422, 'INVALID_BOOKING_CASE', '내용은 1000자까지 적을 수 있어요.');
        return $v === '' ? null : $v;
    }

    /** 「시술 받았어요」(고객) */
    public function doneClaim(int $viewer, int $id, array $input): array
    {
        $this->db()->transaction(function () use ($viewer, $id, $input) {
            $b = $this->booking($viewer, $id, 'customer');
            $f = $this->forBooking($b, false);
            if (!$f['can_done_claim']) $this->fail(409, 'BOOKING_STATE', '시술 시간이 지난 확정 예약에서만 요청할 수 있어요.');
            $days = app(RuleValues::class)->int('direct.done_claim_days');
            $this->open($b, 'done_claim', $viewer, 'waiting', $this->note($input['note'] ?? null), now()->addDays($days));
            $this->bookings()->note($b, $viewer, "고객이 「시술 받았어요」를 눌렀어요. 시술을 마쳤다면 「시술 완료」를 눌러주세요({$days}일 안에 답이 없으면 운영팀이 확인해요).", 'done_claim');
        }, 3);
        return $this->bookings()->detail($viewer, $id);
    }

    /** 고객 노쇼 신고(작가) */
    public function noShow(int $viewer, int $id, array $input): array
    {
        // 증빙 사진 1장 이상(R3): 작품 사진과 같은 업로드(EXIF 제거)로 올린 미디어 id
        $media = $input['evidence_media_ids'] ?? null;
        if (!is_array($media) || count($media) < 1 || count($media) > 5
            || collect($media)->contains(fn ($m) => !is_string($m) || !\Illuminate\Support\Str::isUuid($m))) {
            $this->fail(422, 'NOSHOW_EVIDENCE_REQUIRED', '노쇼를 확인할 수 있는 사진(채팅 캡처 등)을 1장 이상(5장까지) 올려주세요.');
        }
        $this->db()->transaction(function () use ($viewer, $id, $input, $media) {
            $b = $this->booking($viewer, $id, 'artist');
            if ($this->underOperatorReview((int) $b->id)) $this->fail(409, 'BOOKING_CASE_REVIEW', self::REVIEW_MESSAGE);
            if (!$this->forBooking($b, true)['can_noshow_report']) {
                $this->fail(409, 'BOOKING_STATE', '노쇼 신고는 시술 시각 30분 뒤부터 시술일로부터 7일까지 할 수 있어요.');
            }
            $paths = array_values(app(ArtworkUploads::class)->claim($viewer, array_values(array_unique($media))));
            $days = app(RuleValues::class)->int('direct.noshow_appeal_days');
            $caseId = $this->open($b, 'noshow', $viewer, 'appeal', $this->note($input['note'] ?? null), now()->addDays($days));
            $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->update(['evidence' => json_encode($paths)]);
            $this->bookings()->note($b, $viewer, "작가가 노쇼로 신고했어요. {$days}일 안에 예약 상세에서 소명할 수 있어요. 소명하지 않으면 노쇼로 처리돼요.", 'noshow_reported');
        }, 3);
        return $this->bookings()->detail($viewer, $id);
    }

    /**
     * 「시술 받았어요」에 작가가 「분쟁 접수」(R4 수정): 사유 필수 · 증빙 선택(최대 5장) → 분쟁(escalated) 운영 큐, 판정 기한 없음.
     * 작가 응답은 「완료 맞아요」(기존 complete) · 「분쟁 접수」 두 가지뿐. 7일 무응답도 분쟁(sweep).
     */
    public function doneDispute(int $viewer, int $id, array $input): array
    {
        $text = $this->note($input['note'] ?? null);
        if ($text === null || mb_strlen($text) < 5) $this->fail(422, 'INVALID_BOOKING_CASE', '분쟁 사유를 5자 이상 적어주세요.');
        $media = $input['evidence_media_ids'] ?? [];
        if (!is_array($media) || count($media) > 5 || collect($media)->contains(fn ($m) => !is_string($m) || !\Illuminate\Support\Str::isUuid($m))) {
            $this->fail(422, 'INVALID_BOOKING_CASE', '증빙 사진은 5장까지 올릴 수 있어요.');
        }
        $this->db()->transaction(function () use ($viewer, $id, $text, $media) {
            $b = $this->booking($viewer, $id, 'artist');
            $c = $this->db()->table('starttoo_booking_cases')->where('booking_id', $id)->where('kind', 'done_claim')->where('status', 'waiting')->lockForUpdate()->first();
            if (!$c) $this->fail(409, 'BOOKING_STATE', '답할 수 있는 「시술 받았어요」 요청이 없어요.');
            $paths = $media ? array_values(app(ArtworkUploads::class)->claim($viewer, array_values(array_unique($media)))) : [];
            $this->db()->table('starttoo_booking_cases')->where('id', $c->id)->update(['status' => 'escalated', 'reply_note' => $text,
                'evidence' => json_encode($paths), 'replied_at' => now(), 'updated_at' => now()]);
            $this->bookings()->note($b, $viewer, '작가가 「시술 받았어요」에 분쟁을 접수했어요. 운영팀이 확인하고 결과를 알려드려요.', 'done_disputed');
        }, 3);
        return $this->bookings()->detail($viewer, $id);
    }

    /** 노쇼 소명(고객) → 운영 판정 */
    public function appeal(int $viewer, int $id, array $input): array
    {
        $text = $this->note($input['note'] ?? null);
        if ($text === null || mb_strlen($text) < 5) $this->fail(422, 'INVALID_BOOKING_CASE', '소명 내용을 5자 이상 적어주세요.');
        // 소명 사유(디자인 4-07) · 증빙(선택, 최대 5장)
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason !== '') {
            if (!in_array($reason, self::APPEAL_REASONS, true)) $this->fail(422, 'INVALID_BOOKING_CASE', '소명 사유를 골라주세요.');
            $text = "[{$reason}] {$text}";
        }
        $media = $input['evidence_media_ids'] ?? [];
        if (!is_array($media) || count($media) > 5 || collect($media)->contains(fn ($m) => !is_string($m) || !\Illuminate\Support\Str::isUuid($m))) {
            $this->fail(422, 'INVALID_BOOKING_CASE', '증빙 사진은 5장까지 올릴 수 있어요.');
        }
        $this->db()->transaction(function () use ($viewer, $id, $text, $media) {
            $b = $this->booking($viewer, $id, 'customer');
            $c = $this->db()->table('starttoo_booking_cases')->where('booking_id', $id)->where('kind', 'noshow')->where('status', 'appeal')->lockForUpdate()->first();
            if (!$c || Carbon::parse($c->due_at)->isPast()) $this->fail(409, 'BOOKING_STATE', '소명할 수 있는 기간이 아니에요.');
            $paths = $media ? array_values(app(ArtworkUploads::class)->claim($viewer, array_values(array_unique($media)))) : [];
            $this->db()->table('starttoo_booking_cases')->where('id', $c->id)->update(['status' => 'review', 'appeal_note' => $text,
                'appeal_evidence' => json_encode($paths), 'appealed_at' => now(), 'updated_at' => now()]);
            $this->bookings()->note($b, $viewer, '고객이 노쇼 신고에 소명했어요. 운영팀이 확인해 결과를 알려드려요.', 'noshow_appeal');
        }, 3);
        return $this->bookings()->detail($viewer, $id);
    }

    /** 예약금 미반환 신고(고객) → 운영 큐 */
    public function depositReport(int $viewer, int $id, array $input): array
    {
        // 결제를 끈 동안은 쓰지 않는다(R2): 금전 분쟁은 일반 신고 「예약금을 돌려주지 않아요」 → 운영은 작가 제재만
        if (!$this->depositEnabled()) $this->fail(404, 'NOT_AVAILABLE', '예약금 문제는 작가 신고(예약금을 돌려주지 않아요)로 알려주세요.');
        $this->db()->transaction(function () use ($viewer, $id, $input) {
            $b = $this->booking($viewer, $id, 'customer');
            if (!$this->forBooking($b, false)['can_deposit_report']) $this->fail(409, 'BOOKING_STATE', '취소된 예약의 예약금만 신고할 수 있어요.');
            $this->open($b, 'deposit', $viewer, 'pending', $this->note($input['note'] ?? null), null);
            $this->bookings()->note($b, $viewer, '고객이 예약금을 돌려받지 못했다고 알렸어요. 운영팀이 확인해요.', 'deposit_report');
        }, 3);
        return $this->bookings()->detail($viewer, $id);
    }

    /** 매시: 「시술 받았어요」 무응답 → 운영 큐, 노쇼 소명 기한이 지나면 인정 */
    public function sweep(): array
    {
        $escalated = $this->db()->table('starttoo_booking_cases')->where('kind', 'done_claim')->where('status', 'waiting')->where('due_at', '<=', now())
            ->update(['status' => 'escalated', 'updated_at' => now()]);
        $accepted = 0;
        foreach ($this->db()->table('starttoo_booking_cases')->where('kind', 'noshow')->where('status', 'appeal')->where('due_at', '<=', now())->pluck('id') as $id) {
            $this->db()->transaction(function () use ($id, &$accepted) {
                $c = $this->db()->table('starttoo_booking_cases')->where('id', $id)->lockForUpdate()->first();
                if (!$c || $c->status !== 'appeal') return;
                $this->db()->table('starttoo_booking_cases')->where('id', $id)->update(['status' => 'accepted', 'decided_at' => now(),
                    'decision_memo' => '소명 기한 안에 소명하지 않아 인정', 'updated_at' => now()]);
                $this->bookings()->markNoShow((int) $c->booking_id, (int) $c->artist_id);
                $accepted++;
            }, 3);
        }
        return compact('escalated', 'accepted');
    }

    /**
     * 운영 판정(M-RPT-01 · 오늘 처리할 일). verdict:
     * done_claim: complete 완료 처리 · reject 기각 / noshow: accept 인정 · reject 기각
     * deposit: request 작가에게 반환 요청 · returned 반환 확인 종결 · unreturned 미반환(작가 제23조 제재 + 고객 소비자원 안내) · reject 기각
     */
    public function decide(int $caseId, string $verdict, string $memo, int $adminId): void
    {
        $this->db()->transaction(function () use ($caseId, $verdict, $memo, $adminId) {
            $c = $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->lockForUpdate()->first();
            if (!$c || !in_array($c->status, self::OPEN, true)) throw new \InvalidArgumentException('처리할 수 없는 건이에요.');
            $b = $this->db()->table('starttoo_bookings')->where('id', $c->booking_id)->first();
            $set = fn (string $status) => $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->update(['status' => $status,
                'decided_by' => $adminId, 'decided_at' => now(), 'decision_memo' => $memo, 'updated_at' => now()]);
            $system = (int) $c->customer_id; // 안내 메시지는 상대(작가)에게 알림이 가도록 고객 이름으로 남긴다
            match ("{$c->kind}:{$verdict}") {
                'done_claim:complete' => (function () use ($set, $c) { $this->bookings()->completeByOperator((int) $c->booking_id); $set('completed'); })(),
                'done_claim:reject', 'noshow:reject', 'deposit:reject' => (function () use ($set, $b, $c, $memo) {
                    $set('rejected');
                    $this->bookings()->note($b, (int) $c->artist_id, (self::KIND_LABEL[$c->kind] ?? '').' 건을 운영팀이 기각했어요 · '.$memo, 'case_rejected');
                })(),
                'noshow:accept' => (function () use ($set, $c) { $set('accepted'); $this->bookings()->markNoShow((int) $c->booking_id, (int) $c->artist_id); })(),
                'deposit:request' => (function () use ($c, $b, $memo, $system) {
                    $this->db()->table('starttoo_booking_cases')->where('id', $c->id)->update(['status' => 'requested', 'decision_memo' => $memo, 'updated_at' => now()]);
                    $this->bookings()->note($b, $system, '운영팀: 고객에게 예약금을 돌려주세요(작가 약관 제2조의2 제6항). 돌려준 뒤 운영팀에 알려주세요 · '.$memo, 'deposit_request');
                })(),
                'deposit:returned' => (function () use ($set, $b, $c) {
                    $set('returned');
                    $this->bookings()->note($b, (int) $c->artist_id, '예약금 반환이 확인돼 신고 건을 마쳤어요.', 'deposit_returned');
                })(),
                'deposit:unreturned' => (function () use ($set, $b, $c, $memo, $adminId) {
                    $set('unreturned');
                    app(Sanctions::class)->apply((int) $c->artist_id, '경고', '예약금 미반환(작가 약관 제23조) · '.$memo, null, $adminId);
                    $this->bookings()->note($b, (int) $c->artist_id, '작가가 예약금을 돌려주지 않아 운영 정책에 따라 조치했어요. 한국소비자원(국번 없이 1372)에서 피해 구제를 상담할 수 있어요.', 'deposit_unreturned');
                })(),
                default => throw new \InvalidArgumentException('판정을 확인해주세요.'),
            };
        }, 3);
    }

    /** 운영 노쇼 취소(F13): 인정된 노쇼를 기각으로 바꾸고 예약을 확정으로 되돌린다(제40조 집계에서 빠진다) */
    public function revertNoShow(int $caseId, string $memo, int $adminId): void
    {
        $this->db()->transaction(function () use ($caseId, $memo, $adminId) {
            $c = $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->where('kind', 'noshow')->lockForUpdate()->first();
            if (!$c || $c->status !== 'accepted') throw new \InvalidArgumentException('인정된 노쇼 건만 취소할 수 있어요.');
            $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->update(['status' => 'rejected', 'decided_by' => $adminId,
                'decided_at' => now(), 'decision_memo' => '운영 노쇼 취소 · '.$memo, 'updated_at' => now()]);
            $this->bookings()->revertNoShow((int) $c->booking_id, (int) $c->artist_id, $memo);
        }, 3);
    }

    /** 운영 기한 변경(F13): 「시술 받았어요」 작가 응답 기한(waiting) · 노쇼 소명 기한(appeal) */
    public function changeDue(int $caseId, Carbon $due): void
    {
        if ($due->isPast()) throw new \InvalidArgumentException('기한은 지금 이후로 정해주세요.');
        $n = $this->db()->table('starttoo_booking_cases')->where('id', $caseId)->whereIn('kind', ['done_claim', 'noshow'])
            ->whereIn('status', ['waiting', 'appeal'])->update(['due_at' => $due, 'updated_at' => now()]);
        if (!$n) throw new \InvalidArgumentException('기한을 바꿀 수 있는 건(작가 응답 · 고객 소명 대기)이 아니에요.');
    }

    /** 서비스 제40조 제2항: 최근 1년 인정된 고객 노쇼(판정 전 · 기각은 넣지 않는다) */
    public function customerNoShowCount(int $customer, int $days = 365): int
    {
        return $this->db()->table('starttoo_booking_cases')->where('customer_id', $customer)->where('kind', 'noshow')->where('status', 'accepted')
            ->where('decided_at', '>=', now()->subDays($days))->count();
    }

    /**
     * 서비스 제40조 제2항 노쇼 예약 제한(결정 R1 자동 적용 없음 · S1 예정 → 소명 → 확정).
     * 운영자가 확정한 제한이 살아 있으면 끝나는 시각, 아니면 null(적용 예정 · 소명 대기는 막지 않는다).
     */
    public function noShowRestrictedUntil(int $customer): ?Carbon
    {
        $until = $this->restrictions()->where('customer_id', $customer)->where('kind', 'booking')->where('status', 'active')
            ->where('until', '>', now())->max('until');
        return $until ? Carbon::parse($until) : null;
    }

    private function restrictions() { return $this->db()->table('starttoo_booking_restrictions'); }

    /**
     * 「예약 제한 후보」 운영 큐: 최근 1년 인정 노쇼(자동 인정 포함)가 2회면 30일 후보, 3회 이상이면 90일 후보.
     * 마지막 인정 뒤에 운영자가 이미 처리(적용 예정 · 적용 안 함)했으면 빠진다. 고객 수만큼이 아니라 한 번에 확인한다.
     * @return list<array{customer_id:int, count:int, days:int, last_at:string}>
     */
    public function noShowRestrictionQueue(): array
    {
        $rules = app(RuleValues::class);
        $two = $rules->int('sanction.customer_noshow_30d');
        $three = $rules->int('sanction.customer_noshow_90d');
        $rows = $this->db()->table('starttoo_booking_cases')->where('kind', 'noshow')->where('status', 'accepted')
            ->where('decided_at', '>=', now()->subDays(365))->groupBy('customer_id')
            ->havingRaw('count(*) >= ?', [$two])->selectRaw('customer_id, count(*) as n, max(decided_at) as last_at')->get();
        $handled = $rows->isEmpty() ? collect() : $this->restrictions()->where('kind', 'booking')->whereIn('customer_id', $rows->pluck('customer_id'))
            ->groupBy('customer_id')->selectRaw('customer_id, max(created_at) as at')->pluck('at', 'customer_id');
        // 아직 확정 전인 예정(새로 처리하면 「대체됨」이 된다)
        $planned = $rows->isEmpty() ? collect() : $this->restrictions()->where('kind', 'booking')->where('status', 'planned')
            ->whereIn('customer_id', $rows->pluck('customer_id'))->pluck('days', 'customer_id');
        $out = [];
        foreach ($rows as $r) {
            $at = $handled[$r->customer_id] ?? null;
            if ($at !== null && $at >= $r->last_at) continue;
            $out[] = ['customer_id' => (int) $r->customer_id, 'count' => (int) $r->n, 'days' => (int) $r->n >= $three ? 90 : 30,
                'last_at' => Carbon::parse($r->last_at)->toIso8601String(),
                'planned_days' => $planned[$r->customer_id] ?? null];
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count']);
        return $out;
    }

    /** 지금 걸려 있는 제한(해제 버튼용): 고객 예약 제한 · 작가 노출 제한 */
    public function activeRestrictions(): array
    {
        // 노출 제한도 기한이 있다(기한 없는 예전 건은 마이그레이션 000099 가 채운다). 기한이 지난 노출 제한은 다음 sweep 전까지도 「해제」 대상으로 보인다
        return $this->restrictions()->where('status', 'active')
            ->where(fn ($q) => $q->where('kind', 'exposure')->orWhere('until', '>', now()))
            ->orderBy('id')->limit(100)->get()->map(fn ($r) => $this->restrictionView($r))->all();
    }

    /** 적용 예정(소명 대기 · 확정 대기). 소명 기한이 지난 것부터 */
    public function plannedRestrictions(): array
    {
        return $this->restrictions()->where('status', 'planned')->orderBy('appeal_until')->limit(100)->get()
            ->map(fn ($r) => $this->restrictionView($r))->all();
    }

    private function restrictionView(object $r): array
    {
        return ['id' => (int) $r->id, 'kind' => $r->kind, 'customer_id' => (int) $r->customer_id, 'days' => (int) $r->days,
            'count' => (int) $r->noshow_count, 'status' => $r->status, 'reason' => $r->reason,
            'until' => $r->until ? Carbon::parse($r->until)->toIso8601String() : null,
            'appeal_until' => $r->appeal_until ? Carbon::parse($r->appeal_until)->toIso8601String() : null,
            'appeal_open' => $r->appeal_until !== null && Carbon::parse($r->appeal_until)->isFuture(),
            'created_at' => Carbon::parse($r->created_at)->toIso8601String()];
    }

    /**
     * 운영자 예약 제한 「적용 예정」(days 30 · 90) 또는 「적용 안 함」(days 0).
     * 예정이면 고객에게 사유 · 기간 · 소명 기한 · 소명 방법(1:1 문의)을 알리고, 기한 뒤 운영자가 확정 · 철회한다(S1).
     * @return int 기록 번호(감사 로그용)
     */
    public function applyNoShowRestriction(int $customer, int $days, string $memo, int $adminId): int
    {
        if (!in_array($days, [0, 30, 90], true)) throw new \InvalidArgumentException('제한 기간을 확인해주세요.');
        $count = $this->customerNoShowCount($customer);
        $appeal = now()->addDays(app(RuleValues::class)->int('sanction.appeal_days'));
        $id = $this->db()->transaction(function () use ($customer, $days, $memo, $adminId, $count, $appeal) {
            // 회원 행을 잠그고 지금도 후보인지 다시 본다(두 번 눌러 예정 · 알림이 두 번 생기는 것을 막는다)
            $this->db()->table('starttoo_users')->where('id', $customer)->lockForUpdate()->value('id');
            if (!collect($this->noShowRestrictionQueue())->contains('customer_id', $customer)) {
                throw new \DomainException('그사이 후보 상태가 바뀌었어요. 화면을 새로 고쳐 다시 확인해 주세요.');
            }
            // 같은 고객의 아직 확정 전(planned) 예약 제한은 새 처리로 「대체됨」(예: 30일 예정 중 3회째 노쇼 → 90일). 잠가서 동시 확정을 막는다
            if ($days > 0) {
                $old = $this->restrictions()->where('customer_id', $customer)->where('kind', 'booking')->where('status', 'planned')
                    ->lockForUpdate()->pluck('id');
                if ($old->isNotEmpty()) {
                    $this->restrictions()->whereIn('id', $old)->update(['status' => 'replaced', 'confirm_memo' => "새 예정({$days}일)으로 대체",
                        'confirmed_by' => $adminId, 'confirmed_at' => now(), 'updated_at' => now()]);
                }
            }
            return $this->restrictions()->insertGetId([
                'customer_id' => $customer, 'kind' => 'booking', 'status' => $days > 0 ? 'planned' : 'none', 'days' => $days, 'noshow_count' => $count,
                'until' => null, 'appeal_until' => $days > 0 ? $appeal : null, 'reason' => mb_substr($memo, 0, 500), 'applied_by' => $adminId,
                'lifted_at' => $days > 0 ? null : now(), 'lifted_by' => $days > 0 ? null : $adminId, 'lift_reason' => $days > 0 ? null : '적용 안 함',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        if ($days > 0) $this->noticeRestriction($customer, $id, "booking_plan:{$days}:{$count}:".$appeal->format('n.j H:i'));
        return $id;
    }

    /**
     * 적용 예정 제한을 운영자가 소명을 보고 확정(confirm) · 철회(withdraw). 소명 기한이 지나야 처리할 수 있다.
     * 확정: 고객 예약 제한은 지금부터 N일, 작가 노출 제한은 해제할 때까지(운영 숨김 + 경고 기록).
     * @return array{customer_id:int, kind:string}
     */
    public function decideRestriction(int $id, bool $confirm, string $memo, int $adminId): array
    {
        return $this->db()->transaction(function () use ($id, $confirm, $memo, $adminId) {
            $r = $this->restrictions()->where('id', $id)->lockForUpdate()->first();
            if (!$r || $r->status !== 'planned') throw new \InvalidArgumentException('적용 예정인 건이 아니에요.');
            if ($confirm && $r->appeal_until && Carbon::parse($r->appeal_until)->isFuture()) {
                throw new \InvalidArgumentException('소명 기한('.Carbon::parse($r->appeal_until)->format('m.d H:i').')이 지나야 확정할 수 있어요.');
            }
            $user = (int) $r->customer_id;
            $exposureDays = max(1, app(RuleValues::class)->int('sanction.artist_cancel_limit_days'));
            $this->restrictions()->where('id', $id)->update(['status' => $confirm ? 'active' : 'withdrawn',
                // 예약 제한은 정한 일수, 작가 노출 제한은 sanction.artist_cancel_limit_days(기본 30일) 뒤 자동 해제(sweep)
                'until' => !$confirm ? null : ($r->kind === 'booking' ? now()->addDays((int) $r->days) : now()->addDays($exposureDays)),
                'confirmed_at' => now(), 'confirmed_by' => $adminId, 'confirm_memo' => mb_substr($memo, 0, 500), 'updated_at' => now()]);
            if ($r->kind === 'exposure') {
                if ($confirm) {
                    app(Sanctions::class)->apply($user, '경고', self::CANCEL_LIMIT_TAG." 최근 90일 확정 예약 작가 취소 {$r->noshow_count}건(작가 이용약관 제22조)으로 "
                        .'검색 · 피드 · 오픈견적 노출이 제한돼요. · '.$memo, null, $adminId);
                    // 회원 행을 잠가 같은 회원의 다른 노출 제한 확정 · 해제와 차례를 맞춘다
                    $this->db()->table('starttoo_users')->where('id', $user)->lockForUpdate()->first(['id']);
                    // 이미 다른 이유로 숨겨진 회원이면 이 제한이 숨김을 건 게 아니다(해제 때 풀지 않는다).
                    // 단, 숨김을 건 노출 제한이 아직 걸려 있으면(겹침) 그 숨김을 넘겨받는다: 먼저 건이 풀려도 남은 이 건을 풀 때 숨김이 풀린다
                    $set = $this->db()->table('starttoo_users')->where('id', $user)->where('moderation_hidden', false)
                        ->update(['moderation_hidden' => true, 'updated_at' => now()]) > 0
                        || $this->restrictions()->where('customer_id', $user)->where('kind', 'exposure')->where('status', 'active')
                            ->where('id', '<>', $id)->where('set_hidden', true)->exists();
                    $this->restrictions()->where('id', $id)->update(['set_hidden' => $set]);
                }
                $this->noticeRestriction($user, $id, $confirm ? 'exposure_apply:'.$exposureDays.':'.now()->addDays($exposureDays)->timezone('Asia/Seoul')->format('m.d') : 'exposure_withdraw', 'exposure_restriction');
            } else {
                $this->noticeRestriction($user, $id, $confirm ? "booking_restrict:{$r->days}:{$r->noshow_count}" : 'booking_withdraw');
            }
            return ['customer_id' => $user, 'kind' => $r->kind];
        }, 3);
    }

    /**
     * 운영자 제한 해제(사유 필수) → 대상 알림. 행 잠금으로 동시 해제 · 확정을 막는다(active 일 때만, 아니면 거절).
     * 작가 노출 제한은 이 제한이 건 운영 숨김(set_hidden)만 푼다. 다른 노출 제한이 아직 걸려 있으면 그대로 둔다.
     */
    public function liftNoShowRestriction(int $id, string $memo, int $adminId): int
    {
        return $this->db()->transaction(function () use ($id, $memo, $adminId) {
            $r = $this->restrictions()->where('id', $id)->lockForUpdate()->first();
            if (!$r || $r->status !== 'active') throw new \InvalidArgumentException('해제할 수 있는 제한이 아니에요.');
            $this->release($r, $memo, $adminId);
            return (int) $r->customer_id;
        }, 3);
    }

    /**
     * 작가 노출 제한 기간 만료(2026-12-16 결정: 확정 뒤 sanction.artist_cancel_limit_days, 매시 sweep).
     * 운영자 해제와 같은 규칙으로 푼다(이 제한이 건 운영 숨김만 되돌림 · 작가 알림 exposure_lift).
     */
    public function expireExposure(): int
    {
        $n = 0;
        foreach ($this->restrictions()->where('kind', 'exposure')->where('status', 'active')->whereNotNull('until')
            ->where('until', '<=', now())->pluck('id') as $id) {
            $this->db()->transaction(function () use ($id, &$n) {
                $r = $this->restrictions()->where('id', $id)->lockForUpdate()->first();
                // 그새 운영자가 풀었거나 기한이 바뀌었으면 건너뛴다
                if (!$r || $r->status !== 'active' || !$r->until || Carbon::parse($r->until)->isFuture()) return;
                $this->release($r, '기간 만료(자동 해제)', null);
                $n++;
            }, 3);
        }
        return $n;
    }

    /** 걸린 제한을 푼다(잠근 행을 받아 트랜잭션 안에서 부른다). 허용 전이: active → lifted */
    private function release(object $r, string $memo, ?int $adminId): void
    {
        $id = (int) $r->id;
        $this->restrictions()->where('id', $id)->update(['status' => 'lifted', 'lifted_at' => now(), 'lifted_by' => $adminId,
            'lift_reason' => mb_substr($memo, 0, 500), 'updated_at' => now()]);
        $user = (int) $r->customer_id;
        if ($r->kind === 'exposure') {
            // 확정(decideRestriction)과 같은 차례: 회원 행 잠금
            $this->db()->table('starttoo_users')->where('id', $user)->lockForUpdate()->first(['id']);
            // 겹친 노출 제한은 확정 때 숨김(set_hidden)을 넘겨받으므로, 마지막으로 남은 건을 풀 때 숨김이 풀린다
            $other = $this->restrictions()->where('customer_id', $user)->where('kind', 'exposure')->where('status', 'active')
                ->where('id', '<>', $id)->exists();
            // 넘겨받기 전에 확정된 겹침 건(이미 배포된 데이터)도: 이 건이 걸려 있는 동안 숨김을 건 다른 노출 제한이 먼저 풀렸으면 이 건이 숨김을 이어받은 것
            $hid = ($r->set_hidden ?? false) || ($r->confirmed_at && $this->restrictions()->where('customer_id', $user)->where('kind', 'exposure')
                ->where('status', 'lifted')->where('set_hidden', true)->where('lifted_at', '>=', $r->confirmed_at)->exists());
            if ($hid && !$other) {
                $this->db()->table('starttoo_users')->where('id', $user)->update(['moderation_hidden' => false, 'updated_at' => now()]);
            }
            $this->noticeRestriction($user, $id, 'exposure_lift', 'exposure_restriction');
        } else {
            $this->noticeRestriction($user, $id, 'booking_lift');
        }
    }

    /**
     * 운영 노쇼 취소 뒤(P3): 최근 1년 인정 노쇼가 30일 기준 미만이 되면 걸린(또는 예정인) 예약 제한을 「해제 후보」로.
     * @return list<int> 해제 후보 제한 번호
     */
    public function liftCandidates(): array
    {
        $min = app(RuleValues::class)->int('sanction.customer_noshow_30d');
        $rows = $this->restrictions()->where('kind', 'booking')->whereIn('status', ['active', 'planned'])->get(['id', 'customer_id']);
        if ($rows->isEmpty()) return [];
        $counts = $this->db()->table('starttoo_booking_cases')->where('kind', 'noshow')->where('status', 'accepted')
            ->where('decided_at', '>=', now()->subDays(365))->whereIn('customer_id', $rows->pluck('customer_id'))
            ->groupBy('customer_id')->selectRaw('customer_id, count(*) as n')->pluck('n', 'customer_id');
        return $rows->filter(fn ($r) => (int) ($counts[$r->customer_id] ?? 0) < $min)->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
    }

    private function noticeRestriction(int $user, int $id, string $variant, string $type = 'booking_restriction'): void
    {
        try {
            app(Notifications::class)->notice($user, 'sanction', $type, (string) $id, $variant);
        } catch (\Throwable $e) { report($e); }
    }

    public const CANCEL_WARN_TAG = '[작가 취소 누적 · 경고]';
    public const CANCEL_LIMIT_TAG = '[작가 취소 누적 · 노출 제한]';

    /**
     * 작가 제22조 작가 취소 누적 운영 큐(2026-12-15 결정 D9, 자동 제재 없음):
     * 최근 90일 작가 취소가 경고 기준(기본 3건) 이상이면 「경고 대상」, 노출 제한 기준(기본 5건) 이상이면 「노출 제한 대상」.
     * 같은 단계를 최근 90일 안에 이미 적용한(노출 제한은 예정 · 적용 중인) 작가는 빼고 보여 준다.
     * @return list<array{artist_id:int, count:int, level:string}>
     */
    public function artistCancelQueue(): array
    {
        $since = now()->subDays(90);
        $rules = app(RuleValues::class);
        $warn = $rules->int('sanction.artist_cancel_warn');
        $limit = $rules->int('sanction.artist_cancel_limit');
        // 작가별 취소 수를 한 번에 센다(Bookings::artistCancelCount 와 같은 기준: 직접 거래 확정 후 작가 취소 + 결제 예약 작가 취소)
        $counts = [];
        $lastAt = [];
        foreach ([
            $this->db()->table('starttoo_bookings')->where('cancelled_by', 'artist')->where('cancel_reason', 'artist')->whereNotNull('confirmed_at')
                ->where('cancelled_at', '>=', $since)->groupBy('artist_id')->selectRaw('artist_id, count(*) as k_n, max(cancelled_at) as k_last')->get(),
            $this->db()->table('starttoo_rsv_reservations')->where('status', 'cancelled_artist')->where('updated_at', '>=', $since)
                ->groupBy('artist_id')->selectRaw('artist_id, count(*) as k_n, max(updated_at) as k_last')->get(),
        ] as $rows) {
            foreach ($rows as $r) {
                $a = (int) $r->artist_id;
                $counts[$a] = ($counts[$a] ?? 0) + (int) $r->k_n;
                $lastAt[$a] = max($lastAt[$a] ?? '', (string) $r->k_last);
            }
        }
        $counts = array_filter($counts, fn ($n) => $n >= $warn);
        $out = [];
        if (!$counts) return $out;
        // 「제안 안 함」으로 넘긴 작가: 넘긴 뒤 새 작가 취소가 없으면 빠진다(고객 예약 제한 후보와 같은 방식)
        $skipped = $this->restrictions()->where('kind', 'exposure')->where('status', 'none')->whereIn('customer_id', array_keys($counts))
            ->groupBy('customer_id')->selectRaw('customer_id, max(created_at) as k_at')->pluck('k_at', 'customer_id');
        $counts = array_filter($counts, fn ($n, $a) => !isset($skipped[$a]) || (string) $skipped[$a] < $lastAt[$a], ARRAY_FILTER_USE_BOTH);
        if (!$counts) return $out;
        $ids = array_keys($counts);
        // 노출 제한 예정 · 적용 중인 작가, 90일 안에 이미 처리한(경고 · 노출 제한 태그) 작가를 한 번에 읽는다
        $exposure = $this->restrictions()->where('kind', 'exposure')->whereIn('status', ['planned', 'active'])
            ->whereIn('customer_id', $ids)->pluck('customer_id')->map(fn ($v) => (int) $v)->flip();
        $handled = $this->db()->table('starttoo_user_sanctions')->whereIn('user_id', $ids)->where('created_at', '>=', $since)
            ->where(fn ($w) => $w->where('reason', 'like', self::CANCEL_LIMIT_TAG.'%')->orWhere('reason', 'like', self::CANCEL_WARN_TAG.'%'))
            ->get(['user_id', 'reason']);
        foreach ($counts as $artist => $n) {
            $level = $n >= $limit ? 'limit' : 'warn';
            if ($level === 'limit' && $exposure->has($artist)) continue;
            $tag = $level === 'limit' ? self::CANCEL_LIMIT_TAG : self::CANCEL_WARN_TAG;
            $done = $handled->contains(fn ($s) => (int) $s->user_id === $artist && str_starts_with((string) $s->reason, $tag));
            if (!$done) $out[] = ['artist_id' => $artist, 'count' => $n, 'level' => $level];
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count']);
        return $out;
    }

    /**
     * 운영자가 작가 취소 누적 조치: warn 경고는 바로 기록(소명 기간 안내),
     * limit 노출 제한은 「적용 예정」으로 두고 작가에게 사유 · 소명 기한을 알린다 → 기한 뒤 운영자가 확정 · 철회(S1).
     * @return int|null 노출 제한 예정 번호
     */
    public function applyArtistCancel(int $artist, string $level, string $memo, int $adminId): ?int
    {
        // 작가 행을 잠그고 지금도 그 단계 후보인지 다시 본다(두 번 눌러 경고가 두 번 기록되거나, 이미 처리된 후보를 넘기는 것을 막는다)
        return $this->db()->transaction(function () use ($artist, $level, $memo, $adminId) {
            $this->db()->table('starttoo_users')->where('id', $artist)->lockForUpdate()->value('id');
            $now = collect($this->artistCancelQueue())->firstWhere('artist_id', $artist);
            if (!$now || ($level !== 'skip' && $now['level'] !== $level)) {
                throw new \DomainException('그사이 후보 상태가 바뀌었어요. 화면을 새로 고쳐 다시 확인해 주세요.');
            }
            return $this->applyArtistCancelLocked($artist, $level, $memo, $adminId, (int) $now['count']);
        }, 3);
    }

    private function applyArtistCancelLocked(int $artist, string $level, string $memo, int $adminId, int $n): ?int
    {
        if ($level === 'skip') {
            // 「제안 안 함」: 제재가 아닌 넘긴 기록(none). 넘긴 뒤 새 작가 취소가 생기면 artistCancelQueue 에 다시 오른다
            return $this->restrictions()->insertGetId([
                'customer_id' => $artist, 'kind' => 'exposure', 'status' => 'none', 'days' => 0, 'noshow_count' => min($n, 255),
                'until' => null, 'appeal_until' => null, 'reason' => mb_substr($memo, 0, 500), 'applied_by' => $adminId,
                'lifted_at' => now(), 'lifted_by' => $adminId, 'lift_reason' => '제안 안 함',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $days = app(RuleValues::class)->int('sanction.appeal_days');
        if ($level === 'limit') {
            $appeal = now()->addDays($days);
            $id = $this->restrictions()->insertGetId([
                'customer_id' => $artist, 'kind' => 'exposure', 'status' => 'planned', 'days' => 0, 'noshow_count' => min($n, 255),
                'until' => null, 'appeal_until' => $appeal, 'reason' => mb_substr($memo, 0, 500), 'applied_by' => $adminId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->noticeRestriction($artist, $id, "exposure_plan:{$n}:".$appeal->format('n.j H:i'), 'exposure_restriction');
            return $id;
        }
        app(Sanctions::class)->apply($artist, '경고', self::CANCEL_WARN_TAG." 최근 90일 확정 예약 작가 취소 {$n}건(작가 이용약관 제22조)으로 경고가 기록돼요. "
            ."이의가 있으면 {$days}일 안에 고객센터로 소명해 주세요. · {$memo}", null, $adminId);
        return null;
    }

    /** 운영 큐 건수: 노쇼 확인(소명 들어옴) · 시술 확인 무응답 · 예약금 미반환 */
    public function queueCounts(): array
    {
        $q = fn (string $kind, array $status) => $this->db()->table('starttoo_booking_cases')->where('kind', $kind)->whereIn('status', $status)->count();
        return ['noshow' => $q('noshow', ['review']), 'done_claim' => $q('done_claim', ['escalated']),
            // 예약금 판정은 결제를 켠 때만(R2)
            'deposit' => $this->depositEnabled() ? $q('deposit', ['pending', 'requested']) : 0];
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }
}
