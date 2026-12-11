<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;

/**
 * 관리자 「기한 변경」(기획 F13 M-ADJ-01). 사유 · 감사 로그는 컨트롤러가 남긴다.
 * - 예약 시작 · 종료 시각 옮기기: 일정 변경 마감 · 노쇼 열림은 시작 시각에서 계산되므로 같이 움직이고,
 *   잔금 기한(balance_due_at)과 걸려 있는 예약 타이머도 같은 만큼 옮긴다
 * - 예약 작업(타이머)을 지금 바로 실행
 * - 박스페이: 마지막 시술일 · 미예약 알림 시각
 * 반환값은 감사 로그 changes(바뀌기 전 · 뒤)
 */
final class ReservationAdjust
{
    /** 지금 실행할 수 있는 작업: 키 => [타이머 종류, 대상(reservation · project), 박스 미예약 단계] */
    public const RUNNABLE = [
        'balance_due' => ['balance_due', 'reservation', null],
        'noshow_appeal' => ['noshow_appeal', 'reservation', null],
        'box_session_confirm' => ['box_session_confirm', 'reservation', null],
        'box_finish_confirm' => ['box_finish_confirm', 'project', null],
        'box_idle_notice' => ['box_idle', 'project', 'notice'],
        'box_idle_terminate' => ['box_idle', 'project', 'terminate'],
    ];

    /** 시작 시각을 옮길 때 같이 옮기는 예약 타이머 */
    private const SHIFT_TIMERS = ['balance_due', 'balance_remind', 'noshow_appeal', 'reschedule_due', 'box_session_confirm'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function moveSchedule(int $id, Carbon $start, ?Carbon $end): array
    {
        return $this->db()->transaction(function () use ($id, $start, $end) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->lockForUpdate()->first();
            if (!$r) throw new \InvalidArgumentException('예약을 찾을 수 없어요.');
            if (in_array($r->status, ReservationStates::TERMINAL, true)) throw new \InvalidArgumentException('끝난 예약은 시각을 바꿀 수 없어요.');
            $oldStart = Carbon::parse($r->starts_at);
            $delta = $oldStart->diffInSeconds($start, false);
            // 종료를 비우면 원래 소요 시간을 그대로 유지
            $end ??= $r->ends_at ? Carbon::parse($r->ends_at)->addSeconds($delta) : null;
            if ($end && $end->lte($start)) throw new \InvalidArgumentException('종료 시각은 시작 시각보다 늦어야 해요.');
            $update = ['starts_at' => $start, 'ends_at' => $end, 'updated_at' => now()];
            // 화면에 보이는 기한 칸도 타이머와 같이 옮긴다: 잔금 기한 · 일정 변경 응답 기한 · 회차 확정 기한
            foreach (['balance_due_at', 'change_due_at', 'session_confirm_due'] as $col) {
                if ($r->{$col} ?? null) $update[$col] = Carbon::parse($r->{$col})->addSeconds($delta);
            }
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update($update);

            $shifted = 0;
            foreach ($this->db()->table('starttoo_timers')->where('subject_type', 'reservation')->where('subject_id', $id)
                ->where('status', 'pending')->whereIn('kind', self::SHIFT_TIMERS)->get(['id', 'due_at']) as $t) {
                $this->db()->table('starttoo_timers')->where('id', $t->id)
                    ->update(['due_at' => Carbon::parse($t->due_at)->addSeconds($delta), 'updated_at' => now()]);
                $shifted++;
            }
            return [
                'before' => ['starts_at' => $oldStart->toIso8601String(), 'ends_at' => $r->ends_at ? Carbon::parse($r->ends_at)->toIso8601String() : null,
                    'balance_due_at' => $r->balance_due_at ? Carbon::parse($r->balance_due_at)->toIso8601String() : null,
                    'change_due_at' => $r->change_due_at ? Carbon::parse($r->change_due_at)->toIso8601String() : null],
                'after' => ['starts_at' => $start->toIso8601String(), 'ends_at' => $end?->toIso8601String(),
                    'balance_due_at' => isset($update['balance_due_at']) ? $update['balance_due_at']->toIso8601String() : null,
                    'change_due_at' => isset($update['change_due_at']) ? $update['change_due_at']->toIso8601String() : null],
                'shift_seconds' => $delta, 'timers_shifted' => $shifted,
            ];
        }, 3);
    }

