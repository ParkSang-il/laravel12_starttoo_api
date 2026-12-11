<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 · 결제 Phase 4: 정산 · 지급 · 대사(기획안 F06 · F12 · F13, 개발 플랜 Phase 4).
 * - 정산 줄: 보류 사유 · 지급 묶음 연결 · 미수 청구 기한
 * - 지급 배치(매 영업일 초안 → 검토 → 승인 → 결제대행사 요청)와 작가별 지급 건
 * - 대사 큐(우리에만 있음 · 결제대행사에만 있음 · 금액 다름 · 수수료 다름)
 * - 셀러(지급 받는 사람) 등록: 결제대행사 파트너 ID · 계좌 확인
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_stl_entries', function (Blueprint $t) {
            $t->string('hold_reason', 200)->nullable()->after('status')->comment('보류 사유(작가 화면에 보임)');
            $t->string('hold_ref', 40)->nullable()->after('hold_reason')->comment('report:ID · appeal:ID · revoke · manual');
            $t->timestamp('held_at')->nullable()->after('hold_ref');
            $t->unsignedBigInteger('payout_id')->nullable()->after('held_at')->comment('starttoo_stl_payouts');
            $t->timestamp('reclaim_due_at')->nullable()->after('payout_id')->comment('음수 줄이 이때까지 상계되지 않으면 반환 청구');
            $t->string('pg_fee_source', 10)->nullable()->after('pg_fee')->comment('estimate 추정 · actual 결제대행사 실제 값');
            $t->index('payout_id', 'stl_payout_idx');
        });

        Schema::create('starttoo_stl_batches', function (Blueprint $t) {
            $t->id()->comment('지급 배치(하루 한 번)');
            $t->date('run_on')->unique('stl_batch_day_uq');
            $t->string('status', 12)->default('draft')->comment('draft 초안 · approved 승인 · requested 요청 · done 완료 · partial 일부 실패 · cancelled');
            $t->unsignedInteger('artist_count')->default(0);
            $t->bigInteger('total_amount')->default(0);
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->string('memo', 300)->nullable();
            $t->timestamps();
        });

        Schema::create('starttoo_stl_payouts', function (Blueprint $t) {
            $t->id()->comment('배치 안 작가 한 명의 지급 한 건');
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('artist_id');
            $t->bigInteger('entries_net')->default(0)->comment('포함한 줄 net 합(음수 이월분 포함)');
            $t->bigInteger('income_tax')->default(0)->comment('개인 판매자 원천징수 소득세');
            $t->bigInteger('local_tax')->default(0);
            $t->bigInteger('amount')->default(0)->comment('실제 지급액');
            $t->string('status', 12)->default('draft')->comment('draft · excluded 이번 배치 제외 · requested · paid · failed · carried 음수 이월');
            $t->json('flags')->nullable()->comment('이상치: first · spike · account_changed · weekly_limit');
            $t->string('provider', 20)->nullable();
            $t->string('provider_ref', 100)->nullable()->comment('결제대행사 지급 ID');
            $t->string('provider_status', 30)->nullable();
            $t->string('failure_reason', 300)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['batch_id', 'artist_id'], 'stl_payout_batch_artist_uq');
            $t->index(['artist_id', 'status'], 'stl_payout_artist_idx');
        });

        Schema::create('starttoo_stl_transfers', function (Blueprint $t) {
            $t->id()->comment('결제대행사 정산건(결제 한 건 → 파트너 한 명). 지급 전 취소 · 금액 대사에 쓴다');
            $t->unsignedBigInteger('artist_id');
            $t->unsignedBigInteger('payment_id')->nullable()->comment('starttoo_pay_payments');
            $t->unsignedBigInteger('entry_id')->nullable()->comment('수기 정산건이면 정산 줄');
            $t->string('kind', 12)->comment('order · order_cancel · manual');
            $t->string('provider_transfer_id', 100)->nullable();
            $t->bigInteger('amount')->default(0)->comment('정산 금액(결제대행사 계산값)');
            $t->bigInteger('pg_fee')->default(0)->comment('결제대행사가 계산한 중개 · 결제 수수료');
            $t->string('status', 20)->default('pending')->comment('pending · scheduled · settled · in_payout · paid_out · cancelled · failed');
            $t->string('last_error', 300)->nullable();
            $t->date('settlement_date')->nullable();
            $t->timestamps();
            $t->unique('provider_transfer_id', 'stl_transfer_provider_uq');
            $t->index(['artist_id', 'status'], 'stl_transfer_artist_idx');
            $t->index('payment_id', 'stl_transfer_payment_idx');
        });

        Schema::create('starttoo_stl_recon', function (Blueprint $t) {
            $t->id()->comment('대사 큐: 우리 기록과 결제대행사 기록이 다른 건');
            $t->date('recon_on');
            $t->string('source', 10)->comment('payment · refund · payout · fee');
            $t->string('kind', 16)->comment('ours_only · pg_only · amount_diff · fee_diff');
            $t->unsignedBigInteger('ref_id')->nullable()->comment('우리 쪽 ID(결제 · 환불 · 지급)');
            $t->string('provider_ref', 100)->nullable();
            $t->bigInteger('ours_amount')->nullable();
            $t->bigInteger('pg_amount')->nullable();
            $t->string('status', 10)->default('open')->comment('open · linked · cancelled · adjusted · ignored');
            $t->string('memo', 300)->nullable();
            $t->unsignedBigInteger('action_id')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->unique(['source', 'kind', 'provider_ref', 'ref_id'], 'stl_recon_uq');
            $t->index(['status', 'recon_on'], 'stl_recon_status_idx');
        });

        // 작가 활동 종료(A-OUT-01): 신청하면 artist_status = leaving(새 견적 · 노출 중단), 남은 일이 끝나면 자동 탈퇴
        Schema::table('starttoo_users', function (Blueprint $t) {
            $t->timestamp('artist_leave_requested_at')->nullable()->comment('활동 종료 신청 시각');
        });
        Schema::table('starttoo_seller_accounts', function (Blueprint $t) {
            $t->string('bank_code', 20)->nullable()->after('bank_account')->comment('결제대행사 은행 코드');
            $t->string('account_last4', 4)->nullable()->after('bank_code');
            $t->string('holder_name', 60)->nullable()->after('account_last4')->comment('예금주 조회 결과');
            $t->timestamp('holder_verified_at')->nullable()->after('holder_name');
            $t->timestamp('account_changed_at')->nullable()->after('holder_verified_at');
            $t->string('partner_type', 16)->nullable()->after('seller_type')->comment('BUSINESS · WHT_PAYER · NON_WHT_PAYER');
            $t->timestamp('provider_synced_at')->nullable()->after('provider_seller_id');
            $t->string('last_error', 300)->nullable()->after('provider_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_users', fn (Blueprint $t) => $t->dropColumn('artist_leave_requested_at'));
        Schema::table('starttoo_seller_accounts', fn (Blueprint $t) => $t->dropColumn([
            'bank_code', 'account_last4', 'holder_name', 'holder_verified_at', 'account_changed_at', 'partner_type', 'provider_synced_at', 'last_error',
        ]));
        Schema::dropIfExists('starttoo_stl_recon');
        Schema::dropIfExists('starttoo_stl_transfers');
        Schema::dropIfExists('starttoo_stl_payouts');
        Schema::dropIfExists('starttoo_stl_batches');
        Schema::table('starttoo_stl_entries', function (Blueprint $t) {
            $t->dropIndex('stl_payout_idx');
            $t->dropColumn(['hold_reason', 'hold_ref', 'held_at', 'payout_id', 'reclaim_due_at', 'pg_fee_source']);
        });
    }
};
