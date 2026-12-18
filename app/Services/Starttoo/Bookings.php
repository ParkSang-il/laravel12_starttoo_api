<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 4 예약(4-01~4-06).
 * - 고객이 상담 건의 유효한 최신 견적으로 날짜·시간을 골라 요청 → 작가 확정(= 예약 확정, 예약금 결제는 Phase 6)
 * - 확정된 예약만 그 시간을 잡는다. 같은 시간 요청은 여러 개 받을 수 있고, 하나를 확정하면 나머지는 자동 거절.
 * - 고객: 일정 변경 요청 · 취소 / 작가: 확정 · 거절 · 변경 수락·거절 · 시술 완료
 * - 규정(작가 설정, 요청 시점 값을 예약에 저장): 시술 N일 전까지 일정 변경(N ≥ 1), 일정 변경 M회.
 *   환불은 견적의 취소 · 환불 기준(cancel_terms)만 안내한다.
 * - 고객 변경 · 취소 마감(12-16 결정, 하나): max(N × 24시간, direct.customer_change_cutoff_hours(24)) 시간 전 = change_cutoff_hours.
 *   지나면 변경 · 취소 모두 앱에서 막는다(change_closed). 확정 대기 요청 취소는 언제든.
 * - 완료는 작가가 「시술 완료」를 눌렀을 때만(12-15: 자동 완료 없음). 시술 시각이 지난 확정 예약은 「시술 완료 대기」.
 *   완료되면 상담 건도 완료로 닫히고, 리뷰는 완료된 예약만 쓸 수 있다.
 * - 상태가 바뀔 때마다 대화방에 안내 메시지(상대에게 푸시)를 남긴다.
 */
class Bookings
{
    public const DEFAULT_TIMES = ['11:00', '13:00', '15:00', '17:00'];
    public const DEFAULT_CLOSED = [1]; // 월요일
    public const MAX_DAYS = 90;
    /** 작가가 설정하지 않았을 때의 규정 */
    public const FREE_DAYS = 3;
    /** 작가가 고를 수 있는 가장 짧은 일정 변경 기한(1일 = 공통 마감 24시간보다 짧게 못 정함) */
    public const MIN_FREE_DAYS = 1;
    public const MAX_CHANGES = 1;
    public const ACTIVE = ['pending', 'confirmed', 'change_requested'];
    /** 시간을 잡는 상태 */
    public const HOLDING = ['confirmed', 'change_requested'];
    public const CANCEL_REASONS = [
        'schedule' => '일정이 생겼어요',
        'other_artist' => '다른 작가와 진행해요',
        'rethink' => '도안을 다시 고민할래요',
        'other' => '기타',
        // 작가가 확정한 예약을 취소(사유는 cancel_note)
        'artist' => '작가 사정',
    ];
    private const WEEKDAYS = [1 => '월', 2 => '화', 3 => '수', 4 => '목', 5 => '금', 6 => '토', 7 => '일'];

    private function db() { return app(ProjectDatabase::class)->database(); }
    private function consult(): Consultations { return app(Consultations::class); }

    // ── 가용 시간 ────────────────────────────────

    public function settings(int $artist): array
    {
        $row = $this->db()->table('starttoo_booking_settings')->where('user_id', $artist)->first();
        // 12-16: 일정 변경 기한은 1일(24시간) 이상. 예전에 고른 0일(시술 전날까지)은 1일로 읽는다
        $freeDays = max(self::MIN_FREE_DAYS, $row ? (int) ($row->free_days ?? self::FREE_DAYS) : self::FREE_DAYS);
        return [
            'closed_weekdays' => $row ? json_decode($row->closed_weekdays, true) : self::DEFAULT_CLOSED,
            'start_times' => $row ? json_decode($row->start_times, true) : self::DEFAULT_TIMES,
            'free_days' => $freeDays,
            'max_changes' => $row ? (int) ($row->max_changes ?? self::MAX_CHANGES) : self::MAX_CHANGES,
            // 견적 취소 · 환불 기준 기본값: 마지막으로 보낸 견적의 기준, 없으면 무료 취소 기간으로 만든 초안(작가가 고쳐 쓴다)
            'cancel_terms' => ($row->cancel_terms ?? null) ?: $this->draftCancelTerms($freeDays),
            // 예약금 받는 방법 기본값(마지막으로 보낸 견적). 없으면 null — 작가가 처음 한 번 고른다
            'deposit_method' => $row->deposit_method ?? null, 'deposit_method_note' => $row->deposit_method_note ?? null,
        ];
    }

    /**
     * 취소 · 환불 기준 초안. 첫 문장(확정 후 7일 · 시술 전 전액 환불)은 변호사 확인 전까지 유지하는 기본 문구이고,
     * 작가는 견적 작성 화면에서 고칠 수 있다.
     */
    private function draftCancelTerms(int $freeDays): string
    {
        return '예약 확정 후 7일 안이고 시술 전이면 예약금 전액을 돌려드려요. '
            ."시술 {$freeDays}일 전까지 취소하면 예약금을 모두 돌려드려요. 그 뒤에 취소하거나 연락 없이 오지 않으면 예약금은 돌려드리지 않아요.";
    }

    /** 기존 방식 견적을 보낼 때: 쓴 취소 · 환불 기준과 예약금 받는 방법을 상점 기본값으로 남긴다 */
    public function rememberQuoteDefaults(int $artist, array $values): void
    {
        $values = array_intersect_key($values, array_flip(['cancel_terms', 'deposit_method', 'deposit_method_note'])) + ['updated_at' => now()];
        $table = $this->db()->table('starttoo_booking_settings');
        if ($table->where('user_id', $artist)->exists()) {
            $this->db()->table('starttoo_booking_settings')->where('user_id', $artist)->update($values);
            return;
        }
        $this->db()->table('starttoo_booking_settings')->insert([
            'user_id' => $artist, 'closed_weekdays' => json_encode(self::DEFAULT_CLOSED), 'start_times' => json_encode(self::DEFAULT_TIMES),
            'free_days' => self::FREE_DAYS, 'max_changes' => self::MAX_CHANGES,
        ] + $values);
    }

    /** 아티스트 가용 시간 설정 화면: 설정 + 앞으로의 특정 휴무일 */
    public function mySettings(int $viewer): array
    {
        $this->assertArtist($viewer);
        return $this->settings($viewer) + ['closures' => $this->db()->table('starttoo_booking_closures')->where('user_id', $viewer)
            ->where('date', '>=', today()->toDateString())->orderBy('date')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all()];
    }

