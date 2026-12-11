<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 · 결제 Phase 3: 박스페이 · 타임제 · 리터치(기획안 F02 결제 방식별 · F05).
 * - 견적: 결제 방식별 입력(박스페이 예상 회차 · 회차당 시간 / 타임제 시간당 단가 · 예상 시간 / 리터치 원래 시술)
 * - 박스페이 작품(rsv_projects)과 회차: 회차마다 예약 한 건(project_id · session_no), 회차분 금액 · 확정 상태
 * - 타임제: 실제 작업 시간 · 120% 초과분 동의 · 시간 이의(잔금 기한 정지)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_quotes', function (Blueprint $t) {
            $t->unsignedSmallInteger('planned_sessions')->nullable()->after('duration_minutes')->comment('박스페이 예상 회차');
            $t->unsignedInteger('hourly_rate')->nullable()->after('planned_sessions')->comment('타임제 시간당 단가');
            $t->unsignedSmallInteger('est_minutes')->nullable()->after('hourly_rate')->comment('타임제 예상 시간(분)');
            $t->unsignedBigInteger('parent_reservation_id')->nullable()->after('est_minutes')->comment('리터치 원래 시술');
            $t->boolean('retouch_free_fee')->default(false)->after('parent_reservation_id')->comment('리터치 수수료 0% 요건 충족');
            $t->unsignedBigInteger('project_id')->nullable()->after('retouch_free_fee')->comment('박스페이 다음 회차 견적이면 작품');
        });
        Schema::table('starttoo_rsv_reservations', function (Blueprint $t) {
            $t->unsignedSmallInteger('session_no')->nullable()->after('project_id')->comment('박스페이 회차');
            $t->unsignedInteger('session_amount')->nullable()->after('session_no')->comment('박스페이 회차분 정산 금액');
            $t->string('session_status', 16)->nullable()->after('session_amount')->comment('awaiting_confirm · confirmed · disputed');
            $t->timestamp('session_confirm_due')->nullable()->after('session_status');
            $t->unsignedInteger('hourly_rate')->nullable()->after('session_confirm_due');
            $t->unsignedSmallInteger('est_minutes')->nullable()->after('hourly_rate');
            $t->unsignedSmallInteger('actual_minutes')->nullable()->after('est_minutes')->comment('타임제 실제 작업 시간');
            $t->unsignedSmallInteger('over_minutes')->nullable()->after('actual_minutes')->comment('타임제 120% 초과분(고객 동의 전)');
            $t->timestamp('balance_paused_at')->nullable()->after('balance_due_at')->comment('시간 이의로 잔금 기한 정지');
        });
        Schema::table('starttoo_rsv_projects', function (Blueprint $t) {
            $t->unsignedBigInteger('quote_id')->nullable()->after('customer_id');
            $t->string('subject', 100)->nullable()->after('quote_id');
            $t->unsignedInteger('paid')->default(0)->after('total')->comment('결제 완료 금액(예약금 + 잔금)');
            $t->unsignedInteger('settled')->default(0)->after('paid')->comment('확정돼 정산 대상이 된 회차분 합계');
            $t->unsignedSmallInteger('session_minutes')->nullable()->after('planned_sessions');
            $t->unsignedSmallInteger('pending_sessions')->nullable()->after('session_minutes')->comment('예상 회차 감소 제안(고객 동의 전)');
            $t->timestamp('last_session_at')->nullable();
            $t->timestamp('idle_notified_at')->nullable()->comment('90일 미예약 알림');
            $t->timestamp('finish_requested_at')->nullable()->comment('작가 「작품 완성」 처리');
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('terminated_at')->nullable();
            $t->string('terminate_reason', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_rsv_projects', fn (Blueprint $t) => $t->dropColumn(['quote_id', 'subject', 'paid', 'settled', 'session_minutes',
            'pending_sessions', 'last_session_at', 'idle_notified_at', 'finish_requested_at', 'finished_at', 'terminated_at', 'terminate_reason']));
        Schema::table('starttoo_rsv_reservations', fn (Blueprint $t) => $t->dropColumn(['session_no', 'session_amount', 'session_status',
            'session_confirm_due', 'hourly_rate', 'est_minutes', 'actual_minutes', 'over_minutes', 'balance_paused_at']));
        Schema::table('starttoo_quotes', fn (Blueprint $t) => $t->dropColumn(['planned_sessions', 'hourly_rate', 'est_minutes',
            'parent_reservation_id', 'retouch_free_fee', 'project_id']));
    }
};
