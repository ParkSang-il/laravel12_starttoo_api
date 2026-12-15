<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 기존 방식 예약 요청의 개인정보 제3자 제공 동의 기록(처리방침 제4조 제2항 · 개인정보 보호법 제17조).
 * 동의 시각 · 문구 버전 · 받는 자 · 목적 · 항목 · 보유 기간 · 게시된 약관 버전을 남긴다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_bookings', function (Blueprint $t) {
            $t->json('consent')->nullable()->comment('예약 요청 때 동의 기록(작가에게 고객 정보 제공)');
        });
        // 000088 초안에 있던 생년월일 칸: 이미 만들어졌으면 지운다(생년월일은 저장하지 않는다, 처리방침 제3조)
        if (Schema::hasColumn('starttoo_bookings', 'age_birth_enc')) {
            Schema::table('starttoo_bookings', fn (Blueprint $t) => $t->dropColumn('age_birth_enc'));
        }
    }

    public function down(): void
    {
        Schema::table('starttoo_bookings', fn (Blueprint $t) => $t->dropColumn('consent'));
    }
};
