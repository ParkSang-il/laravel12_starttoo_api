<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 · 결제 Phase 1: 기존 상담 견적(starttoo_quotes)에 「결제 예약 견적」 항목을 더한다(기획안 F02).
 * - pay_type 이 있으면 새 방식(작가가 일시를 정하고, 고객이 예약금을 결제하면 바로 확정).
 *   없으면 기존 견적(예약 요청 → 작가 확정)으로 그대로 동작한다.
 * - 견적을 보내면 그 시간대를 유효기간(24시간) 동안 잡아둔다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_quotes', function (Blueprint $t) {
            $t->unsignedBigInteger('artist_id')->nullable()->after('case_id')->comment('시간대 겹침 확인용(상담방 작가)');
            $t->unsignedBigInteger('customer_id')->nullable()->after('artist_id');
            $t->string('pay_type', 10)->nullable()->after('customer_id')->comment('fixed · box · hourly · retouch, null 이면 기존 견적');
            $t->unsignedTinyInteger('deposit_pct')->nullable()->after('deposit')->comment('예약금 비율(5~15%)');
            $t->timestamp('starts_at')->nullable()->after('deposit_pct')->comment('시술 시작');
            $t->timestamp('ends_at')->nullable()->after('starts_at')->comment('시술 끝(시작 + 소요 시간)');
            $t->unsignedSmallInteger('duration_minutes')->nullable()->after('ends_at');
            $t->timestamp('cancelled_at')->nullable()->after('superseded_at')->comment('작가가 견적 취소');
            $t->unsignedBigInteger('reservation_id')->nullable()->after('cancelled_at')->comment('결제로 확정된 예약');
            $t->index(['artist_id', 'starts_at'], 'quote_artist_start_idx');
        });
        Schema::table('starttoo_pay_payments', function (Blueprint $t) {
            $t->unsignedBigInteger('quote_id')->nullable()->after('reservation_id')->comment('예약금 결제의 견적');
            $t->unsignedBigInteger('customer_id')->nullable()->after('quote_id');
            $t->json('consent')->nullable()->after('raw')->comment('결제 전 고지 동의(시각 · 약관 버전 · 고지 항목)');
            $t->string('cancel_reason', 40)->nullable()->after('consent')->comment('quote_expired · duplicate · amount_mismatch …');
            $t->index('quote_id', 'pay_quote_idx');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_pay_payments', function (Blueprint $t) {
            $t->dropIndex('pay_quote_idx');
            $t->dropColumn(['quote_id', 'customer_id', 'consent', 'cancel_reason']);
        });
        Schema::table('starttoo_quotes', function (Blueprint $t) {
            $t->dropIndex('quote_artist_start_idx');
            $t->dropColumn(['artist_id', 'customer_id', 'pay_type', 'deposit_pct', 'starts_at', 'ends_at', 'duration_minutes', 'cancelled_at', 'reservation_id']);
        });
    }
};
