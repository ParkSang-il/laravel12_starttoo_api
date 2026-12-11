<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 지연배상금 지급 기록(2026-12-11 검토 반영).
 * 환불 기한을 넘기면 배상금을 환불 요청 금액에 더해 결제대행사로 보낸다(delay_via_pg).
 * 원결제 금액을 넘어 결제대행사로 돌려줄 수 없는 부분은 운영자가 고객 계좌로 송금한다(delay_transfer).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_pay_refunds', function (Blueprint $t) {
            $t->unsignedInteger('delay_via_pg')->default(0)->after('delay_interest')->comment('결제대행사 환불에 더해 보낸 지연배상금');
            $t->unsignedInteger('delay_transfer')->default(0)->after('delay_via_pg')->comment('원결제 한도를 넘어 계좌로 송금할 지연배상금');
            $t->string('delay_transfer_status', 10)->nullable()->after('delay_transfer')->comment('pending 송금 대기 · done 송금 완료');
            $t->timestamp('delay_transferred_at')->nullable()->after('delay_transfer_status');
            $t->string('delay_transfer_memo', 300)->nullable()->after('delay_transferred_at')->comment('송금 기록(운영자 · 은행 · 거래번호)');
            $t->index('delay_transfer_status', 'refund_delay_transfer_idx');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_pay_refunds', function (Blueprint $t) {
            $t->dropIndex('refund_delay_transfer_idx');
            $t->dropColumn(['delay_via_pg', 'delay_transfer', 'delay_transfer_status', 'delay_transferred_at', 'delay_transfer_memo']);
        });
    }
};
