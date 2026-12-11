<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 예약 상태 전이 엔진(개발 플랜 Phase 0 · 기술검토 3장).
 * - 상태를 바꾸는 것은 사용자 행동 · 타이머 · 운영 조치뿐이고, 모두 아래 표(TRANSITIONS)를 거친다.
 * - 전이마다 rsv_events 에 (이전 · 다음 · 원인 · 처리자 · 시각)을 남긴다. 고치거나 지우지 않는다.
 * - 같은 예약에 요청이 동시에 오면 행 잠금으로 하나만 처리하고, 나머지는 「이미 처리된 요청」(409 ALREADY_HANDLED).
 * - 운영 조치는 OPERATOR_TRANSITIONS 만 허용하고 사유가 있는 조치 ID(admin_actions)가 있어야 한다.
 */
class ReservationStates
{
    public const STATUSES = [
        'awaiting_deposit' => '입금 대기',       // 가상계좌 발급 후 입금 전
        'confirmed' => '예약 확정',
        'performed' => '시술 완료 · 잔금 대기',
        'completed' => '완료',
        'no_show_pending' => '노쇼 처리 · 이의 대기',
        'no_show' => '노쇼',
        'balance_unpaid' => '잔금 미결제',
        'cancelled_customer' => '고객 취소',
        'cancelled_artist' => '작가 취소',
        'cancelled_admin' => '운영 취소',
        'expired' => '입금 기한 지남',
    ];

    /** 끝난 상태(이후 사용자 · 타이머 전이 없음) */
    public const TERMINAL = ['completed', 'no_show', 'balance_unpaid', 'cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired'];

    /** 사용자 행동 · 타이머 전이: from => [to => [허용 원인]] */
    private const TRANSITIONS = [
        'awaiting_deposit' => [
            'confirmed' => ['payment.paid'],
            'expired' => ['timer.va_expire'],
            'cancelled_customer' => ['customer.cancel'],
        ],
        'confirmed' => [
            'performed' => ['artist.perform'],
            'completed' => ['artist.perform_zero_balance'],
            'no_show_pending' => ['artist.no_show'],
            // 신분증 확인 불가는 고객 사유 취소(F04)
            'cancelled_customer' => ['customer.cancel', 'artist.id_check_failed'],
            'cancelled_artist' => ['artist.cancel'],
        ],
        'no_show_pending' => [
            'no_show' => ['timer.noshow_appeal'],
        ],
        'performed' => [
            'completed' => ['payment.paid'],
            'balance_unpaid' => ['timer.balance_due'],
        ],
    ];

    /** 운영 전이(예외 조치 M-ADJ-01): from => [to] — 조치 ID 필수 */
    private const OPERATOR_TRANSITIONS = [
        'awaiting_deposit' => ['cancelled_admin'],
        'confirmed' => ['cancelled_admin', 'cancelled_artist'],
        // 이의 인용 → 일정 재조정(확정 복구) · 작가 노쇼로 보고 전액 환불(작가 취소) · 운영 취소 / 기각
        'no_show_pending' => ['confirmed', 'no_show', 'cancelled_admin', 'cancelled_artist'],
        'no_show' => ['confirmed'],                          // 노쇼 → 예약 확정 복구(F14)
        'performed' => ['cancelled_admin'],
        'balance_unpaid' => ['performed'],                   // 잔금 재요청(새 기한)
    ];

    /** 상태에 들어갈 때 함께 찍는 시각 컬럼 */
    private const STAMPS = [
        'confirmed' => 'confirmed_at', 'performed' => 'performed_at', 'completed' => 'completed_at',
    ];

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function label(string $status): string { return self::STATUSES[$status] ?? $status; }

    public function allowed(string $from, string $to, string $cause, string $actorType): bool
    {
        if ($actorType === 'admin') return in_array($to, self::OPERATOR_TRANSITIONS[$from] ?? [], true);
        return in_array($cause, self::TRANSITIONS[$from][$to] ?? [], true);
    }

