<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 제한 · 노출 제한 알림이 알림함에 안 들어가던 문제(2026-12-16 기기 테스트).
 * - starttoo_notifications.target_type 16 → 24자: 「booking_restriction」(19자) · 「exposure_restriction」(20자)가 16자를 넘어
 *   알림 행 저장이 실패했고, BookingCases::noticeRestriction 이 오류를 기록만 하고 넘겨 알림이 빠졌다.
 * - 지금 「적용 예정」(소명 대기)인 제한 중 알림이 없는 건은 알림 행을 다시 넣는다(푸시는 보내지 않음).
 *   기기 테스트 더미 데이터(starttoo_test_seeds)로 만든 제한은 빼고 넣는다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_notifications', function (Blueprint $t) {
            $t->string('target_type', 24)->comment('대상 종류 artwork post user booking_restriction exposure_restriction 등')->change();
        });

        $db = DB::connection($this->getConnection());
        $q = $db->table('starttoo_booking_restrictions as r')->where('r.status', 'planned')
            ->whereNotExists(fn ($n) => $n->selectRaw('1')->from('starttoo_notifications as n')->where('n.kind', 'sanction')
                ->whereIn('n.target_type', ['booking_restriction', 'exposure_restriction'])->whereRaw('n.target_id = CAST(r.id AS CHAR)'));
        if (Schema::hasTable('starttoo_test_seeds')) {
            $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('starttoo_test_seeds as s')
                ->where('s.table_name', 'starttoo_booking_restrictions')->whereColumn('s.row_id', 'r.id'));
        }
        foreach ($q->get(['r.id', 'r.customer_id', 'r.kind', 'r.days', 'r.noshow_count', 'r.appeal_until']) as $r) {
            $due = $r->appeal_until ? \Illuminate\Support\Carbon::parse($r->appeal_until)->format('n.j H:i') : '';
            $booking = $r->kind === 'booking';
            $variant = $booking ? "booking_plan:{$r->days}:{$r->noshow_count}:{$due}" : "exposure_plan:{$r->noshow_count}:{$due}";
            $type = $booking ? 'booking_restriction' : 'exposure_restriction';
            $db->table('starttoo_notifications')->insert([
                'user_id' => $r->customer_id, 'actor_id' => $r->customer_id, 'kind' => 'sanction', 'target_type' => $type,
                'target_id' => (string) $r->id, 'variant' => $variant,
                'event_key' => hash('sha256', json_encode([$r->customer_id, 'sanction', $type, (string) $r->id, $variant, 'backfill-000098'], JSON_THROW_ON_ERROR)),
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // 넓힌 길이는 되돌리지 않는다(19 · 20자 대상 종류 행이 잘린다)
    }
};
