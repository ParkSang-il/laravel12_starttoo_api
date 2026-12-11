<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 아티스트 자격 철회 = 소명 요청 → 7일 → 철회(작가 약관 제23조 제2항, 2026-12-11 결정: 예외 없음)
        Schema::table('starttoo_artist_applications', function (Blueprint $t) {
            $t->timestamp('revoke_requested_at')->nullable()->comment('자격 철회 소명 요청 시각');
            $t->timestamp('revoke_due_at')->nullable()->comment('소명 기한(이때 철회 실행)');
            $t->text('revoke_reason')->nullable()->comment('철회 사유(소명 요청에 보낸 내용)');
            $t->string('revoke_operator', 60)->nullable();
            $t->unsignedBigInteger('revoke_admin_id')->nullable();
        });
        // 무료 리터치(결제 없음) 예약의 결제 전 동의 기록. 결제가 있으면 pay_payments.consent 에 남는다
        Schema::table('starttoo_rsv_reservations', function (Blueprint $t) {
            $t->json('consent')->nullable()->comment('결제 없는 예약의 동의 기록(Reservations::consentRecord)');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_rsv_reservations', fn (Blueprint $t) => $t->dropColumn('consent'));
        Schema::table('starttoo_artist_applications', fn (Blueprint $t) => $t->dropColumn([
            'revoke_requested_at', 'revoke_due_at', 'revoke_reason', 'revoke_operator', 'revoke_admin_id',
        ]));
    }
};
