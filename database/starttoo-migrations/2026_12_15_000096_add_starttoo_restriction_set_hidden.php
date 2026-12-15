<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 직접 거래 4차(P3 · P5).
 * - starttoo_booking_restrictions.set_hidden: 작가 노출 제한을 확정할 때 이 제한이 회원 운영 숨김을 걸었는지.
 *   해제할 때 이 제한이 건 숨김만 푼다(다른 이유로 이미 숨겨진 회원은 그대로).
 * - starttoo_notifications.variant: 000095 에서 길이를 바꾸며 빠진 칼럼 설명을 다시 적는다.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('starttoo_booking_restrictions', 'set_hidden')) {
            Schema::table('starttoo_booking_restrictions', function (Blueprint $t) {
                $t->boolean('set_hidden')->default(false)->after('confirm_memo')
                    ->comment('노출 제한 확정 때 이 제한이 회원 운영 숨김을 걸었는지(해제 때 이것만 푼다)');
            });
        }
        Schema::table('starttoo_notifications', function (Blueprint $t) {
            $t->string('variant', 40)->nullable()
                ->comment('안내 알림 세부 종류: 아티스트 심사 submitted reviewing needs_changes approved rejected · 제재 booking_plan 등')->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('starttoo_booking_restrictions', 'set_hidden')) {
            Schema::table('starttoo_booking_restrictions', fn (Blueprint $t) => $t->dropColumn('set_hidden'));
        }
    }
};
