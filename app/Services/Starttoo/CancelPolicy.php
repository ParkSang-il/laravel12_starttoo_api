<?php

namespace App\Services\Starttoo;

use Illuminate\Support\Carbon;

/**
 * 결제 예약 취소 규정 한 곳 계산(서비스 약관 제18조 · 전자상거래법 제17조).
 * 취소 규정 표(결제 전 견적 · 예약 확정 · 예약 상세 · 관리자)와 실제 취소 금액(ReservationActions::cancelQuote)이 같은 구간을 쓴다.
 *
 * - 청약철회 끝 W = min(확인서 + 철회 일수, 시술). 확인서를 아직 안 보냈으면 W = 시술(기간이 시작되지 않음 → 고객에게 유리하게)
 * - 전액 환불 끝 F = min(시술, max(W, 시술 − window1))
 * - 위약금 중간 구간 = [F, 시술 − window2) — 청약철회 끝 바로 뒤에 아주 짧게 생겨도 그대로 보여 주고 그대로 적용한다
 * - 늦은 구간 = [max(F, 시술 − window2), 시술)
 * 청약철회 기간 안에는 위약금 구간을 쓰지 않는다(F ≥ W).
 *
 * $rules 키: cancel.window1_hours · cancel.window2_hours · cancel.penalty_mid_pct · cancel.penalty_late_pct · cancel.withdrawal_days
 */
final class CancelPolicy
{
    public const KEYS = ['cancel.window1_hours', 'cancel.window2_hours', 'cancel.penalty_mid_pct', 'cancel.penalty_late_pct', 'cancel.withdrawal_days', 'noshow.open_minutes'];
    private const DEFAULTS = ['cancel.window1_hours' => 168, 'cancel.window2_hours' => 72, 'cancel.penalty_mid_pct' => 50, 'cancel.penalty_late_pct' => 100, 'cancel.withdrawal_days' => 7, 'noshow.open_minutes' => 30];
    /** 노쇼는 예약금 전액이 위약금(환불 0원). 청약철회 기간에도 표 마지막 줄에 항상 넣는다(2026-12-11 재검증) */
    public const NOSHOW_PCT = 100;

    /** 예약 rules_snapshot 값 우선, 없으면 지금 규칙값 */
    public static function rules(array $snapshot = []): array
    {
        $out = [];
        foreach (self::KEYS as $k) {
            $out[$k] = array_key_exists($k, $snapshot) ? (int) $snapshot[$k] : (int) (app(RuleValues::class)->int($k) ?: self::DEFAULTS[$k]);
        }
        return $out;
    }

    /** 청약철회 끝(시술을 넘지 않음). 확인서 전이면 시술 시각 */
    public static function withdrawalEnd(array $rules, Carbon $start, ?Carbon $receipt): Carbon
    {
        if (!$receipt) return $start->copy();
        $end = $receipt->copy()->addDays($rules['cancel.withdrawal_days']);
        return $end->lt($start) ? $end : $start->copy();
    }

    /**
     * 박스페이 시작하지 않은 회차의 청약철회 끝(서비스 약관 제26조 제1항): 확인서 + 7일. 시술 시각으로 자르지 않는다
     * (시작된 회차만 제한되고, 남은 회차는 이 기간 안이면 위약금 없이 철회). 확인서 전이면 null(기간이 아직 시작되지 않음 = 기간 안)
     */
    public static function boxWithdrawalEnd(array $rules, ?Carbon $receipt): ?Carbon
    {
        return $receipt ? $receipt->copy()->addDays($rules['cancel.withdrawal_days']) : null;
    }

