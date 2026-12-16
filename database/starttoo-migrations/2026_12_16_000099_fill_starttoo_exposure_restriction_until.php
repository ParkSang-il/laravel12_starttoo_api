<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 작가 노출 제한 기간(2026-12-16 결정): 운영자 확정 뒤 sanction.artist_cancel_limit_days(기본 30일)가 지나면 자동 해제.
 * 이미 적용 중인 노출 제한(until 없음)은 확정 시각 기준으로 until 을 채운다. 이미 지났으면 다음 매시 sweep 에서 풀린다.
 */
return new class extends Migration {
    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        // 콘솔에서 바꾼 값이 있으면 그 값(지금 적용 중인 최신 행), 없으면 기본 30일
        $row = $db->table('starttoo_rule_values')->where('key', 'sanction.artist_cancel_limit_days')
            ->where('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->value('value');
        $days = $row !== null ? (int) json_decode($row, true) : 30;
        if ($days < 1) $days = 30;
        foreach ($db->table('starttoo_booking_restrictions')->where('kind', 'exposure')->where('status', 'active')->whereNull('until')
            ->get(['id', 'confirmed_at', 'created_at']) as $r) {
            $from = Carbon::parse($r->confirmed_at ?? $r->created_at);
            $db->table('starttoo_booking_restrictions')->where('id', $r->id)->update(['until' => $from->addDays($days), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // 채운 기한은 되돌리지 않는다(기한 없는 노출 제한으로 돌아가면 자동 해제가 멈출 뿐)
    }
};
