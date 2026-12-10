<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * 영업일 계산기 두 종류(개발 플랜 2026-12-10 개정, 서비스 제2조 · 작가 제12조 제3항).
 * - 서비스 영업일: 모든 날 − 운영자가 지정한 휴무일(kind=service). 고객 환불 · 판정 기한에 쓴다.
 * - 은행 영업일: 토 · 일 − 지정한 은행 휴일(kind=bank, 공휴일을 운영자가 넣는다). 작가 지급 · 계좌 환불에 쓴다.
 * 휴일을 새로 지정해도 이미 계산해 저장한 기한은 다시 계산하지 않는다(공통 규칙).
 */
class BusinessDays
{
    public const KINDS = ['service' => '서비스 휴무일', 'bank' => '은행 휴일'];

    /** kind => [Y-m-d => true] (요청 안 캐시) */
    private array $cache = [];

    private function db() { return app(ProjectDatabase::class)->database(); }

    private function holidays(string $kind): array
    {
        return $this->cache[$kind] ??= $this->db()->table('starttoo_holidays')->where('kind', $kind)
            ->pluck('day')->mapWithKeys(fn ($d) => [Carbon::parse($d)->format('Y-m-d') => true])->all();
    }

    public function isServiceDay(Carbon $day): bool
    {
        return !isset($this->holidays('service')[$day->copy()->timezone('Asia/Seoul')->format('Y-m-d')]);
    }

    public function isBankDay(Carbon $day): bool
    {
        $d = $day->copy()->timezone('Asia/Seoul');
        return !$d->isWeekend() && !isset($this->holidays('bank')[$d->format('Y-m-d')]);
    }

    /** $from 에서 서비스 영업일 $n 일 뒤의 같은 시각(휴무일은 건너뛴다). */
    public function addServiceDays(Carbon $from, int $n): Carbon
    {
        return $this->step($from, $n, fn (Carbon $d) => $this->isServiceDay($d));
    }

    /** $from 에서 은행 영업일 $n 일 뒤의 같은 시각. */
    public function addBankDays(Carbon $from, int $n): Carbon
    {
        return $this->step($from, $n, fn (Carbon $d) => $this->isBankDay($d));
    }

    /** 오늘 또는 다음 은행 영업일(지급 예정일 잡을 때) */
    public function nextBankDay(Carbon $from): Carbon
    {
        $d = $from->copy()->timezone('Asia/Seoul')->startOfDay();
        for ($i = 0; $i < 60 && !$this->isBankDay($d); $i++) $d->addDay();
        return $d;
    }

    private function step(Carbon $from, int $n, callable $isOpen): Carbon
    {
        $d = $from->copy()->timezone('Asia/Seoul');
        for ($counted = 0, $guard = 0; $counted < $n && $guard < 400; $guard++) {
            $d->addDay();
            if ($isOpen($d)) $counted++;
        }
        return $d;
    }

    // ── 콘솔 M-SYS-01 휴일 관리 ─────────────────────

    public function listing(int $year): array
    {
        return $this->db()->table('starttoo_holidays')->whereYear('day', $year)->orderBy('day')->get()
            ->map(fn ($h) => ['id' => (int) $h->id, 'day' => Carbon::parse($h->day)->format('Y-m-d'),
                'kind' => $h->kind, 'kind_label' => self::KINDS[$h->kind] ?? $h->kind, 'name' => $h->name])->all();
    }

    public function add(string $day, string $kind, ?string $name, ?object $admin): void
    {
        if (!isset(self::KINDS[$kind])) $this->fail('HOLIDAY_KIND', '휴일 종류를 골라 주세요.');
        try {
            $date = Carbon::createFromFormat('Y-m-d', $day, 'Asia/Seoul');
        } catch (\Throwable) {
            $this->fail('HOLIDAY_DAY', '날짜를 2026-12-25 형식으로 넣어 주세요.');
        }
        $this->db()->table('starttoo_holidays')->insertOrIgnore([
            'day' => $date->format('Y-m-d'), 'kind' => $kind, 'name' => $name ? mb_substr($name, 0, 50) : null,
            'admin_id' => $admin?->id, 'created_at' => now(),
        ]);
        $this->cache = [];
        app(AdminAudit::class)->record($admin, '설정', '휴일 지정', $date->format('Y-m-d').' '.self::KINDS[$kind], changes: ['name' => $name]);
    }

    public function remove(int $id, ?object $admin): void
    {
        $row = $this->db()->table('starttoo_holidays')->where('id', $id)->first();
        if (!$row) return;
        $this->db()->table('starttoo_holidays')->where('id', $id)->delete();
        $this->cache = [];
        app(AdminAudit::class)->record($admin, '설정', '휴일 해제', Carbon::parse($row->day)->format('Y-m-d').' '.(self::KINDS[$row->kind] ?? $row->kind));
    }

    private function fail(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], 422));
    }
}