    /**
     * 구간 목록(시간순). 각 구간: tier(free · mid · late), pct, from(첫 구간은 null), until
     * @return list<array{tier: string, pct: int, from: ?Carbon, until: Carbon}>
     */
    public static function segments(array $rules, Carbon $start, ?Carbon $receipt): array
    {
        $w = self::withdrawalEnd($rules, $start, $receipt);
        $f = $start->copy()->subHours($rules['cancel.window1_hours']);
        if ($f->lt($w)) $f = $w->copy();
        if ($f->gt($start)) $f = $start->copy();
        $m = $start->copy()->subHours($rules['cancel.window2_hours']);
        $out = [['tier' => 'free', 'pct' => 0, 'from' => null, 'until' => $f]];
        if ($m->gt($f)) $out[] = ['tier' => 'mid', 'pct' => $rules['cancel.penalty_mid_pct'], 'from' => $f->copy(), 'until' => $m];
        $lateFrom = $m->gt($f) ? $m->copy() : $f->copy();
        if ($start->gt($lateFrom)) $out[] = ['tier' => 'late', 'pct' => $rules['cancel.penalty_late_pct'], 'from' => $lateFrom, 'until' => $start->copy()];
        return $out;
    }

    /**
     * $at 에 취소하면 적용되는 구간: [tier, pct, changes_at]
     * tier: withdrawal(청약철회 기간) · free · mid · late. 청약철회 기간의 changes_at = min(청약철회 끝, 시술)
     */
    public static function tierAt(array $rules, Carbon $start, ?Carbon $receipt, Carbon $at): array
    {
        if (!$receipt) return ['withdrawal', 0, null];
        $w = self::withdrawalEnd($rules, $start, $receipt);
        if ($at->lt($w)) return ['withdrawal', 0, $w];
        foreach (self::segments($rules, $start, $receipt) as $s) {
            if ($at->lt($s['until'])) return [$s['tier'], $s['pct'], $s['tier'] === 'late' ? null : $s['until']];
        }
        return ['late', $rules['cancel.penalty_late_pct'], null];
    }

    /**
     * 화면용 취소 규정 표. 지금보다 지난 구간은 뺀다. 각 행 from · until · current(지금 적용 중)
     * withdrawal_until 은 시술 시각을 넘지 않는다.
     */
    public static function table(array $rules, Carbon $start, ?Carbon $receipt, ?Carbon $now = null): array
    {
        $now ??= now();
        $w = self::withdrawalEnd($rules, $start, $receipt);
        $w1Label = '시술 ' . intdiv($rules['cancel.window1_hours'], 24) . '일 전까지';
        $rows = [];
        foreach (self::segments($rules, $start, $receipt) as $s) {
            if ($s['until']->lte($now)) continue;
            $label = match ($s['tier']) {
                // 청약철회 끝이 시술 7일 전보다 늦으면 전액 환불 구간은 청약철회 끝까지
                'free' => $s['until']->equalTo($w) && $w->gt($start->copy()->subHours($rules['cancel.window1_hours'])) ? '청약철회 기간' : $w1Label,
                'mid' => '시술 ' . intdiv($rules['cancel.window2_hours'], 24) . '일 전까지',
                default => '그 이후',
            };
            $rows[] = [
                'tier' => $s['tier'], 'label' => $label, 'penalty_pct' => $s['pct'],
                'from' => $s['from']?->toIso8601String(), 'until' => $s['until']->toIso8601String(),
                'current' => ($s['from'] === null || $s['from']->lte($now)) && $now->lt($s['until']),
            ];
        }
        // 노쇼 줄: 시작 N분 뒤까지 방문하지 않으면 예약금 전액(규칙값 noshow.open_minutes). 청약철회 기간에도 항상 표시
        $openMin = $rules['noshow.open_minutes'];
        $rows[] = [
            'tier' => 'noshow', 'label' => "노쇼(시작 {$openMin}분 뒤까지 방문하지 않음)", 'penalty_pct' => self::NOSHOW_PCT,
            'from' => $start->copy()->addMinutes($openMin)->toIso8601String(), 'until' => null,
            'current' => false,
        ];
        $days = $rules['cancel.withdrawal_days'];
        return [
            'noshow_open_minutes' => $openMin,
            'withdrawal_days' => $days,
            'withdrawal_until' => $w->toIso8601String(),
            'rows' => $rows,
            'note' => "예약 확인서를 받은 날부터 {$days}일 안에는 시술 전이라면 위약금 없이 취소할 수 있어요(시술 시각까지).",
        ];
    }
}