    /** 예약 작업을 지금 실행. 걸려 있는 타이머가 있으면 그것을, 없으면 지금 시각으로 하나 걸고 바로 처리한다(처리기가 상태를 다시 확인한다) */
    public function runNow(int $id, string $job): array
    {
        if (!isset(self::RUNNABLE[$job])) throw new \InvalidArgumentException('알 수 없는 작업이에요.');
        [$kind, $subjectType, $stage] = self::RUNNABLE[$job];
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        if (!$r) throw new \InvalidArgumentException('예약을 찾을 수 없어요.');
        $subjectId = $subjectType === 'project' ? (int) $r->project_id : (int) $r->id;
        if (!$subjectId) throw new \InvalidArgumentException('박스페이 예약이 아니에요.');

        $q = $this->db()->table('starttoo_timers')->where('kind', $kind)->where('subject_type', $subjectType)->where('subject_id', $subjectId)->where('status', 'pending');
        if ($stage) $q->where('payload', 'like', '%"stage":"' . $stage . '"%');
        $timerId = $q->orderBy('due_at')->value('id');
        $before = $timerId ? (string) $this->db()->table('starttoo_timers')->where('id', $timerId)->value('due_at') : null;
        if ($timerId) {
            $this->db()->table('starttoo_timers')->where('id', $timerId)->update(['due_at' => now(), 'updated_at' => now()]);
        } else {
            $suffix = 'admin' . now()->timestamp;
            app(Timers::class)->schedule($kind, $subjectType, $subjectId, now(), $stage ? ['stage' => $stage] : [], $suffix);
            $timerId = $this->db()->table('starttoo_timers')->where('dedupe_key', mb_substr("{$kind}:{$subjectType}:{$subjectId}:{$suffix}", 0, 120))->value('id');
        }
        $ok = $timerId ? app(Timers::class)->process((int) $timerId) : null;
        $t = $timerId ? $this->db()->table('starttoo_timers')->where('id', $timerId)->first(['status', 'last_error']) : null;
        $after = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->value('status');
        return ['job' => $job, 'timer_id' => $timerId, 'timer_due_before' => $before, 'result' => $ok === true ? 'done' : ($ok === false ? 'failed' : 'skipped'),
            'error' => $t->last_error ?? null, 'status_before' => $r->status, 'status_after' => $after];
    }

    /** 박스페이: 마지막 시술일 · 미예약 알림 시각. 마지막 시술일을 바꾸면 미예약 타이머를 그 날 기준으로 다시 건다 */
    public function setProjectDates(int $id, ?Carbon $lastSession, ?Carbon $idleNotified, bool $clearNotified): array
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        if (!$r || !$r->project_id) throw new \InvalidArgumentException('박스페이 예약이 아니에요.');
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->first();
        if (!$p || $p->status !== 'active') throw new \InvalidArgumentException('진행 중인 박스페이가 아니에요.');
        // 화면에 지금 값이 채워져 오므로 분 단위로 같으면 바꾸지 않은 것으로 본다
        $same = fn (?Carbon $a, $b) => $a && $b && $a->format('YmdHi') === Carbon::parse($b)->format('YmdHi');
        if ($same($lastSession, $p->last_session_at)) $lastSession = null;
        if ($same($idleNotified, $p->idle_notified_at)) $idleNotified = null;
        $update = ['updated_at' => now()];
        if ($lastSession) $update['last_session_at'] = $lastSession;
        if ($idleNotified) $update['idle_notified_at'] = $idleNotified;
        elseif ($clearNotified) $update['idle_notified_at'] = null;
        if (count($update) === 1) throw new \InvalidArgumentException('바꿀 값을 입력해주세요.');
        $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update($update);
        if ($lastSession) app(ReservationProjects::class)->scheduleIdle((int) $p->id, $lastSession);
        return [
            'project_id' => (int) $p->id,
            'before' => ['last_session_at' => $p->last_session_at, 'idle_notified_at' => $p->idle_notified_at],
            'after' => ['last_session_at' => $lastSession?->toIso8601String() ?? $p->last_session_at,
                'idle_notified_at' => $idleNotified?->toIso8601String() ?? ($clearNotified ? null : $p->idle_notified_at)],
            'idle_timers_rescheduled' => (bool) $lastSession,
        ];
    }
}
