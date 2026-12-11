<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 · 결제 Phase 2: 일정 변경 · 취소 · 환불 · 시술 완료 · 잔금 · 노쇼(기획안 F03 · F04).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_rsv_reservations', function (Blueprint $t) {
            // 일정 변경(고객 요청 1회 · 작가 제안)
            $t->timestamp('change_starts_at')->nullable()->after('ends_at')->comment('요청 · 제안된 새 시작');
            $t->string('change_by', 10)->nullable()->after('change_starts_at')->comment('customer 요청 · artist 제안');
            $t->timestamp('change_due_at')->nullable()->after('change_by')->comment('응답 기한');
            $t->unsignedTinyInteger('customer_changes')->default(0)->after('change_due_at')->comment('수락된 고객 변경 요청 수');
            $t->timestamp('proposal_rejected_at')->nullable()->after('customer_changes')->comment('고객이 작가 제안을 거절(이후 고객 취소는 전액 환불)');
            $t->timestamp('rescheduled_at')->nullable()->after('proposal_rejected_at');
            // 시술 · 잔금
            $t->string('id_check', 10)->nullable()->after('id_checked_at')->comment('ok · failed');
            $t->unsignedInteger('balance_original')->nullable()->after('balance')->comment('금액 수정 전 잔금');
            $t->unsignedInteger('balance_proposed')->nullable()->after('balance_original')->comment('증액 제안(고객 동의 전)');
            $t->string('balance_change_reason', 300)->nullable()->after('balance_proposed');
            $t->timestamp('balance_due_at')->nullable()->after('balance_change_reason');
            // 취소
            $t->string('cancel_reason', 300)->nullable()->after('closed_at');
            $t->string('cancel_tier', 20)->nullable()->after('cancel_reason')->comment('withdrawal · free · mid · late · full');
        });
        Schema::table('starttoo_pay_refunds', function (Blueprint $t) {
            $t->unsignedTinyInteger('attempts')->default(0)->after('status');
            $t->string('last_error', 500)->nullable()->after('attempts');
        });
        // 노쇼 이의 · 작가 부재 신고 · 잔금 증액 분쟁(운영 판정 M-NS-01)
        Schema::create('starttoo_rsv_appeals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('reservation_id');
            $t->string('kind', 20)->comment('noshow · artist_absent · balance_dispute');
            $t->unsignedBigInteger('user_id')->comment('낸 회원');
            $t->string('reason', 40)->nullable();
            $t->text('details')->nullable();
            $t->json('attachments')->nullable()->comment('증빙 사진 경로');
            $t->string('status', 12)->default('pending')->comment('pending · accepted · rejected');
            $t->timestamp('decide_by')->nullable()->comment('판정 기한(7영업일)');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision', 30)->nullable()->comment('refund · reschedule · confirm_noshow · artist_cancel …');
            $t->string('decision_memo', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at'], 'rsv_appeal_status_idx');
            $t->index('reservation_id', 'rsv_appeal_rsv_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_rsv_appeals');
        Schema::table('starttoo_pay_refunds', fn (Blueprint $t) => $t->dropColumn(['attempts', 'last_error']));
        Schema::table('starttoo_rsv_reservations', fn (Blueprint $t) => $t->dropColumn([
            'change_starts_at', 'change_by', 'change_due_at', 'customer_changes', 'proposal_rejected_at', 'rescheduled_at',
            'id_check', 'balance_original', 'balance_proposed', 'balance_change_reason', 'balance_due_at', 'cancel_reason', 'cancel_tier',
        ]));
    }
};
