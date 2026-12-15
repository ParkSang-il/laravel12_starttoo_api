<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 결제를 끈 직접 거래 예약(starttoo_bookings)의 확인 · 분쟁 건(2026-12-15 출시 전 요청 3~6).
 * - done_claim 「시술 받았어요」: 고객 요청 → 작가 「시술 완료」면 끝, 7일 무응답이면 운영 큐(M-RPT-01) → 운영 완료 처리 · 기각
 * - noshow 고객 노쇼(작가 신고): 고객 소명 7일 → 운영 판정(인정 = 서비스 제40조 제2항 집계, 기각 = 제외). 기한 안 소명 없으면 인정
 * - deposit 예약금 미반환(고객 신고): 운영 → 작가에게 반환 요청 → 반환 확인 종결 · 미반환이면 작가 제23조 제재 + 고객에게 소비자원 안내
 * 작가가 확정한 예약을 취소하면 사유를 남기고 작가 제22조 작가 취소 집계(90일)에 넣는다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_booking_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('booking_id')->index();
            $t->string('kind', 12)->comment('done_claim · noshow · deposit');
            $t->string('status', 12)->comment('done_claim: waiting → escalated → completed · rejected / noshow: appeal → review → accepted · rejected / deposit: pending → requested → returned · unreturned · rejected');
            $t->unsignedBigInteger('opened_by')->comment('요청 · 신고한 회원');
            $t->unsignedBigInteger('customer_id')->index();
            $t->unsignedBigInteger('artist_id')->index();
            $t->string('note', 1000)->nullable()->comment('요청 · 신고 내용');
            $t->timestamp('due_at')->nullable()->comment('작가 응답(done_claim) · 고객 소명(noshow) 기한');
            $t->string('appeal_note', 1000)->nullable()->comment('노쇼 소명');
            $t->timestamp('appealed_at')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable()->comment('판정한 운영자');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_memo', 500)->nullable();
            $t->timestamps();
            $t->index(['kind', 'status']);
        });

        Schema::table('starttoo_bookings', function (Blueprint $t) {
            $t->string('cancel_note', 300)->nullable()->comment('작가가 확정 후 취소할 때 적은 사유');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_bookings', fn (Blueprint $t) => $t->dropColumn('cancel_note'));
        Schema::dropIfExists('starttoo_booking_cases');
    }
};
