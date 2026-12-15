<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 직접 거래 3차(2026-12-15 결정 S1 · R8).
 * - starttoo_booking_restrictions: 고객 예약 제한 · 작가 노출 제한을 바로 걸지 않는다.
 *   운영자 「적용 예정」(planned) → 대상에게 사유 · 예정 · 소명 방법 알림 → 소명 기간(sanction.appeal_days) →
 *   운영자가 소명을 보고 「확정」(active) 또는 「철회」(withdrawn). 해제하면 lifted, 「적용 안 함」 기록은 none.
 *   kind: booking 고객 예약 제한(서비스 제40조) · exposure 작가 노출 제한(작가 제22조). customer_id = 대상 회원.
 * - starttoo_notifications.variant 20 → 40자: 「booking_plan:90:3:12.22 14:00」 같은 안내 variant가 20자를 넘는다.
 * - direct.noshow_appeal_days = 3(R8): 콘솔에 7이 저장돼 있어도 지금부터 3이 적용되게 새 행을 넣는다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_booking_restrictions', function (Blueprint $t) {
            $t->string('kind', 12)->default('booking')->after('customer_id')->comment('booking 고객 예약 제한 · exposure 작가 노출 제한');
            $t->string('status', 12)->default('active')->after('kind')->comment('planned 적용 예정(소명 대기) · active 적용 · withdrawn 철회 · lifted 해제 · none 적용 안 함');
            $t->timestamp('appeal_until')->nullable()->after('until')->comment('소명 기한(이 뒤에 운영자가 확정 · 철회)');
            $t->timestamp('confirmed_at')->nullable()->after('applied_by');
            $t->unsignedBigInteger('confirmed_by')->nullable()->after('confirmed_at');
            $t->string('confirm_memo', 500)->nullable()->after('confirmed_by')->comment('확정 · 철회 때 운영자 메모(소명 검토 내용)');
            $t->index(['kind', 'status']);
        });
        $db = DB::connection($this->getConnection());
        // 2차에서 만든 행: 적용 안 함(days 0) → none, 해제된 것 → lifted, 나머지는 적용 중
        $db->table('starttoo_booking_restrictions')->where('days', 0)->update(['status' => 'none']);
        $db->table('starttoo_booking_restrictions')->where('days', '>', 0)->whereNotNull('lifted_at')->update(['status' => 'lifted']);

        // S2 · 추가 결정: 미성년자 · 얼굴 사진 신고가 24시간 안에 처리되지 않으면 자동 숨김(작가 피드 · 홈 카드 · 새 견적만 막는다)
        Schema::table('starttoo_open_requests', function (Blueprint $t) {
            $t->boolean('hide_auto')->default(false)->after('hidden_at')->comment('신고 24시간 미처리 자동 숨김(고객의 예약 · 문의는 막지 않음)');
        });
        Schema::table('starttoo_reports', function (Blueprint $t) {
            $t->index(['target_type', 'status', 'reason'], 'reports_target_status_reason_idx');
        });

        Schema::table('starttoo_notifications', function (Blueprint $t) {
            $t->string('variant', 40)->nullable()
                ->comment('안내 알림 세부 종류: 아티스트 심사 submitted reviewing needs_changes approved rejected · 제재 booking_plan 등')->change();
        });

        $db->table('starttoo_rule_values')->insert([
            'key' => 'direct.noshow_appeal_days', 'value' => json_encode(3), 'effective_from' => now(),
            'reason' => '2026-12-15 결정 R8: 노쇼 소명 기한 신고 후 3일(배포 마이그레이션)', 'admin_id' => null, 'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('starttoo_open_requests', fn (Blueprint $t) => $t->dropColumn('hide_auto'));
        Schema::table('starttoo_reports', fn (Blueprint $t) => $t->dropIndex('reports_target_status_reason_idx'));
        Schema::table('starttoo_booking_restrictions', function (Blueprint $t) {
            $t->dropIndex(['kind', 'status']);
            $t->dropColumn(['kind', 'status', 'appeal_until', 'confirmed_at', 'confirmed_by', 'confirm_memo']);
        });
    }
};
