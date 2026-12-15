<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 직접 거래 2차(2026-12-15 결정 R1 · R3 · R4).
 * - starttoo_booking_restrictions: 노쇼 예약 제한(서비스 제40조 제2항). 자동 적용하지 않고 운영자가 적용 · 해제한다.
 *   days 0 = 운영자가 「적용 안 함」으로 넘긴 기록(lifted_at 이 함께 찍힌다).
 * - starttoo_booking_cases.evidence: 작가 노쇼 신고 증빙 사진 경로(1장 이상 필수)
 * - starttoo_booking_cases.reply_note · replied_at: 「시술 받았어요」에 작가가 분쟁을 접수한 사유 · 시각
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_booking_restrictions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->index();
            $t->unsignedSmallInteger('days')->comment('30 · 90, 0 = 적용 안 함');
            $t->unsignedTinyInteger('noshow_count')->comment('적용 때 최근 1년 인정 노쇼 수');
            $t->timestamp('until')->nullable()->comment('제한 끝 시각');
            $t->string('reason', 500);
            $t->unsignedBigInteger('applied_by')->nullable();
            $t->timestamp('lifted_at')->nullable();
            $t->unsignedBigInteger('lifted_by')->nullable();
            $t->string('lift_reason', 500)->nullable();
            $t->timestamps();
        });
        Schema::table('starttoo_booking_cases', function (Blueprint $t) {
            $t->json('evidence')->nullable()->after('note')->comment('노쇼 신고 증빙 사진 경로');
            $t->json('appeal_evidence')->nullable()->after('appeal_note')->comment('노쇼 소명 증빙 사진 경로(선택)');
            $t->string('reply_note', 1000)->nullable()->after('appealed_at')->comment('「시술 받았어요」 작가 분쟁 접수 사유');
            $t->timestamp('replied_at')->nullable()->after('reply_note');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_booking_restrictions');
        Schema::table('starttoo_booking_cases', fn (Blueprint $t) => $t->dropColumn(['evidence', 'appeal_evidence', 'reply_note', 'replied_at']));
    }
};
