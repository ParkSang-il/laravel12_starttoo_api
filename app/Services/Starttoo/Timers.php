<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 만료 시각(due_at)을 가진 타이머(기술검토 3.1). 스케줄러가 1분마다 starttoo:timers 로 처리한다.
 * - 같은 타이머는 dedupe_key 로 한 번만 생긴다.
 * - 처리 전에 pending → running 으로 「집어 가서」 두 작업자가 같은 타이머를 동시에 처리하지 않는다.
 * - 처리기는 멱등이어야 한다: 이미 상태가 바뀌었으면(ALREADY_HANDLED) 성공으로 본다.
 * - 실패하면 5분 · 15분 · 1시간 뒤 다시, 5번 실패하면 failed(운영 대시보드 경보).
 */
class Timers
{
    /** kind => 처리 메서드(이 클래스의 handleX). Phase 0 은 상태 전이만, 금액 처리는 Phase 1~4 에서 붙인다 */
    public const HANDLERS = [
        'va_expire' => 'handleVaExpire',             // 가상계좌 입금 3시간
        'quote_expire' => 'handleQuoteExpire',       // 결제 예약 견적 24시간
        'noshow_appeal' => 'handleNoShowAppeal',     // 노쇼 이의 48시간
        'balance_due' => 'handleBalanceDue',         // 잔금 72시간
        'balance_remind' => 'handleBalanceRemind',   // 잔금 알림(다음 날 · 그다음 날 · 기한 2시간 전)
        'reschedule_due' => 'handleRescheduleDue',   // 일정 변경 요청 응답 24시간
        'refund_retry' => 'handleRefundRetry',       // 환불 재시도
        'box_session_confirm' => 'handleBoxSessionConfirm', // 박스페이 회차 확정 72시간
        'box_finish_confirm' => 'handleBoxFinishConfirm',   // 박스페이 작품 완성 확인 72시간
        'box_idle' => 'handleBoxIdle',               // 박스페이 미예약 80 · 90 · 104일
        'artist_revoke' => 'handleArtistRevoke',     // 아티스트 자격 철회 소명 기한 7일
        'selftest' => 'handleSelfTest',              // starttoo:phase0-check
    ];

