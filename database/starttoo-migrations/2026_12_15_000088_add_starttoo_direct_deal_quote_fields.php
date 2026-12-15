<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 앱 결제 없이 직접 거래하는 기존 방식 예약(2026-12-15 검토 반영).
 * - 견적: 취소 · 환불 기준(필수). 작가가 마지막으로 쓴 기준은 상점 기본값으로 남겨 다음 견적에 불러온다
 * - 예약 요청: 만 19세 확인 방법과 시각. 본인인증이 없으면 고객이 적은 생년월일(암호화)과 확인 체크를 남긴다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_quotes', function (Blueprint $t) {
            $t->text('cancel_terms')->nullable()->after('memo')->comment('취소 · 환불 기준(기존 방식 견적 필수)');
        });
        Schema::table('starttoo_booking_settings', function (Blueprint $t) {
            $t->text('cancel_terms')->nullable()->comment('견적 취소 · 환불 기준 기본값(마지막으로 보낸 견적)');
        });
        Schema::table('starttoo_bookings', function (Blueprint $t) {
            $t->string('age_check', 10)->nullable()->comment('만 19세 확인: identity 본인인증 · self 생년월일 + 확인 체크');
            $t->text('age_birth_enc')->nullable()->comment('self 확인 때 고객이 적은 생년월일(암호화)');
            $t->timestamp('age_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_bookings', fn (Blueprint $t) => $t->dropColumn(['age_check', 'age_birth_enc', 'age_checked_at']));
        Schema::table('starttoo_booking_settings', fn (Blueprint $t) => $t->dropColumn('cancel_terms'));
        Schema::table('starttoo_quotes', fn (Blueprint $t) => $t->dropColumn('cancel_terms'));
    }
};
