<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 기존 방식(직접 거래) 견적의 「예약금 받는 방법」(서비스 약관 제19조의3 제2항 · 작가 약관 제2조의2 제4항).
 * transfer 계좌이체(작가 본인 명의) · onsite 현장 결제 · other 기타(작가가 직접 적음).
 * 마지막으로 보낸 값은 상점 기본값으로 남겨 다음 견적에 불러온다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_quotes', function (Blueprint $t) {
            $t->string('deposit_method', 10)->nullable()->after('deposit')->comment('예약금 받는 방법: transfer · onsite · other');
            $t->string('deposit_method_note', 100)->nullable()->after('deposit_method')->comment('other 일 때 작가가 적은 방법');
        });
        Schema::table('starttoo_booking_settings', function (Blueprint $t) {
            $t->string('deposit_method', 10)->nullable()->comment('예약금 받는 방법 기본값(마지막으로 보낸 견적)');
            $t->string('deposit_method_note', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_booking_settings', fn (Blueprint $t) => $t->dropColumn(['deposit_method', 'deposit_method_note']));
        Schema::table('starttoo_quotes', fn (Blueprint $t) => $t->dropColumn(['deposit_method', 'deposit_method_note']));
    }
};