    private const BACKOFF_MINUTES = [5, 15, 60, 180];
    private const MAX_ATTEMPTS = 5;

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function schedule(string $kind, string $subjectType, int $subjectId, Carbon $dueAt, array $payload = [], string $suffix = ''): void
    {
        if (!isset(self::HANDLERS[$kind])) throw new \InvalidArgumentException("unknown timer {$kind}");
        $key = "{$kind}:{$subjectType}:{$subjectId}".($suffix === '' ? '' : ":{$suffix}");
        $this->db()->table('starttoo_timers')->insertOrIgnore([
            'kind' => $kind, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'dedupe_key' => mb_substr($key, 0, 120),
            'due_at' => $dueAt, 'status' => 'pending', 'payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 기한 연장 · 일시 정지(타임제 이의 등) */
    public function reschedule(string $kind, string $subjectType, int $subjectId, Carbon $dueAt): int
    {
        return $this->db()->table('starttoo_timers')->where('kind', $kind)->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)->where('status', 'pending')->update(['due_at' => $dueAt, 'updated_at' => now()]);
    }

    public function cancel(string $kind, string $subjectType, int $subjectId): int
    {
        return $this->db()->table('starttoo_timers')->where('kind', $kind)->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /** 만료된 타이머를 처리한다. 반환: [done, failed] */
    public function runDue(int $limit = 200): array
    {
        $done = 0;
        $failed = 0;
        $ids = $this->db()->table('starttoo_timers')->where('status', 'pending')->where('due_at', '<=', now())
            ->orderBy('due_at')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $result = $this->process((int) $id);
            if ($result === true) $done++;
            elseif ($result === false) $failed++;
        }
        return [$done, $failed];
    }

    /** true 처리 · false 실패 · null 다른 작업자가 가져감 */
    public function process(int $id): ?bool
    {
        $claimed = $this->db()->table('starttoo_timers')->where('id', $id)->where('status', 'pending')
            ->update(['status' => 'running', 'attempts' => $this->db()->raw('attempts + 1'), 'updated_at' => now()]);
        if ($claimed !== 1) return null;
        $timer = $this->db()->table('starttoo_timers')->where('id', $id)->first();
        try {
            $method = self::HANDLERS[$timer->kind] ?? null;
            if ($method === null) throw new \RuntimeException("no handler {$timer->kind}");
            $this->{$method}($timer, $timer->payload ? json_decode($timer->payload, true) : []);
            $this->db()->table('starttoo_timers')->where('id', $id)
                ->update(['status' => 'done', 'processed_at' => now(), 'last_error' => null, 'updated_at' => now()]);
            return true;
        } catch (\Throwable $e) {
            $attempts = (int) $timer->attempts;
            $giveUp = $attempts >= self::MAX_ATTEMPTS;
            $wait = self::BACKOFF_MINUTES[min($attempts - 1, count(self::BACKOFF_MINUTES) - 1)] ?? 60;
            $this->db()->table('starttoo_timers')->where('id', $id)->update([
                'status' => $giveUp ? 'failed' : 'pending', 'due_at' => $giveUp ? $timer->due_at : now()->addMinutes($wait),
                'last_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now(),
            ]);
            Log::warning('starttoo timer failed', ['id' => $id, 'kind' => $timer->kind, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** 처리 실패 · 기한 넘긴 타이머(대시보드 경보) */
    public function alerts(): array
    {
        return [
            'failed' => $this->db()->table('starttoo_timers')->where('status', 'failed')->count(),
            'late' => $this->db()->table('starttoo_timers')->where('status', 'pending')->where('due_at', '<', now()->subMinutes(10))->count(),
        ];
    }

    // ── 처리기(멱등) ─────────────────────────────

    /** 상태 전이를 시도하고, 이미 다른 상태면 그대로 성공으로 본다 */
    private function transitionIdempotent(int $reservationId, string $to, string $cause, array $meta = []): void
    {
        try {
            app(ReservationStates::class)->transition($reservationId, $to, $cause, ['actor_type' => 'system'], $meta);
        } catch (HttpResponseException $e) {
            if ($e->getResponse()->getStatusCode() === 409) return;
            throw $e;
        }
    }

    private function handleVaExpire(object $timer, array $payload): void
    {
        // 예약 만료 + 결제 취소 표시 + 가상계좌 발급 취소 + 견적 다시 결제 가능(Reservations 안에서 멱등)
        app(Reservations::class)->onVaExpired((int) $timer->subject_id);
    }

    private function handleQuoteExpire(object $timer, array $payload): void
    {
        app(Reservations::class)->expireQuote((int) $timer->subject_id);
    }

    /** 노쇼 확정 + 예약금 위약금 정산 줄(이의가 들어와 있으면 운영 판정까지 대기) */
    private function handleNoShowAppeal(object $timer, array $payload): void
    {
        app(ReservationActions::class)->onNoShowFinal((int) $timer->subject_id);
    }

    /** 잔금 미결제 + 예약금 작가 정산 줄 */
    private function handleBalanceDue(object $timer, array $payload): void
    {
        app(ReservationActions::class)->onBalanceDue((int) $timer->subject_id);
    }

    private function handleBalanceRemind(object $timer, array $payload): void
    {
        app(ReservationActions::class)->onBalanceRemind((int) $timer->subject_id, (int) ($payload['n'] ?? 1));
    }

    private function handleRescheduleDue(object $timer, array $payload): void
    {
        app(ReservationActions::class)->onChangeExpired((int) $timer->subject_id);
    }

    private function handleBoxSessionConfirm(object $timer, array $payload): void
    {
        $this->db()->transaction(fn () => app(ReservationProjects::class)->confirmSession((int) $timer->subject_id, 'timer'), 3);
    }

    /** 72시간 안에 확인도 이의도 없으면 확인으로 봄(기획안 Q12). 이의가 들어와 있으면 판정을 기다린다 */
    private function handleBoxFinishConfirm(object $timer, array $payload): void
    {
        $this->db()->transaction(function () use ($timer) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $timer->subject_id)->lockForUpdate()->first();
            if (!$p || $p->status !== 'active' || !$p->finish_requested_at) return;
            $disputed = $this->db()->table('starttoo_rsv_appeals as a')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'a.reservation_id')
                ->where('r.project_id', $p->id)->where('a.kind', 'box_finish')->where('a.status', 'pending')->exists();
            if (!$disputed) app(ReservationProjects::class)->finalize($p, 'timer');
        }, 3);
    }

    private function handleBoxIdle(object $timer, array $payload): void
    {
        app(ReservationProjects::class)->onIdle((int) $timer->subject_id, (string) ($payload['stage'] ?? 'notice'));
    }

    private function handleRefundRetry(object $timer, array $payload): void
    {
        app(Refunds::class)->process((int) $timer->subject_id);
    }

    private function handleArtistRevoke(object $timer, array $payload): void
    {
        app(ArtistApplications::class)->executeRevoke((int) $timer->subject_id);
        // 처리 대기 숫자는 배지 계산 하나(오늘 할 일과 같은 숫자)
        \App\Support\AdminUi::forgetBadges();
    }

    private function handleSelfTest(object $timer, array $payload): void
    {
        $this->transitionIdempotent((int) $timer->subject_id, $payload['to'] ?? 'expired', 'timer.va_expire', ['selftest' => true]);
    }
}