    /**
     * 상태를 바꾼다. $within 은 같은 트랜잭션 · 잠금 안에서 실행된다(타이머 등록 · 원장 기록 등).
     * 같은 요청이 두 번 오거나(이미 그 상태) 허용되지 않은 전이면 ALREADY_HANDLED 를 던진다.
     *
     * @param  array{actor_type:string, actor_id?:int|null, action_id?:int|null}  $by
     */
    public function transition(int $reservationId, string $to, string $cause, array $by, array $meta = [], ?callable $within = null): object
    {
        if (!isset(self::STATUSES[$to])) throw new \InvalidArgumentException("unknown status {$to}");
        $actorType = $by['actor_type'] ?? 'system';
        if (!in_array($actorType, ['customer', 'artist', 'admin', 'system'], true)) throw new \InvalidArgumentException('actor_type');
        if ($actorType === 'admin' && empty($by['action_id'])) throw new \InvalidArgumentException('운영 전이는 조치 ID가 필요해요.');

        return $this->db()->transaction(function () use ($reservationId, $to, $cause, $by, $actorType, $meta, $within) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if (!$r) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
            if (!$this->allowed($r->status, $to, $cause, $actorType)) {
                $this->fail(409, 'ALREADY_HANDLED', '이미 처리된 요청이에요.', ['status' => $r->status]);
            }
            $now = now();
            $update = ['status' => $to, 'lock_version' => $r->lock_version + 1, 'updated_at' => $now];
            if (isset(self::STAMPS[$to])) $update[self::STAMPS[$to]] = $now;
            if (in_array($to, self::TERMINAL, true)) $update['closed_at'] = $now;
            $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update($update);
            $this->db()->table('starttoo_rsv_events')->insert([
                'reservation_id' => $r->id, 'from_status' => $r->status, 'to_status' => $to, 'cause' => mb_substr($cause, 0, 40),
                'actor_type' => $actorType, 'actor_id' => $by['actor_id'] ?? null, 'action_id' => $by['action_id'] ?? null,
                'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, 'created_at' => $now,
            ]);
            $fresh = $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->first();
            // 박스페이 1회차가 확정 전후에 취소 · 만료 · 노쇼로 끝나면 작품도 끝난다(돈은 일반 취소 규칙으로)
            if ($r->project_id && (int) $r->session_no === 1 && in_array($to, self::TERMINAL, true) && $to !== 'completed') {
                $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->where('status', 'active')
                    ->update(['status' => 'terminated', 'terminated_at' => $now, 'terminate_reason' => mb_substr($cause, 0, 40), 'updated_at' => $now]);
            }
            // 시술 전에 끝난 예약(고객 · 작가 · 운영 취소, 입금 기한 지남, 자격 철회)은 상담 건을 「상담 중」으로 되돌린다.
            // 같은 방에서 견적 보내기 · 상담 종료 · 새 요청서가 다시 동작한다(기기 확인 2026-12-11)
            if (in_array($to, self::CANCELLED, true) && in_array($r->status, self::BEFORE_SERVICE, true)) {
                $this->reopenCase($fresh);
            }
            // 시술 뒤 끝난 예약(완료 · 노쇼 · 잔금 미결제)은 상담 건 · 방을 「완료」로. 박스페이는 작품이 끝났을 때만(진행 중이면 그대로)
            // 운영 복구(노쇼 → 확정, 잔금 미결제 → 잔금 대기)는 「예약 확정」으로 되돌린다(기기 확인 2026-12-11)
            if (in_array($to, self::FINISHED, true)) {
                $done = !$r->project_id || !$this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->where('status', 'active')->exists();
                if ($done) $this->completeCase($fresh);
            } elseif (in_array($r->status, self::FINISHED, true) && !in_array($to, self::TERMINAL, true)) {
                $this->caseStatus($fresh, 'completed', 'booked');
            }
            if ($within) $within($fresh, $r->status);
            return $fresh;
        }, 3);
    }

    /** 시술 전에 끝났다고 보는 상태 */
    public const CANCELLED = ['cancelled_customer', 'cancelled_artist', 'cancelled_admin', 'expired'];
    private const BEFORE_SERVICE = ['awaiting_deposit', 'confirmed', 'no_show_pending'];

    /** 시술 뒤 끝났다고 보는 상태(상담 건 「완료」) */
    public const FINISHED = ['completed', 'no_show', 'balance_unpaid'];

    /** 이 예약의 상담 건이 「예약 확정」이면 「상담 중」으로(종료된 건은 다시 열지 않는다) */
    private function reopenCase(object $r): void
    {
        $this->caseStatus($r, 'booked', 'consulting');
    }

    /** 이 예약의 상담 건이 「예약 확정」이면 「완료」로. 박스페이 작품 완성 · 해지(ReservationProjects)에서도 부른다 */
    public function completeCase(object $r): void
    {
        $this->caseStatus($r, 'booked', 'completed');
    }

    /** 예약 → 견적 → 상담 건. 건이 $from 이면 $to 로, 방은 그 건이 현재 건일 때만 같이 바꾼다 */
    private function caseStatus(object $r, string $from, string $to): void
    {
        if (!$r->quote_id) return;
        $q = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->first(['case_id', 'consultation_id']);
        if (!$q || !$q->case_id) return;
        $n = $this->db()->table('starttoo_consultation_cases')->where('id', $q->case_id)->where('status', $from)
            ->update(['status' => $to, 'updated_at' => now()]);
        if ($n) {
            $this->db()->table('starttoo_consultations')->where('id', $q->consultation_id)->where('current_case_id', $q->case_id)
                ->update(['status' => $to]);
        }
    }

    /** 처음 상태: 입금 대기(가상계좌) · 예약 확정(결제 승인 · 무료 리터치 승인 · 박스페이 다음 회차 예약) */
    public function create(array $row, string $cause, array $by, ?callable $within = null): object
    {
        $status = $row['status'] ?? 'confirmed';
        if (!in_array($status, ['awaiting_deposit', 'confirmed'], true)) throw new \InvalidArgumentException('처음 상태는 입금 대기 또는 예약 확정');
        return $this->db()->transaction(function () use ($row, $status, $cause, $by, $within) {
            $now = now();
            $id = $this->db()->table('starttoo_rsv_reservations')->insertGetId($row + [
                'status' => $status, 'confirmed_at' => $status === 'confirmed' ? $now : null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db()->table('starttoo_rsv_events')->insert([
                'reservation_id' => $id, 'from_status' => null, 'to_status' => $status, 'cause' => mb_substr($cause, 0, 40),
                'actor_type' => $by['actor_type'] ?? 'system', 'actor_id' => $by['actor_id'] ?? null, 'action_id' => $by['action_id'] ?? null,
                'meta' => null, 'created_at' => $now,
            ]);
            $fresh = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
            if ($within) $within($fresh, null);
            return $fresh;
        }, 3);
    }

    /** 예약 상세 타임라인(관리자 · 분쟁 자료) */
    public function history(int $reservationId): array
    {
        return $this->db()->table('starttoo_rsv_events')->where('reservation_id', $reservationId)->orderBy('id')->get()
            ->map(fn ($e) => [
                'at' => $e->created_at, 'from' => $e->from_status ? $this->label($e->from_status) : null, 'to' => $this->label($e->to_status),
                'cause' => $e->cause, 'actor' => $e->actor_type, 'actor_id' => $e->actor_id, 'action_id' => $e->action_id,
            ])->all();
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