    public function updateSettings(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        // 옛 앱(1.1.0+7)은 「시술 전날까지」로 0 을 보낼 수 있다 → 최소 1일로 저장(설정 저장이 막히지 않게)
        if (isset($input['free_days']) && is_numeric($input['free_days']) && (int) $input['free_days'] === 0) $input['free_days'] = self::MIN_FREE_DAYS;
        $v = Validator::make($input, [
            'closed_weekdays' => ['present', 'array', 'max:6'],
            'closed_weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'start_times' => ['required', 'array', 'min:1', 'max:12'],
            'start_times.*' => ['string', 'regex:/^([01]\d|2[0-3]):(00|30)$/', 'distinct'],
            'free_days' => ['required', 'integer', 'between:'.self::MIN_FREE_DAYS.',14'],
            'max_changes' => ['required', 'integer', 'between:0,3'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_BOOKING_SETTINGS', '휴무 요일과 시작 시간을 확인해주세요.');
        $days = array_values(array_unique(array_map('intval', $input['closed_weekdays'])));
        sort($days);
        $times = array_values(array_unique($input['start_times']));
        sort($times);
        $this->db()->table('starttoo_booking_settings')->updateOrInsert(['user_id' => $viewer], [
            'closed_weekdays' => json_encode($days), 'start_times' => json_encode($times),
            'free_days' => (int) $input['free_days'], 'max_changes' => (int) $input['max_changes'], 'updated_at' => now(),
        ]);
        return $this->mySettings($viewer);
    }

    /** 특정 날짜 휴무 켜기·끄기 */
    public function setClosure(int $viewer, array $input): array
    {
        $this->assertArtist($viewer);
        if (Validator::make($input, ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'], 'closed' => ['required', 'boolean']])->fails()) {
            $this->fail(422, 'INVALID_BOOKING_SETTINGS', '휴무일을 확인해주세요.');
        }
        $q = $this->db()->table('starttoo_booking_closures');
        if (filter_var($input['closed'], FILTER_VALIDATE_BOOLEAN)) $q->insertOrIgnore(['user_id' => $viewer, 'date' => $input['date']]);
        else $q->where('user_id', $viewer)->where('date', $input['date'])->delete();
        return $this->mySettings($viewer);
    }

    /**
     * 4-01 · 4-04 일정 선택: 한 달의 휴무 요일 · 휴무일 · 마감 시간(확정 예약). 예약은 내일부터 90일까지.
     */
    public function availability(int $artist, ?string $month): array
    {
        $start = $month && preg_match('/^\d{4}-\d{2}$/', $month) ? Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay() : today()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $s = $this->settings($artist);
        $taken = [];
        foreach ($this->db()->table('starttoo_bookings')->where('artist_id', $artist)->whereIn('status', self::HOLDING)
            ->whereBetween('starts_at', [$start, $end])->pluck('starts_at') as $at) {
            $at = Carbon::parse($at);
            $taken[$at->toDateString()][] = $at->format('H:i');
        }
        // 결제 예약(확정 · 입금 대기)과 유효한 결제 예약 견적이 잡은 시간도 막는다(시작 시각 기준 표시, 겹침은 서버가 다시 확인)
        $held = $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)
            ->whereIn('status', ['awaiting_deposit', 'confirmed', 'no_show_pending'])->whereBetween('starts_at', [$start, $end])->pluck('starts_at')
            ->merge($this->db()->table('starttoo_quotes')->where('artist_id', $artist)->whereNotNull('pay_type')->whereNull('superseded_at')
                ->whereNull('cancelled_at')->whereNull('reservation_id')->where('valid_until', '>', now())->whereBetween('starts_at', [$start, $end])->pluck('starts_at'));
        foreach ($held as $at) {
            $at = Carbon::parse($at);
            $taken[$at->toDateString()][] = $at->format('H:i');
        }
        return $s + [
            'month' => $start->format('Y-m'),
            'closures' => $this->db()->table('starttoo_booking_closures')->where('user_id', $artist)->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all(),
            'taken' => (object) $taken,
            'min_date' => today()->addDay()->toDateString(),
            'max_date' => today()->addDays(self::MAX_DAYS)->toDateString(),
            // 이 작가의 고객 변경 · 취소 마감(작가 기한 · 공통 24시간 중 긴 쪽). 예약 요청 화면: 이 시간 안 시각이면
            // 「확정 뒤 앱에서 바꾸거나 취소할 수 없어요」 안내(일정 변경 화면은 예약의 change_cutoff_hours 를 쓴다)
            'change_cutoff_hours' => $this->changeCutoffHours((int) $s['free_days']),
            // 작가 일정 제안: 지금부터 이 시간 안 시각은 고를 수 없다(공통 규칙값, propose() 422 와 같은 값)
            'propose_cutoff_hours' => $this->cutoffHours(),
        ];
    }

    /** 그 시각에 새로 잡을 수 있는지(가용 시간 · 휴무 · 확정 예약). */
    private function assertSlot(int $artist, Carbon $at, ?int $ignore = null): void
    {
        $s = $this->settings($artist);
        $ok = $at->greaterThanOrEqualTo(today()->addDay()) && $at->lessThanOrEqualTo(today()->addDays(self::MAX_DAYS)->endOfDay())
            && !in_array($at->dayOfWeekIso, $s['closed_weekdays'], true) && in_array($at->format('H:i'), $s['start_times'], true)
            && !$this->db()->table('starttoo_booking_closures')->where('user_id', $artist)->where('date', $at->toDateString())->exists();
        if (!$ok) $this->fail(422, 'BOOKING_SLOT_UNAVAILABLE', '예약할 수 없는 날짜·시간이에요. 다른 시간을 골라주세요.');
        $q = $this->db()->table('starttoo_bookings')->where('artist_id', $artist)->whereIn('status', self::HOLDING)->where('starts_at', $at);
        if ($ignore) $q->where('id', '<>', $ignore);
        if ($q->exists()) $this->fail(409, 'BOOKING_SLOT_TAKEN', '이미 예약이 확정된 시간이에요. 다른 시간을 골라주세요.');
    }

    private function parseSlot(array $input): Carbon
    {
        if (Validator::make($input, ['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/']])->fails()) {
            $this->fail(422, 'INVALID_BOOKING', '날짜와 시간을 골라주세요.');
        }
        return Carbon::createFromFormat('Y-m-d H:i', $input['date'].' '.$input['time']);
    }

    // ── 고객 ─────────────────────────────────────

    /** 4-01 예약 요청: 상담 건의 유효한 최신 견적 + 날짜·시간. client_id가 같으면 같은 예약을 돌려준다. */
    public function request(int $viewer, array $input): array
    {
        if (Validator::make($input, ['consultation_id' => ['required', 'integer'], 'quote_id' => ['required', 'integer'], 'client_id' => ['required', 'uuid']])->fails()) {
            $this->fail(422, 'INVALID_BOOKING', '예약 요청 내용을 확인해주세요.');
        }
        $done = $this->db()->table('starttoo_bookings')->where('customer_id', $viewer)->where('client_id', $input['client_id'])->first();
        if ($done) return $this->format($done, $viewer);
        $at = $this->parseSlot($input);
        $room = $this->consult()->room($viewer, (int) $input['consultation_id']);
        if ((int) $room->customer_id !== $viewer) $this->fail(403, 'BOOKING_CUSTOMER_ONLY', '상담을 요청한 회원만 예약할 수 있어요.');
        $this->consult()->assertCanSend($viewer, $room);
        $quote = $this->db()->table('starttoo_quotes')->where('id', $input['quote_id'])->where('consultation_id', $room->id)->first();
        if (!$quote || (int) $quote->case_id !== (int) $room->current_case_id || $this->consult()->quoteState($quote) !== 'active') {
            $this->fail(409, 'QUOTE_NOT_BOOKABLE', '이 견적으로는 예약할 수 없어요. 최신 견적을 확인해주세요.');
        }
        // 결제 예약 견적(일시가 정해진 견적)은 예약 요청이 아니라 예약금 결제로 확정한다
        if (!empty($quote->pay_type)) $this->fail(409, 'QUOTE_NEEDS_PAYMENT', '이 견적은 예약금을 결제하면 바로 확정돼요.');
        // 작가에게 고객 정보 제공 동의(처리방침 제4조 제2항 · 개인정보 보호법 제17조)
        if (($input['agree_privacy_provide'] ?? false) !== true) {
            throw new HttpResponseException(response()->json(['code' => 'CONSENT_REQUIRED', 'missing' => 'agree_privacy_provide',
                'message' => '작가에게 내 정보를 제공하는 데 동의해야 예약할 수 있어요. 앱을 최신 버전으로 업데이트해 주세요.'], 422));
        }
        // 서비스 제40조 제2항: 인정된 노쇼가 1년 2회면 30일, 3회 이상이면 90일 예약 요청 제한
        if ($until = app(BookingCases::class)->noShowRestrictedUntil($viewer)) {
            $this->fail(403, 'BOOKING_NOSHOW_RESTRICTED', '노쇼가 확인돼 '.$until->format('n월 j일').'까지 예약을 요청할 수 없어요(서비스 이용약관 제40조).');
        }
        $age = $this->ageCheck($viewer);
        $age['consent'] = json_encode($this->consentRecord((int) $room->artist_id), JSON_UNESCAPED_UNICODE);
        $id = $this->db()->transaction(function () use ($viewer, $room, $quote, $at, $input, $age) {
            // 같은 건에 진행 중인 예약은 하나만
            $this->db()->table('starttoo_consultation_cases')->where('id', $room->current_case_id)->lockForUpdate()->first();
            $active = $this->db()->table('starttoo_bookings')->where('case_id', $room->current_case_id)->whereIn('status', self::ACTIVE)->first();
            if ($active) {
                throw new HttpResponseException(response()->json(['code' => 'BOOKING_EXISTS',
                    'message' => '이 상담에는 진행 중인 예약이 있어요.', 'booking_id' => (int) $active->id], 409));
            }
            $this->assertSlot((int) $room->artist_id, $at);
            $policy = $this->settings((int) $room->artist_id);
            $id = $this->db()->table('starttoo_bookings')->insertGetId([
                'free_days' => $policy['free_days'], 'max_changes' => $policy['max_changes'],
                'consultation_id' => $room->id, 'case_id' => $room->current_case_id, 'quote_id' => $quote->id,
                'customer_id' => $viewer, 'artist_id' => $room->artist_id, 'client_id' => $input['client_id'], 'starts_at' => $at,
                'status' => 'pending', 'subject' => $quote->subject, 'total' => $quote->total, 'deposit' => $quote->deposit,
                'duration' => $quote->duration, 'created_at' => now(), 'updated_at' => now(),
            ] + $age);
            $this->consult()->systemMessage((int) $room->id, $viewer, '예약을 요청했어요 · '.$this->label($at), ['booking_id' => $id, 'event' => 'requested',
                'when' => $this->label($at), 'summary' => $this->summary($quote->subject, $quote->duration, (int) $room->current_case_id)]);
            return $id;
        }, 3);
        return $this->format($this->find($id), $viewer);
    }

    /**
     * 예약 요청 전 본인인증 · 만 19세 확인(서비스 약관 제7조 · 제4장의2). 결제 예약(Reservations::payState)과 같은 기준:
     * 본인인증을 안 했으면 IDENTITY_REQUIRED(앱이 본인인증을 연다), 인증 결과가 만 19세 미만이면 BOOKING_UNDERAGE.
     * 예약에는 확인 방법(identity) · 시각만 남긴다. 생년월일은 본인인증 기록에만 있다(처리방침 제3조).
     */
    private function ageCheck(int $viewer): array
    {
        match ($this->ageState($viewer)) {
            'identity_required' => $this->fail(403, 'IDENTITY_REQUIRED', '예약하려면 본인인증이 필요해요.'),
            'underage' => $this->fail(403, 'BOOKING_UNDERAGE', '만 19세 이상만 예약할 수 있어요.'),
            default => null,
        };
        return ['age_check' => 'identity', 'age_checked_at' => now()];
    }

    /** 예약 요청 가능 여부: null 통과 · identity_required 본인인증 필요 · underage 만 19세 미만 */
    public function ageState(int $viewer): ?string
    {
        $identity = app(IdentityVerifications::class);
        if (!$identity->isVerified($viewer)) return 'identity_required';
        if (!$identity->isAdult($viewer)) return 'underage';
        return null;
    }

    /** 예약 요청 화면에 보여 주는 제3자 제공 내용(처리방침 제4조 제2항 표와 같은 문구) */
    public const CONSENT_TEXT_VERSION = '2026-12-15';

    public function privacyProvide(): array
    {
        return ['to' => '예약한 작가', 'purpose' => Reservations::PROVIDE_PURPOSE, 'items' => Reservations::PROVIDE_ITEMS, 'retention' => Reservations::PROVIDE_RETENTION];
    }

    /** 동의 기록: 동의 시각 · 문구 버전 · 받는 자 · 제공 내용 · 게시된 약관 버전 */
    private function consentRecord(int $artist): array
    {
        return [
            'agreed_at' => now()->toIso8601String(), 'consent_text_version' => self::CONSENT_TEXT_VERSION,
            'privacy_provide' => ['to_artist_id' => $artist] + $this->privacyProvide(),
            'policy_versions' => app(Reservations::class)->policyVersions(),
        ];
    }

    /** 4-04 일정 변경 요청(확정된 예약, 작가 규정의 횟수 · 무료 변경 기간 안에서). 작가가 수락하면 바뀐다. */
    public function change(int $viewer, int $id, array $input): array
    {
        $at = $this->parseSlot($input);
        return $this->mutate($viewer, $id, 'customer', function ($b) use ($viewer, $at) {
            if ($b->status !== 'confirmed') $this->fail(409, 'BOOKING_STATE', '확정된 예약만 일정을 바꿀 수 있어요.');
            if ((int) $b->change_count >= (int) $b->max_changes) {
                $this->fail(409, 'BOOKING_CHANGE_LIMIT', (int) $b->max_changes === 0
                    ? '이 작가는 일정 변경을 받지 않아요. 채팅으로 상의해주세요.'
                    : "일정 변경은 {$b->max_changes}회까지 할 수 있어요. 채팅으로 작가와 상의해주세요.");
            }
            // 12-16: 변경 · 취소 마감 = 작가 일정 변경 기한(시술 N일 전 = N×24시간) · 공통 마감 중 긴 쪽 하나. can_change · can_cancel 과 같은 계산
            if ($this->customerCutoffPassed($b)) $this->fail(409, 'BOOKING_CHANGE_DEADLINE', $this->cutoffMessage($b));
            if ($at->equalTo(Carbon::parse($b->starts_at))) $this->fail(422, 'INVALID_BOOKING', '지금 예약과 다른 시간을 골라주세요.');
            // 바꾼 시각이 곧바로 마감 안에 들어가는 변경도 막는다(새 예약 요청은 허용)
            $hours = $this->bookingCutoffHours($b);
            if ($at->lt(now()->addHours($hours))) {
                $this->fail(409, 'BOOKING_CHANGE_DEADLINE', '시술 '.$this->cutoffLabel($hours).' 안 날짜로는 바꿀 수 없어요.');
            }
            $this->assertSlot((int) $b->artist_id, $at, (int) $b->id);
            $this->update($b, ['status' => 'change_requested', 'change_starts_at' => $at, 'change_by' => 'customer']);
            $this->message($b, $viewer, '예약 일정 변경을 요청했어요 · '.$this->label(Carbon::parse($b->starts_at)).' → '.$this->label($at), 'change_requested', null,
                $this->whenPayload($b, $at, true));
        });
    }

    /** 고객 변경 · 취소 마감 시간(규칙 값, 요청 안에서 한 번만 읽는다) */
    private function cutoffHours(): int
    {
        return $this->cutoff ??= app(RuleValues::class)->int('direct.customer_change_cutoff_hours');
    }

    private ?int $cutoff = null;

    /** 고객 변경 · 취소 마감(시간): 작가 일정 변경 기한(일 × 24) · 공통 마감(최소) 중 긴 쪽 */
    private function changeCutoffHours(int $freeDays): int
    {
        return max($this->cutoffHours(), max(self::MIN_FREE_DAYS, $freeDays) * 24);
    }

    /** 이 예약의 마감(예약할 때 저장한 작가 규정 기준) = 응답의 change_cutoff_hours */
    private function bookingCutoffHours(object $b): int
    {
        return $this->changeCutoffHours((int) ($b->free_days ?? self::FREE_DAYS));
    }

    /** 예약 확정(변경 요청 중 포함) 예약이 마감을 지났는지. 확정 대기 요청 취소는 해당 없음(언제나 가능) */
    private function customerCutoffPassed(object $b): bool
    {
        return in_array($b->status, self::HOLDING, true) && now()->gte(Carbon::parse($b->starts_at)->subHours($this->bookingCutoffHours($b)));
    }

    /** 「3일」 · (규칙 값이 24의 배수가 아니면) 「36시간」 */
    private function cutoffLabel(int $hours): string
    {
        return $hours % 24 === 0 ? intdiv($hours, 24).'일' : "{$hours}시간";
    }

    private function cutoffMessage(object $b): string
    {
        return '시술 '.$this->cutoffLabel($this->bookingCutoffHours($b)).' 전부터는 앱에서 바꾸거나 취소할 수 없어요 · 작가에게 채팅으로 알려 주세요.';
    }

    /** 4-04 예약 취소(확정 대기·확정·변경 요청). 확정됐던 예약이면 상담이 다시 「상담 중」이 된다. */
    public function cancel(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['reason' => ['required', Rule::in(array_keys(self::CANCEL_REASONS))]])->fails()) {
            $this->fail(422, 'INVALID_BOOKING', '취소 사유를 골라주세요.');
        }
        return $this->mutate($viewer, $id, 'customer', function ($b) use ($viewer, $input) {
            if (!in_array($b->status, self::ACTIVE, true)) $this->fail(409, 'BOOKING_STATE', '취소할 수 없는 예약이에요.');
            // 시술 시각이 지났거나 노쇼 확인이 진행 중이면 앱에서 취소하지 않는다(노쇼 신고 회피 방지): 고객센터로
            if (Carbon::parse($b->starts_at)->isPast() || $this->db()->table('starttoo_booking_cases')->where('booking_id', $b->id)->where('kind', 'noshow')
                ->whereNotIn('status', ['accepted', 'rejected'])->exists()) {
                $this->fail(409, 'BOOKING_CANCEL_CLOSED', '시술 시간이 지난 예약은 취소할 수 없어요. 문제가 있으면 고객센터로 알려주세요.');
            }
            // 예약 확정 뒤에는 시술 N시간 전까지만(확정 대기 「요청 취소」는 그대로 허용)
            if ($this->customerCutoffPassed($b)) $this->fail(409, 'BOOKING_CANCEL_CLOSED', $this->cutoffMessage($b));
            $held = in_array($b->status, self::HOLDING, true);
            $this->update($b, ['status' => 'cancelled', 'cancel_reason' => $input['reason'], 'cancelled_by' => 'customer', 'cancelled_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
            $this->message($b, $viewer, '예약을 취소했어요 · '.$this->label(Carbon::parse($b->starts_at)), 'cancelled', $held ? 'consulting' : null);
        });
    }

    // ── 아티스트 ─────────────────────────────────

    /**
     * 작가가 확정한 직접 거래 예약을 취소(사유 필수, 2026-12-15). 작가 제22조 작가 취소 집계(90일)에 들어간다.
     * 예약금은 작가가 직접 돌려준다(작가 약관 제2조의2 제6항): 고객 채팅에 안내하고, 못 돌려받았으면 고객이 신고한다.
     */
    public function artistCancel(int $viewer, int $id, array $input): array
    {
        $note = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($note) < 2 || mb_strlen($note) > 300) $this->fail(422, 'INVALID_BOOKING', '취소 사유를 2~300자로 적어주세요.');
        // 사유 종류(디자인 4-09 칩): 부상 · 질병 · 개인 사정 · 상점 사정 · 기타 → 「[종류] 내용」으로 남긴다
        $kind = trim((string) ($input['reason'] ?? ''));
        if ($kind !== '') {
            if (!in_array($kind, ['부상 · 질병', '개인 사정', '상점 사정', '기타'], true)) $this->fail(422, 'INVALID_BOOKING', '취소 사유 종류를 골라주세요.');
            $note = "[{$kind}] {$note}";
        }
        return $this->mutate($viewer, $id, 'artist', function ($b) use ($viewer, $note) {
            if (!in_array($b->status, self::HOLDING, true)) $this->fail(409, 'BOOKING_STATE', '확정된 예약만 취소할 수 있어요. 확정 전 요청은 거절해 주세요.');
            // 노쇼 신고 · 「시술 받았어요」 확인이 진행 중이면 그 결과를 기다린다(예약 행은 mutate 가 잠근 상태)
            if (app(BookingCases::class)->hasOpen((int) $b->id, ['noshow', 'done_claim'])) {
                $this->fail(409, 'BOOKING_STATE', '노쇼 신고나 시술 완료 확인이 진행 중인 예약은 취소할 수 없어요.');
            }
            $this->update($b, ['status' => 'cancelled', 'cancel_reason' => 'artist', 'cancel_note' => $note, 'cancelled_by' => 'artist',
                'cancelled_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
            $deposit = (int) $b->deposit > 0
                ? "\n예약금 ".number_format((int) $b->deposit).'원은 작가가 직접 돌려줘요(작가 약관 제2조의2 제6항). 돌려받지 못했다면 채팅 메뉴의 작가 신고(예약금을 돌려주지 않아요)로 알려주세요.'
                : '';
            $this->message($b, $viewer, '작가가 예약을 취소했어요 · '.$this->label(Carbon::parse($b->starts_at))."\n사유: {$note}{$deposit}",
                'artist_cancelled', 'consulting');
        });
    }

    /**
     * 작가 제22조 작가 취소 집계: 최근 N일 동안 작가가 확정 뒤 취소한 직접 거래 예약 + 결제 예약 작가 취소.
     * 운영 철회로 정리된 예약(cancel_reason 없음)은 넣지 않는다.
     */
    public function artistCancelCount(int $artist, int $days = 90): int
    {
        $since = now()->subDays($days);
        $direct = $this->db()->table('starttoo_bookings')->where('artist_id', $artist)->where('cancelled_by', 'artist')
            ->where('cancel_reason', 'artist')->whereNotNull('confirmed_at')->where('cancelled_at', '>=', $since)->count();
        $paid = $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)->where('status', 'cancelled_artist')
            ->where('updated_at', '>=', $since)->count();
        return $direct + $paid;
    }

    /** 다른 서비스(BookingCases)에서 예약 대화방에 안내를 남길 때 */
    public function note(object $b, int $actor, string $body, string $event, ?string $caseStatus = null): void
    {
        $this->message($b, $actor, $body, $event, $caseStatus);
    }

    /** 운영 완료 처리(「시술 받았어요」 무응답 → 운영 큐): 작가 대신 완료 */
    public function completeByOperator(int $id): void
    {
        $this->db()->transaction(function () use ($id) {
            $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
            if (!$b || !in_array($b->status, self::HOLDING, true)) throw new \InvalidArgumentException('확정된 예약만 완료 처리할 수 있어요.');
            $this->finish($b, (int) $b->customer_id);
        }, 3);
    }

    /** 운영 확정 취소(기획 F13): 진행 중인 예약을 운영이 취소한다. 작가 취소 집계(제22조)에는 넣지 않는다 */
    public function cancelByOperator(int $id, string $memo): void
    {
        $this->db()->transaction(function () use ($id, $memo) {
            $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
            if (!$b || !in_array($b->status, self::ACTIVE, true)) throw new \InvalidArgumentException('진행 중인 예약만 취소할 수 있어요.');
            $this->update($b, ['status' => 'cancelled', 'cancelled_by' => 'operator', 'cancel_note' => mb_substr($memo, 0, 300), 'cancelled_at' => now(),
                'change_starts_at' => null, 'change_by' => null]);
            // 안내 메시지는 양쪽에 보이고, 알림은 고객에게 간다(작가 이름으로 남김)
            $this->message($b, (int) $b->artist_id, '운영팀이 예약을 취소했어요 · '.$this->label(Carbon::parse($b->starts_at)).' · '.$memo, 'cancelled', 'closed');
        }, 3);
    }

    /** 운영 노쇼 취소: 노쇼로 끝난 예약을 확정 상태로 되돌린다(이후 시술 완료 · 「시술 받았어요」 가능) */
    public function revertNoShow(int $id, int $actor, string $memo): void
    {
        $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
        if (!$b || $b->status !== 'no_show') throw new \InvalidArgumentException('노쇼로 처리된 예약이 아니에요.');
        $this->update($b, ['status' => 'confirmed']);
        $this->message($b, $actor, '운영팀이 노쇼 처리를 취소했어요 · '.$memo, 'case_rejected');
    }

    /** 운영 노쇼 인정: 예약을 노쇼로 끝낸다(서비스 제40조 제2항 집계) */
    public function markNoShow(int $id, int $actor): void
    {
        $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
        if (!$b || !in_array($b->status, self::HOLDING, true)) return;
        $this->update($b, ['status' => 'no_show', 'change_starts_at' => null, 'change_by' => null]);
        // 같은 예약의 「시술 받았어요」 확인 건은 노쇼 인정으로 닫는다
        $this->db()->table('starttoo_booking_cases')->where('booking_id', $b->id)->where('kind', 'done_claim')->whereIn('status', ['waiting', 'escalated'])
            ->update(['status' => 'rejected', 'decided_at' => now(), 'decision_memo' => '노쇼 인정으로 종료', 'updated_at' => now()]);
        $this->message($b, $actor, '고객 노쇼로 처리됐어요 · '.$this->label(Carbon::parse($b->starts_at)), 'no_show', 'closed');
    }

    /** 4-06 확정. 같은 시간의 다른 요청은 자동 거절된다. */
    public function confirm(int $viewer, int $id): array
    {
        return $this->mutate($viewer, $id, 'artist', function ($b) use ($viewer) {
            if ($b->status !== 'pending') $this->fail(409, 'BOOKING_STATE', '확정 대기 중인 요청만 확정할 수 있어요.');
            $at = Carbon::parse($b->starts_at);
            if ($at->isPast()) $this->fail(409, 'BOOKING_STATE', '이미 지난 시간이에요. 고객과 일정을 다시 정해주세요.');
            $this->hold($b, $at, $viewer, '예약이 확정됐어요 · '.$this->label($at));
        });
    }

    /** 확정 대기 → 확정(그 시간을 잡고, 같은 시간의 다른 확정 대기 요청은 자동 거절) */
    private function hold(object $b, Carbon $at, int $actor, string $body): void
    {
        $this->assertHoldFree($b, $at);
        $this->update($b, ['status' => 'confirmed', 'starts_at' => $at, 'confirmed_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
        $this->message($b, $actor, $body, 'confirmed', 'booked', $this->whenPayload($b, $at));
        foreach ($this->db()->table('starttoo_bookings')->where('artist_id', $b->artist_id)->where('status', 'pending')->where('starts_at', $at)
            ->where('id', '<>', $b->id)->lockForUpdate()->get() as $other) {
            $this->update($other, ['status' => 'rejected', 'reject_reason' => 'slot_taken', 'cancelled_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
            $this->message($other, $actor, '요청한 시간에 다른 예약이 확정돼 예약 요청이 거절됐어요. 다른 시간으로 다시 요청해주세요.', 'rejected');
        }
    }

    /**
     * 일정 조율: 작가가 다른 시간을 제안(확정 대기 · 확정 예약). 고객이 수락하면 그 시간으로 확정된다.
     * 고객의 변경 횟수 · 무료 기간 규정과 상관없다.
     */
    public function propose(int $viewer, int $id, array $input): array
    {
        $at = $this->parseSlot($input);
        // 12-17 결정: 작가 제안(요청 대안 · 확정 뒤 변경 제안 모두)은 지금부터 공통 마감(24시간) 뒤 시각만. 앱 시각 선택(propose_cutoff_hours)과 같은 값
        $hours = $this->cutoffHours();
        if ($at->lt(now()->addHours($hours))) $this->fail(422, 'BOOKING_PROPOSE_TOO_SOON', "제안은 지금부터 {$hours}시간 뒤 시간만 고를 수 있어요.");
        return $this->mutate($viewer, $id, 'artist', function ($b) use ($viewer, $at) {
            if (!in_array($b->status, ['pending', 'confirmed'], true)) $this->fail(409, 'BOOKING_STATE', '확정 대기 · 확정 예약만 일정을 조율할 수 있어요.');
            if ($b->change_starts_at) $this->fail(409, 'BOOKING_STATE', '이미 응답을 기다리는 일정 제안이 있어요.');
            if ($at->equalTo(Carbon::parse($b->starts_at))) $this->fail(422, 'INVALID_BOOKING', '지금 예약과 다른 시간을 골라주세요.');
            $this->assertSlot((int) $b->artist_id, $at, (int) $b->id);
            $this->update($b, ['status' => $b->status === 'confirmed' ? 'change_requested' : 'pending', 'change_starts_at' => $at, 'change_by' => 'artist']);
            $this->message($b, $viewer, '작가가 다른 시간을 제안했어요 · '.$this->label(Carbon::parse($b->starts_at)).' → '.$this->label($at), 'change_proposed', null,
                $this->whenPayload($b, $at, true));
        });
    }

    public function reject(int $viewer, int $id): array
    {
        return $this->mutate($viewer, $id, 'artist', function ($b) use ($viewer) {
            if ($b->status !== 'pending') $this->fail(409, 'BOOKING_STATE', '확정 대기 중인 요청만 거절할 수 있어요.');
            $this->update($b, ['status' => 'rejected', 'reject_reason' => 'artist', 'cancelled_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
            $this->message($b, $viewer, '예약 요청이 거절됐어요 · '.$this->label(Carbon::parse($b->starts_at)), 'rejected');
        });
    }

    /** 변경 요청(고객) · 일정 제안(작가)을 상대가 수락 */
    public function acceptChange(int $viewer, int $id): array
    {
        return $this->mutate($viewer, $id, 'any', function ($b) use ($viewer) {
            $this->assertResponder($b, $viewer);
            $at = Carbon::parse($b->change_starts_at);
            if ($at->isPast()) $this->fail(409, 'BOOKING_STATE', '제안된 시간이 이미 지났어요.');
            if (app(BookingCases::class)->underOperatorReview((int) $b->id)) $this->fail(409, 'BOOKING_CASE_REVIEW', BookingCases::REVIEW_MESSAGE);
            if ($b->status === 'pending') {
                // 작가 제안을 고객이 수락 → 그 시간으로 바로 확정
                $this->hold($b, $at, $viewer, '제안한 시간으로 예약이 확정됐어요 · '.$this->label($at));
                return;
            }
            $this->assertHoldFree($b, $at);
            $byCustomer = ($b->change_by ?? 'customer') === 'customer';
            $this->update($b, ['status' => 'confirmed', 'starts_at' => $at, 'change_starts_at' => null, 'change_by' => null,
                // 고객 변경 요청만 변경 횟수에 센다
                'change_count' => (int) $b->change_count + ($byCustomer ? 1 : 0)]);
            $this->message($b, $viewer, '예약 일정이 변경됐어요 · '.$this->label($at), 'change_accepted', null, $this->whenPayload($b, $at));
        });
    }

    public function rejectChange(int $viewer, int $id): array
    {
        return $this->mutate($viewer, $id, 'any', function ($b) use ($viewer) {
            $this->assertResponder($b, $viewer);
            $byArtist = $b->change_by === 'artist';
            $this->update($b, ['status' => $b->status === 'pending' ? 'pending' : 'confirmed', 'change_starts_at' => null, 'change_by' => null]);
            $this->message($b, $viewer, ($byArtist ? '제안한 시간이 거절됐어요. ' : '일정 변경 요청이 거절됐어요. ')
                .'기존 일정('.$this->label(Carbon::parse($b->starts_at)).')'.($b->status === 'pending' ? '으로 확정을 기다려요.' : '으로 진행해요.'), 'change_rejected');
        });
    }

    /** 변경 희망 시간에 응답할 사람: 고객 요청이면 작가, 작가 제안이면 고객 */
    private function assertResponder(object $b, int $viewer): void
    {
        if (!$b->change_starts_at || !in_array($b->status, ['pending', 'change_requested'], true)) $this->fail(409, 'BOOKING_STATE', '응답할 일정 변경이 없어요.');
        $responder = $b->change_by === 'artist' ? (int) $b->customer_id : (int) $b->artist_id;
        if ($responder !== $viewer) $this->fail(403, 'BOOKING_FORBIDDEN', '상대방이 응답할 일정이에요.');
    }

    /** 시술 완료(시작 시각이 지난 확정 예약). 상담 건이 완료로 닫힌다. */
    public function complete(int $viewer, int $id): array
    {
        return $this->mutate($viewer, $id, 'artist', function ($b) use ($viewer) {
            if (!in_array($b->status, self::HOLDING, true)) $this->fail(409, 'BOOKING_STATE', '확정된 예약만 완료할 수 있어요.');
            // 분쟁 접수 · 노쇼 운영 판정 중이면 판정 결과대로(작가가 먼저 완료하지 않는다)
            if (app(BookingCases::class)->underOperatorReview((int) $b->id)) $this->fail(409, 'BOOKING_CASE_REVIEW', BookingCases::REVIEW_MESSAGE);
            // 테스트용 설정(STARTTOO_BOOKING_COMPLETE_ANYTIME=true)이면 시술 시각 전에도 완료할 수 있다.
            if (!config('starttoo.booking_complete_anytime', false) && Carbon::parse($b->starts_at)->isFuture()) {
                $this->fail(409, 'BOOKING_STATE', '시술 시간이 지난 뒤에 완료할 수 있어요.');
            }
            $this->finish($b, $viewer);
        });
    }

    private function finish(object $b, int $actor): void
    {
        $this->update($b, ['status' => 'completed', 'completed_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
        $this->message($b, $actor, '시술이 완료됐어요. 이용해주셔서 감사해요!', 'completed', 'completed');
        // 「시술 받았어요」 요청이 있었으면 끝난 것으로
        $this->db()->table('starttoo_booking_cases')->where('booking_id', $b->id)->where('kind', 'done_claim')->whereIn('status', ['waiting', 'escalated'])
            ->update(['status' => 'completed', 'decided_at' => now(), 'updated_at' => now()]);
    }

    /**
     * 운영 콘솔 아티스트 자격 철회: 이 작가의 진행 중인 예약을 모두 정리한다.
     * 확정 대기 요청은 거절(closed), 확정 · 변경 요청은 「작가 취소」. 고객에게 채팅 안내 + 알림함 기록.
     * @return int 정리한 예약 수
     */
    public function cancelForRevokedArtist(int $artist): int
    {
        $count = 0;
        foreach ($this->db()->table('starttoo_bookings')->where('artist_id', $artist)->whereIn('status', self::ACTIVE)->pluck('id') as $id) {
            $this->db()->transaction(function () use ($id, $artist, &$count) {
                $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
                if (!$b || !in_array($b->status, self::ACTIVE, true)) return;
                $label = $this->label(Carbon::parse($b->starts_at));
                if ($b->status === 'pending') {
                    $this->update($b, ['status' => 'rejected', 'reject_reason' => 'closed', 'cancelled_at' => now()]);
                    $this->message($b, $artist, '작가 활동이 중단되어 예약 요청이 취소됐어요 · '.$label, 'rejected');
                } else {
                    $this->update($b, ['status' => 'cancelled', 'cancelled_by' => 'artist', 'cancelled_at' => now(), 'change_starts_at' => null, 'change_by' => null]);
                    $this->message($b, $artist, '작가 활동이 중단되어 예약이 취소됐어요 · '.$label, 'cancelled');
                }
                $count++;
            }, 3);
        }
        return $count;
    }

    /**
     * 스케줄러(매시): 시간이 지난 확정 대기 요청 → 만료.
     * 확정 예약은 자동 완료하지 않는다(12-15). 시술 시각이 지나면 작가가 「시술 완료」를 누를 때까지 「시술 완료 대기」.
     */
    public function sweep(): array
    {
        $expired = 0;
        foreach ($this->db()->table('starttoo_bookings')->where('status', 'pending')->where('starts_at', '<', now())
            ->where(fn ($q) => $q->whereNull('change_starts_at')->orWhere('change_starts_at', '<', now()))->pluck('id') as $id) {
            $this->db()->transaction(function () use ($id, &$expired) {
                $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
                if (!$b || $b->status !== 'pending') return;
                $this->update($b, ['status' => 'expired', 'cancelled_by' => 'system', 'cancelled_at' => now()]);
                $this->message($b, (int) $b->customer_id, '작가 확정 전에 예약 시간이 지나 요청이 만료됐어요.', 'expired');
                $expired++;
            }, 3);
        }
        return compact('expired');
    }

    // ── 조회 ─────────────────────────────────────

    /**
     * 4-03 내 예약(customer): tab upcoming · past · cancelled
     * 4-06 요청·상태(artist): filter action(처리 필요) · confirmed · cancelled · all
     */
    public function list(int $viewer, array $input): array
    {
        if (Validator::make($input, ['role' => ['required', Rule::in(['customer', 'artist'])],
            'tab' => ['nullable', Rule::in(['upcoming', 'past', 'cancelled', 'action', 'check', 'confirmed', 'all'])],
            'page' => ['nullable', 'integer', 'min:1']])->fails()) $this->fail(422, 'INVALID_BOOKING', '목록 조건을 확인해주세요.');
        $role = $input['role'];
        $tab = $input['tab'] ?? ($role === 'artist' ? 'action' : 'upcoming');
        if ($role === 'artist') $this->assertArtist($viewer);
        $page = (int) ($input['page'] ?? 1);
        $q = $this->scoped($viewer, $role, $tab);
        $now = now();
        match (true) {
            in_array($tab, ['upcoming', 'action', 'check', 'confirmed'], true) => $q->orderBy('starts_at'),
            // 「전체」: 앞으로 예약(가까운 순) → 지난 예약(최근 순)
            $tab === 'all' => $q->orderByRaw('starts_at < ?', [$now])->orderByRaw('case when starts_at >= ? then starts_at end', [$now])->orderByDesc('starts_at'),
            default => $q->orderByDesc('starts_at'),
        };
        $rows = $q->orderByDesc('id')->offset(($page - 1) * 20)->limit(21)->get();
        // 탭 숫자 = 그 탭 목록에 보이는 수: 직접 거래 예약 + 같은 탭의 결제 예약(앱이 한 목록에 함께 보여 준다)
        $rsv = app(Reservations::class);
        $counts = [];
        foreach ($role === 'artist' ? ['action', 'check', 'confirmed', 'cancelled', 'all'] : ['upcoming', 'past', 'cancelled'] as $t) {
            $counts[$t] = $this->scoped($viewer, $role, $t)->count() + $rsv->scoped($viewer, $role === 'artist', $t)->count();
        }
        return ['items' => $this->formatMany($rows->take(20), $viewer),
            'has_more' => $rows->count() > 20, 'page' => $page, 'counts' => $counts];
    }

    /** 이 예약에 진행 중인 확인 건(노쇼 · 「시술 받았어요」 등)이 있는지: whereExists 용(booking_cases.booking_id 인덱스) */
    private function openCase(): \Closure
    {
        return fn ($c) => $c->selectRaw('1')->from('starttoo_booking_cases as oc')->whereColumn('oc.booking_id', 'starttoo_bookings.id')
            ->whereIn('oc.status', BookingCases::OPEN);
    }

    private function scoped(int $viewer, string $role, string $tab)
    {
        $q = $this->db()->table('starttoo_bookings')->where($role === 'artist' ? 'artist_id' : 'customer_id', $viewer);
        match ($tab) {
            'upcoming' => $q->whereIn('status', self::ACTIVE),
            'past' => $q->where('status', 'completed'),
            'cancelled' => $q->whereIn('status', ['cancelled', 'rejected', 'expired', 'no_show']),
            // 작가가 처리할 것: 확정 대기 · 고객 변경 요청(작가가 낸 제안은 고객 응답 대기라 뺀다)
            'action' => $q->whereIn('status', ['pending', 'change_requested'])
                ->where(fn ($w) => $w->whereNull('change_by')->orWhere('change_by', '<>', 'artist')),
            // 4-08 「확인 필요」: 처리할 요청 + 시술 시각이 지난 확정 예약(시술 완료 · 노쇼 신고 · 「시술 받았어요」 응답 · 노쇼 소명 대기)
            'check' => $q->where(fn ($w) => $w->where(fn ($a) => $a->whereIn('status', ['pending', 'change_requested'])
                    ->where(fn ($x) => $x->whereNull('change_by')->orWhere('change_by', '<>', 'artist')))
                ->orWhere(fn ($p) => $p->whereIn('status', self::HOLDING)->where('starts_at', '<=', now()))
                // 진행 중 확인 건이 있는 예약(시각과 상관없이)
                ->orWhere(fn ($p) => $p->whereIn('status', self::HOLDING)->whereExists($this->openCase()))),
            // 12-16 「예약 확정」: 시술 시각 전 · 진행 중 확인 건 없는 예약 확정만(「확인 필요」와 겹치지 않게)
            'confirmed' => $q->where('status', 'confirmed')->where('starts_at', '>', now())->whereNotExists($this->openCase()),
            default => null,
        };
        return $q;
    }

    public function detail(int $viewer, int $id): array
    {
        $b = $this->find($id);
        if (!$b || ((int) $b->customer_id !== $viewer && (int) $b->artist_id !== $viewer)) $this->fail(404, 'BOOKING_NOT_FOUND', '예약을 찾을 수 없어요.');
        return $this->format($b, $viewer);
    }

    /** 대화방 예약: pin=false 지금 상담 건 예약(「예약 요청」 버튼 상태) · pin=true 채팅방 상단 고정 바에 보일 예약 */
    public function forRoom(int $viewer, int $roomId, bool $pin = false): ?array
    {
        $room = $this->consult()->room($viewer, $roomId);
        // 「예약 요청」 중복 확인(pin=false): 지금 상담 건의 가장 최근 예약(서버 BOOKING_EXISTS 와 같은 기준)
        if (!$pin) {
            $b = $this->db()->table('starttoo_bookings')->where('case_id', $room->current_case_id)->orderByDesc('id')->first();
            return $b ? $this->format($b, $viewer) : null;
        }
        // 채팅방 상단 예약 바(pin=true): 채팅 목록 방 태그와 같은 기준
        return $this->pinnedForRooms($viewer, [$roomId])[$roomId] ?? null;
    }

    /**
     * 방마다 대표 예약(채팅방 상단 바 · 채팅 목록 방 태그). 같은 방(같은 고객 · 작가)에 예약이 여러 건일 수 있다 → 진행 중 우선:
     * 시술 전(가까운 순) → 시술 완료 대기 → 확인 건 진행 중 → 가장 최근 예약.
     * 방 묶음 단위로 읽는다(예약 1번 + 확인 건 1번 + formatMany), 방마다 조회하지 않는다. 참여 확인은 부르는 쪽 몫.
     *
     * @param  int[]  $roomIds
     * @return array<int, array> 방 id → 예약(format)
     */
    public function pinnedForRooms(int $viewer, array $roomIds): array
    {
        if (!$roomIds) return [];
        $rows = $this->db()->table('starttoo_bookings')->whereIn('consultation_id', $roomIds)->orderByDesc('id')->get();
        if ($rows->isEmpty()) return [];
        $open = $this->db()->table('starttoo_booking_cases')->whereIn('booking_id', $rows->pluck('id'))
            ->whereIn('status', ['waiting', 'escalated', 'appeal', 'review'])->distinct()->pluck('booking_id')->map(fn ($v) => (int) $v)->flip();
        $now = now();
        $rank = function ($b) use ($open, $now) {
            $at = Carbon::parse($b->starts_at);
            if (in_array($b->status, self::ACTIVE, true) && $at->gte($now)) return [0, $at->timestamp];
            if (in_array($b->status, self::HOLDING, true)) return [1, -$at->timestamp];
            if ($open->has((int) $b->id)) return [2, -(int) $b->id];
            return [3, -(int) $b->id];
        };
        $picked = $rows->groupBy('consultation_id')->map(fn ($g) => $g->sort(fn ($x, $y) => $rank($x) <=> $rank($y))->first())->values();
        $out = [];
        foreach ($this->formatMany($picked, $viewer) as $i => $f) $out[(int) $picked[$i]->consultation_id] = $f;
        return $out;
    }

    /** 4-05 캘린더: 날짜별 확정·대기 수 + 휴무 */
    public function calendar(int $viewer, ?string $month): array
    {
        $this->assertArtist($viewer);
        $base = $this->availability($viewer, $month);
        $start = Carbon::createFromFormat('Y-m-d', $base['month'].'-01')->startOfDay();
        $days = [];
        foreach ($this->db()->table('starttoo_bookings')->where('artist_id', $viewer)->whereIn('status', [...self::ACTIVE, 'completed'])
            ->whereBetween('starts_at', [$start, $start->copy()->endOfMonth()])->get(['starts_at', 'status']) as $r) {
            $d = Carbon::parse($r->starts_at)->toDateString();
            $days[$d] ??= ['booked' => 0, 'pending' => 0];
            $days[$d]['booked']++;
            if (in_array($r->status, ['pending', 'change_requested'], true)) $days[$d]['pending']++;
        }
        return $base + ['days' => (object) $days];
    }

    /** 4-05 하루: 그날 예약(확정·대기·완료) + 빈 시간 */
    public function day(int $viewer, string $date): array
    {
        $this->assertArtist($viewer);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $this->fail(422, 'INVALID_BOOKING', '날짜를 확인해주세요.');
        $d = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
        $s = $this->settings($viewer);
        $closed = in_array($d->dayOfWeekIso, $s['closed_weekdays'], true)
            || $this->db()->table('starttoo_booking_closures')->where('user_id', $viewer)->where('date', $date)->exists();
        $rows = $this->db()->table('starttoo_bookings')->where('artist_id', $viewer)->whereIn('status', [...self::ACTIVE, 'completed'])
            ->whereBetween('starts_at', [$d, $d->copy()->endOfDay()])->orderBy('starts_at')->get();
        $held = $rows->filter(fn ($b) => in_array($b->status, [...self::HOLDING, 'completed'], true))->map(fn ($b) => Carbon::parse($b->starts_at)->format('H:i'))->all();
        $open = $closed || $d->lessThan(today()->addDay()) ? [] : array_values(array_diff($s['start_times'], $held));
        return ['date' => $date, 'closed' => $closed, 'bookings' => $this->formatMany($rows, $viewer), 'open_times' => $open];
    }

    /** 새 결제 예약 중 이번 달 예약 수에 넣는 상태 */
    private const RSV_MONTH = ['confirmed', 'no_show_pending', 'performed', 'completed'];

    /** 새 결제 예약 중 MY 「다가오는 예약」에 넣는 상태 */
    private const RSV_UPCOMING = ['awaiting_deposit', 'confirmed', 'no_show_pending', 'performed'];

    /**
     * 스튜디오 대시보드: 처리 필요 수 · 이번 달 예약 수 · 처리 필요 3건.
     * 예전 예약(starttoo_bookings)과 새 결제 예약(starttoo_rsv_reservations)을 합친다. 항목의 kind 로 앱이 상세 화면을 고른다
     */
    public function dashboard(int $artist): array
    {
        $month = [today()->startOfMonth(), today()->endOfMonth()];
        // 「처리 필요」 = 예약 화면 「확인 필요」 탭과 같은 조건 · 같은 숫자(처리할 요청 + 시술 시각이 지난 확정 예약)
        $old = $this->scoped($artist, 'artist', 'check');
        $new = app(Reservations::class)->scoped($artist, true, 'check');
        // 처리할 예약: 관련 행을 묶어 한 번에(formatMany), 같은 질의를 다시 만들지 않고 위 $old · $new 를 복사해 쓴다
        $pending = collect($this->formatMany((clone $old)->orderBy('starts_at')->limit(3)->get(), $artist))->map(fn ($b) => $b + ['kind' => 'booking'])
            ->merge((clone $new)->orderBy('starts_at')->limit(3)->get()->map(fn ($r) => $this->rsvItem($r, $artist)))
            ->sortBy('starts_at')->take(3)->values()->all();
        return [
            'action' => $old->count() + $new->count(),
            'month_bookings' => $this->db()->table('starttoo_bookings')->where('artist_id', $artist)->whereIn('status', ['confirmed', 'change_requested', 'completed'])
                ->whereBetween('starts_at', $month)->count()
                + $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)->whereIn('status', self::RSV_MONTH)
                    ->whereBetween('starts_at', $month)->count(),
            'month' => (int) today()->month,
            'pending' => $pending,
        ];
    }

    /** MY 「다가오는 예약」: 오늘 이후 진행 중 예약을 가까운 순으로 최대 3건(예전 예약 + 새 결제 예약) */
    public function upcoming(int $viewer, int $limit = 3): array
    {
        // 고객으로 예약한 것 + 작가로 받은 시술 예약을 함께, 시술일 가까운 순
        $mine = fn ($q) => $q->where('customer_id', $viewer)->orWhere('artist_id', $viewer);
        $old = collect($this->formatMany($this->db()->table('starttoo_bookings')->where($mine)->whereIn('status', self::ACTIVE)
            ->where('starts_at', '>=', today())->orderBy('starts_at')->limit($limit)->get(), $viewer))
            ->map(fn ($b) => $b + ['kind' => 'booking']);
        $new = $this->db()->table('starttoo_rsv_reservations')->where($mine)->whereIn('status', self::RSV_UPCOMING)
            ->where('starts_at', '>=', today())->orderBy('starts_at')->limit($limit)->get()
            ->map(fn ($r) => $this->rsvItem($r, $viewer));
        return collect($old)->merge($new)->sortBy('starts_at')->take($limit)->values()->all();
    }

    /** 새 결제 예약을 대시보드 · MY 목록 항목 모양(예전 예약과 같은 키)으로. kind=reservation 이면 앱은 예약 상세(rsvDetail)로 간다 */
    private function rsvItem(object $r, int $viewer): array
    {
        $asArtist = (int) $r->artist_id === $viewer;
        $otherId = $asArtist ? (int) $r->customer_id : (int) $r->artist_id;
        $other = $this->db()->table('starttoo_users')->where('id', $otherId)->first(['nickname', 'avatar_path', 'status']);
        $withdrawn = ($other->status ?? null) === 'withdrawn';
        $quote = $r->quote_id ? $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->first(['subject', 'consultation_id']) : null;
        $shop = $this->db()->table('starttoo_shops')->where('user_id', $r->artist_id)->first(['studio_name', 'region']);
        $regions = collect(app(Profiles::class)->options()['regions'])->pluck('label', 'id');
        return [
            'kind' => 'reservation', 'id' => (int) $r->id, 'role' => $asArtist ? 'artist' : 'customer', 'status' => $r->status,
            'status_label' => app(ReservationStates::class)->label($r->status),
            'starts_at' => Carbon::parse($r->starts_at)->toIso8601String(),
            'change_starts_at' => $r->change_starts_at ? Carbon::parse($r->change_starts_at)->toIso8601String() : null,
            'change_by' => $r->change_starts_at ? $r->change_by : null,
            'subject' => trim((string) ($quote->subject ?? '')) . ($r->session_no && $r->pay_type === 'box' ? " · {$r->session_no}회차" : ''),
            'total' => (int) $r->total, 'deposit' => (int) $r->deposit,
            'artist_id' => (int) $r->artist_id, 'consultation_id' => (int) ($quote->consultation_id ?? 0), 'quote_id' => (int) ($r->quote_id ?? 0),
            'other' => ['id' => $otherId, 'nickname' => $withdrawn ? '탈퇴한 회원' : ($other->nickname ?? ''),
                'avatar_url' => $withdrawn ? null : app(MediaUrls::class)->url($other->avatar_path ?? null, 300)],
            'shop' => ['studio_name' => $shop->studio_name ?? null, 'region_label' => $shop && $shop->region ? ($regions[$shop->region] ?? null) : null],
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ];
    }

    // ── 내부 ─────────────────────────────────────

    /** 잠금 → 권한(고객/작가) 확인 → 변경 → 갱신된 예약 반환 */
    private function mutate(int $viewer, int $id, string $who, callable $fn): array
    {
        $this->db()->transaction(function () use ($viewer, $id, $who, $fn) {
            $b = $this->db()->table('starttoo_bookings')->where('id', $id)->first();
            if (!$b || ((int) $b->customer_id !== $viewer && (int) $b->artist_id !== $viewer)) $this->fail(404, 'BOOKING_NOT_FOUND', '예약을 찾을 수 없어요.');
            // 같은 작가의 시간 다툼을 막기 위해 작가 회원 줄을 먼저 잠근다.
            $this->db()->table('starttoo_users')->where('id', $b->artist_id)->lockForUpdate()->first();
            $b = $this->db()->table('starttoo_bookings')->where('id', $id)->lockForUpdate()->first();
            $mine = match ($who) { 'artist' => (int) $b->artist_id === $viewer, 'customer' => (int) $b->customer_id === $viewer, default => true };
            if (!$mine) $this->fail(403, 'BOOKING_FORBIDDEN', $who === 'artist' ? '아티스트만 처리할 수 있어요.' : '예약한 회원만 처리할 수 있어요.');
            $fn($b);
        }, 3);
        return $this->format($this->find($id), $viewer);
    }

    private function assertHoldFree(object $b, Carbon $at): void
    {
        if ($this->db()->table('starttoo_bookings')->where('artist_id', $b->artist_id)->whereIn('status', self::HOLDING)
            ->where('starts_at', $at)->where('id', '<>', $b->id)->exists()) {
            $this->fail(409, 'BOOKING_SLOT_TAKEN', '그 시간에는 이미 확정된 예약이 있어요.');
        }
    }

    private function update(object $b, array $values): void
    {
        $this->db()->table('starttoo_bookings')->where('id', $b->id)->update($values + ['updated_at' => now()]);
    }

    /** 채팅 예약 카드(3-03B)용: 일정 · (변경 전 일정) · 작업 요약 */
    private function whenPayload(object $b, Carbon $at, bool $withPrevious = false): array
    {
        return array_filter([
            'when' => $this->label($at),
            'previous_when' => $withPrevious ? $this->label(Carbon::parse($b->starts_at)) : null,
            'summary' => $this->summary($b->subject, $b->duration, (int) $b->case_id),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** 「블랙워크 뱀 · 팔뚝 · M · 약 5시간」(작업 대상 · 요청서 부위 · 크기 · 예상 소요) */
    private function summary(?string $subject, ?string $duration, int $caseId): ?string
    {
        $request = $this->db()->table('starttoo_consultation_requests')->where('case_id', $caseId)->orderBy('id')->first(['body_part', 'size']);
        $part = null;
        if ($request && $request->body_part) {
            $part = collect(app(Artworks::class)->options()['body_parts'])->pluck('label', 'id')[$request->body_part] ?? null;
        }
        $parts = array_values(array_filter([$subject, $part, $request->size ?? null, $duration], fn ($v) => is_string($v) && trim($v) !== ''));
        return $parts ? implode(' · ', array_map('trim', $parts)) : null;
    }

    private function message(object $b, int $actor, string $body, string $event, ?string $caseStatus = null, array $extra = []): void
    {
        $this->consult()->systemMessage((int) $b->consultation_id, $actor, $body, ['booking_id' => (int) $b->id, 'event' => $event] + $extra,
            (int) $b->case_id, $caseStatus);
        // 알림함 「예약 · 상담」에 남긴다(상대에게). 푸시는 위 채팅 메시지 푸시가 이미 가서 보내지 않는다.
        $customer = (int) $b->customer_id;
        $artist = (int) $b->artist_id;
        $pairs = $actor === $customer ? [[$artist, $customer]] : ($actor === $artist ? [[$customer, $artist]] : [[$customer, $artist], [$artist, $customer]]);
        foreach ($pairs as [$to, $from]) {
            try {
                // variant = 이벤트(최대 16자), 같은 이벤트가 또 와도 따로 쌓이게 시각을 키에 더한다
                app(Notifications::class)->emit($to, $from, 'booking_event', 'booking', (string) $b->id, null, null,
                    mb_substr($event, 0, 20), false, now()->format('YmdHisu'));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * 시술 24시간 안으로 다가온 확정 예약에 리마인더(고객 · 작가 둘 다). 매시간 실행.
     * 같은 시작 시각에는 한 번만(variant = 시작 시각). 예약 시각이 바뀌면 다시 보낸다.
     */
    public function remind(): int
    {
        $sent = 0;
        $rows = $this->db()->table('starttoo_bookings')->where('status', 'confirmed')
            ->whereBetween('starts_at', [now(), now()->addDay()])->get();
        foreach ($rows as $b) {
            $at = Carbon::parse($b->starts_at)->format('Y-m-d H:i');
            foreach ([[(int) $b->customer_id, (int) $b->artist_id], [(int) $b->artist_id, (int) $b->customer_id]] as [$to, $from]) {
                try {
                    app(Notifications::class)->emit($to, $from, 'booking_remind', 'booking', (string) $b->id, null, null, $at);
                    $sent++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        return $sent;
    }

    private function find(int $id): ?object
    {
        return $this->db()->table('starttoo_bookings')->where('id', $id)->first();
    }

    /** 12.12 (토) 13:00 */
    private function label(Carbon $at): string
    {
        return $at->format('n.j').' ('.self::WEEKDAYS[$at->dayOfWeekIso].') '.$at->format('H:i');
    }

    private function assertArtist(int $viewer): void
    {
        if ($this->db()->table('starttoo_users')->where('id', $viewer)->value('artist_status') !== 'approved') {
            $this->fail(403, 'ARTIST_REQUIRED', '아티스트 승인 후 이용할 수 있어요.');
        }
    }

    /** 목록용: 확인 건 · 상대 · 상점 · 상담 요청 · 사진 · 리뷰 · 견적 조건을 한 번에 읽어 예약마다 조회하지 않는다 */
    private function formatMany($rows, int $viewer): array
    {
        $rows = collect($rows);
        $cases = app(BookingCases::class)->casesFor($rows->pluck('id')->all());
        $ctx = $this->formatContext($rows);
        return $rows->map(fn ($b) => $this->format($b, $viewer, $cases->get($b->id, collect()), $ctx))->values()->all();
    }

    /** format 에 필요한 관련 행을 예약 묶음 단위로 모은다(한 건이면 한 건짜리 묶음) */
    private function formatContext(\Illuminate\Support\Collection $rows): array
    {
        $users = $rows->flatMap(fn ($b) => [(int) $b->customer_id, (int) $b->artist_id])->unique()->values()->all();
        $artists = $rows->pluck('artist_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $caseIds = $rows->pluck('case_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        // 상담 건마다 첫 상담 요청
        $requests = $caseIds ? $this->db()->table('starttoo_consultation_requests')
            ->whereIn('id', fn ($q) => $q->from('starttoo_consultation_requests')->selectRaw('min(id)')->whereIn('case_id', $caseIds)->groupBy('case_id'))
            ->get()->keyBy('case_id') : collect();
        $artworks = $requests->pluck('artwork_id')->filter()->unique()->values()->all();
        // 작품마다 첫 사진(position 순)
        $images = $artworks ? $this->db()->table('starttoo_artwork_images')->whereIn('artwork_id', $artworks)->orderBy('position')->orderBy('id')
            ->get(['artwork_id', 'path'])->groupBy('artwork_id')->map(fn ($g) => $g->first()->path) : collect();
        $completed = $rows->where('status', 'completed')->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
        $quoteIds = $rows->pluck('quote_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        return [
            'users' => $this->db()->table('starttoo_users')->whereIn('id', $users)->get(['id', 'nickname', 'avatar_path', 'status'])->keyBy('id'),
            'shops' => $this->db()->table('starttoo_shops')->whereIn('user_id', $artists)->get(['user_id', 'studio_name', 'region', 'address'])->keyBy('user_id'),
            'requests' => $requests, 'images' => $images,
            // Phase 5 인증 리뷰: 예약당 한 건
            'reviews' => $completed ? $this->db()->table('starttoo_reviews')->whereIn('booking_id', $completed)->pluck('id', 'booking_id') : collect(),
            'quotes' => $quoteIds ? $this->db()->table('starttoo_quotes')->whereIn('id', $quoteIds)
                ->get(['id', 'cancel_terms', 'deposit_method', 'deposit_method_note'])->keyBy('id') : collect(),
            'regions' => collect(app(Profiles::class)->options()['regions'])->pluck('label', 'id'),
            'parts' => collect(app(Artworks::class)->options()['body_parts'])->pluck('label', 'id'),
        ];
    }

    public function format(object $b, int $viewer, ?\Illuminate\Support\Collection $cases = null, ?array $ctx = null): array
    {
        $ctx ??= $this->formatContext(collect([$b]));
        $asArtist = (int) $b->artist_id === $viewer;
        $otherId = $asArtist ? (int) $b->customer_id : (int) $b->artist_id;
        $other = $ctx['users'][$otherId] ?? null;
        $shop = $ctx['shops'][(int) $b->artist_id] ?? null;
        $regions = $ctx['regions'];
        $request = $ctx['requests'][(int) $b->case_id] ?? null;
        $image = $request && $request->artwork_id ? ($ctx['images'][$request->artwork_id] ?? null) : null;
        $at = Carbon::parse($b->starts_at);
        $withdrawn = ($other->status ?? null) === 'withdrawn';
        $active = in_array($b->status, self::ACTIVE, true);
        $freeDays = max(self::MIN_FREE_DAYS, (int) ($b->free_days ?? self::FREE_DAYS));
        // 고객 변경 · 취소 마감을 지났는지(한 번만 계산해 can_change · can_cancel · change_closed 가 같이 쓴다)
        $closed = $this->customerCutoffPassed($b);
        $maxChanges = (int) ($b->max_changes ?? self::MAX_CHANGES);
        $parts = $ctx['parts'];
        // Phase 5 인증 리뷰: 시술 완료 예약의 고객만 쓸 수 있고 예약당 한 건
        $reviewId = $b->status === 'completed' && isset($ctx['reviews'][(int) $b->id]) ? (int) $ctx['reviews'][(int) $b->id] : null;
        // 직접 거래 확인 건(「시술 받았어요」 · 노쇼 신고 · 예약금 미반환 신고)과 지금 할 수 있는 것
        $caseFlags = app(BookingCases::class)->forBooking($b, $asArtist, $cases);
        return [
            'review_id' => $reviewId,
            'can_review' => !$asArtist && $b->status === 'completed' && $reviewId === null,
            'id' => (int) $b->id, 'role' => $asArtist ? 'artist' : 'customer', 'status' => $b->status,
            'starts_at' => $at->toIso8601String(), 'change_starts_at' => $b->change_starts_at ? Carbon::parse($b->change_starts_at)->toIso8601String() : null,
            'change_count' => (int) $b->change_count, 'free_days' => $freeDays, 'max_changes' => $maxChanges,
            // 변경 희망 시간을 낸 쪽(customer 변경 요청 · artist 일정 제안)과, 지금 보는 사람이 응답할 차례인지
            'change_by' => $b->change_starts_at ? ($b->change_by ?? 'customer') : null,
            'can_respond' => (bool) $b->change_starts_at && in_array($b->status, ['pending', 'change_requested'], true) && !$caseFlags['operator_review']
                && (($b->change_by ?? 'customer') === 'artist' ? !$asArtist : $asArtist),
            'can_propose' => $asArtist && in_array($b->status, ['pending', 'confirmed'], true) && !$b->change_starts_at && $at->isFuture(),
            // 12-16: 변경 · 취소 마감은 하나(change_cutoff_hours = 작가 기한 · 공통 24시간 중 긴 쪽). change() · cancel() 409 와 같은 계산
            'can_change' => !$asArtist && $b->status === 'confirmed' && (int) $b->change_count < $maxChanges && !$closed,
            // 확정 대기 「요청 취소」는 마감과 상관없이 언제나(시술 전)
            'can_cancel' => !$asArtist && $active && $at->isFuture() && !$closed,
            // 마감 ~ 시술 시각: 「변경 · 취소」를 꺼진 모양으로 두고 채팅 안내
            'change_closed' => !$asArtist && in_array($b->status, self::HOLDING, true) && $at->isFuture() && $closed,
            'change_cutoff_hours' => $this->changeCutoffHours($freeDays),
            // 12-16: 직접 거래 환불은 견적의 취소 · 환불 기준만 따른다 → 새 앱은 안 쓴다.
            // 이미 설치된 앱(필드가 없으면 true 로 보고 「(전액)」 표시)이 전액 환불을 말하지 않게 항상 false
            'free_cancel' => false,
            // 분쟁 접수 · 노쇼 운영 판정 중이면 판정 결과대로(complete 도 같은 기준으로 409)
            'can_complete' => $asArtist && in_array($b->status, self::HOLDING, true) && !$caseFlags['operator_review']
                && ($at->isPast() || config('starttoo.booking_complete_anytime', false)),
            // 시술 시각이 지난 확정 예약: 작가가 「시술 완료」를 누르기 전(자동 완료 없음)
            'awaiting_complete' => in_array($b->status, self::HOLDING, true) && $at->isPast(),
            // 작가의 확정 후 취소 가능 여부(can_artist_cancel)는 확인 건과 함께 forBooking 이 정한다 · 취소 사유
            'cancel_note' => $b->cancel_note ?? null,
            ...$caseFlags,
            'subject' => $b->subject, 'total' => (int) $b->total, 'deposit' => (int) $b->deposit, 'duration' => $b->duration,
            // 예약한 견적의 취소 · 환불 기준(기존 견적에는 없을 수 있다)
            ...$this->quoteTerms($ctx['quotes'][(int) $b->quote_id] ?? null),
            'body_part_label' => $request && $request->body_part ? ($parts[$request->body_part] ?? null) : null, 'size' => $request->size ?? null,
            'image_url' => app(MediaUrls::class)->url($image, 300),
            'artist_id' => (int) $b->artist_id, 'consultation_id' => (int) $b->consultation_id, 'case_id' => (int) $b->case_id, 'quote_id' => (int) $b->quote_id,
            'other' => ['id' => $otherId, 'nickname' => $withdrawn ? '탈퇴한 회원' : ($other->nickname ?? ''),
                'avatar_url' => $withdrawn ? null : app(MediaUrls::class)->url($other->avatar_path ?? null, 300)],
            'shop' => ['studio_name' => $shop->studio_name ?? null, 'region_label' => $shop && $shop->region ? ($regions[$shop->region] ?? null) : null,
                // 주소는 확정 이후 고객에게만
                'address' => !$asArtist && in_array($b->status, [...self::HOLDING, 'completed'], true) ? ($shop->address ?? null) : null],
            'cancel_reason' => $b->cancel_reason, 'cancel_reason_label' => $b->cancel_reason ? (self::CANCEL_REASONS[$b->cancel_reason] ?? null) : null,
            'cancelled_by' => $b->cancelled_by, 'reject_reason' => $b->reject_reason,
            'created_at' => Carbon::parse($b->created_at)->toIso8601String(),
            'confirmed_at' => $b->confirmed_at ? Carbon::parse($b->confirmed_at)->toIso8601String() : null,
            'completed_at' => $b->completed_at ? Carbon::parse($b->completed_at)->toIso8601String() : null,
            'cancelled_at' => $b->cancelled_at ? Carbon::parse($b->cancelled_at)->toIso8601String() : null,
        ];
    }

    /** 예약 상세에 보여 주는 견적 조건: 취소 · 환불 기준 · 예약금 받는 방법(이번 변경 전 견적은 없을 수 있다) */
    private function quoteTerms(?object $q): array
    {
        return [
            'cancel_terms' => $q->cancel_terms ?? null,
            'deposit_method_label' => Consultations::depositMethodLabel($q->deposit_method ?? null, $q->deposit_method_note ?? null),
        ];
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
