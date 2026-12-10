<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 예약 · 결제 · 정산 Phase 0(공통 기반) — 「STARTTOO 예약·결제·정산 개발 플랜」 · 기획안 F11~F15 · 약관·정책 기술검토.
 *
 * 원칙
 * - 금액은 원 단위 정수, 시각은 KST.
 * - 상태가 바뀔 때마다 이력(rsv_events)을 남기고 고치지 않는다.
 * - 원장(stl_entries · stl_company_entries · point_ledger)은 고치거나 지우지 않는다. 바로잡을 때는 반대 부호 줄을 추가한다.
 * - 숫자 규칙은 코드가 아니라 rule_values(적용 시작 시각이 있는 설정값)로 둔다.
 * - 견적은 기존 starttoo_quotes 를 Phase 1 에서 확장해 쓴다(여기서는 만들지 않는다).
 * 인덱스 이름은 MySQL 64자 제한 때문에 모두 직접 짧게 정한다.
 */
return new class extends Migration {
    public function up(): void
    {
        // ── 설정값 · 휴일 ─────────────────────────────
        Schema::create('starttoo_rule_values', function (Blueprint $t) {
            $t->id();
            $t->string('key', 60)->comment('규칙 키(예: quote.valid_hours)');
            $t->json('value');
            $t->timestamp('effective_from')->comment('이 시각 이후 생긴 건부터 적용');
            $t->string('reason', 500)->nullable();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['key', 'effective_from'], 'rule_key_from_idx');
        });

        Schema::create('starttoo_holidays', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->string('kind', 10)->comment('service 서비스 영업일에서 뺌 · bank 은행 영업일에서 뺌');
            $t->string('name', 50)->nullable();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['day', 'kind'], 'holiday_day_kind_uq');
        });

        // ── 타이머(스케줄러가 1분마다 처리) ─────────────────
        Schema::create('starttoo_timers', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 40)->comment('quote_expire · va_expire · noshow_open · noshow_appeal · balance_due …');
            $t->string('subject_type', 20)->comment('reservation · payment · quote · project · point');
            $t->unsignedBigInteger('subject_id');
            $t->string('dedupe_key', 120)->comment('같은 타이머가 두 번 생기지 않게');
            $t->timestamp('due_at');
            $t->string('status', 10)->default('pending')->comment('pending · running · done · cancelled · failed');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('last_error', 500)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
            $t->unique('dedupe_key', 'timer_dedupe_uq');
            $t->index(['status', 'due_at'], 'timer_status_due_idx');
            $t->index(['subject_type', 'subject_id'], 'timer_subject_idx');
        });

        // ── 예약 ─────────────────────────────────────
        Schema::create('starttoo_rsv_projects', function (Blueprint $t) {
            $t->id()->comment('박스페이 · 타임제 작품(여러 회차 묶음)');
            $t->unsignedBigInteger('artist_id');
            $t->unsignedBigInteger('customer_id');
            $t->string('pay_type', 10)->comment('box · hourly');
            $t->unsignedInteger('total')->default(0)->comment('박스 금액(타임제는 0)');
            $t->unsignedInteger('hourly_rate')->nullable();
            $t->unsignedTinyInteger('planned_sessions')->nullable();
            $t->unsignedTinyInteger('plan_changes')->default(0)->comment('예상 회차 수정 횟수');
            $t->string('status', 20)->default('active')->comment('active · finished · terminated');
            $t->timestamps();
            $t->index(['artist_id', 'customer_id'], 'proj_artist_customer_idx');
        });

        Schema::create('starttoo_rsv_reservations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quote_id')->nullable()->comment('starttoo_quotes');
            $t->unsignedBigInteger('artist_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('project_id')->nullable()->comment('박스페이 · 타임제 회차면 작품');
            $t->unsignedBigInteger('parent_id')->nullable()->comment('리터치면 원래 예약');
            $t->string('pay_type', 10)->comment('fixed · box · hourly · retouch');
            $t->string('status', 24)->comment('ReservationStates::STATUSES');
            $t->timestamp('starts_at');
            $t->timestamp('ends_at')->nullable();
            $t->unsignedInteger('total')->default(0);
            $t->unsignedInteger('deposit')->default(0);
            $t->unsignedInteger('balance')->default(0)->comment('현재 잔금(금액 수정 반영)');
            $t->decimal('fee_rate', 5, 4)->nullable()->comment('확정 때 고정한 플랫폼 수수료율');
            $t->string('fee_reason', 30)->nullable()->comment('beta · base · retouch · promotion …');
            $t->json('policy_versions')->nullable()->comment('확정 때 적용된 약관 버전 ID');
            $t->json('rules_snapshot')->nullable()->comment('확정 때 적용된 취소 · 기한 규칙값');
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('receipt_sent_at')->nullable()->comment('예약 확인서 발송(청약철회 7일 시작)');
            $t->timestamp('id_checked_at')->nullable()->comment('시술 당일 신분증 확인');
            $t->timestamp('performed_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0)->comment('동시 요청 방지');
            $t->timestamps();
            $t->index(['artist_id', 'starts_at'], 'rsv_artist_start_idx');
            $t->index(['customer_id', 'status'], 'rsv_customer_status_idx');
            $t->index(['status', 'starts_at'], 'rsv_status_start_idx');
        });

        Schema::create('starttoo_rsv_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('reservation_id');
            $t->string('from_status', 24)->nullable();
            $t->string('to_status', 24);
            $t->string('cause', 40)->comment('행동 · 타이머 · 운영 조치 이름');
            $t->string('actor_type', 10)->comment('customer · artist · admin · system');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('action_id')->nullable()->comment('운영 조치(admin_actions)');
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['reservation_id', 'id'], 'rsv_event_rsv_idx');
        });

        Schema::create('starttoo_rsv_fulfillment', function (Blueprint $t) {
            $t->id()->comment('이행 증빙 이벤트(지급 게이트 · 차지백 대응)');
            $t->unsignedBigInteger('reservation_id');
            $t->string('step', 30)->comment('confirmed · reminder · id_checked · performed · balance_paid · completed · photo …');
            $t->string('actor_type', 10);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('occurred_at')->useCurrent();
            $t->index(['reservation_id', 'step'], 'fulfil_rsv_step_idx');
        });

        // ── 결제 · 환불 ───────────────────────────────
        Schema::create('starttoo_pay_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('reservation_id')->nullable()->comment('고아 결제는 null');
            $t->string('kind', 10)->comment('deposit · balance');
            $t->string('order_id', 64)->comment('결제대행사에 보내는 고유 결제 ID');
            $t->string('provider', 20)->comment('portone …');
            $t->string('provider_payment_id', 100)->nullable();
            $t->string('method', 20)->nullable()->comment('card · easy_pay · virtual_account · transfer');
            $t->unsignedInteger('amount')->comment('결제 수단으로 낸 금액');
            $t->unsignedInteger('points_used')->default(0);
            $t->unsignedInteger('pg_fee')->nullable()->comment('대사 후 실제 결제 수수료');
            $t->string('status', 20)->comment('ready · va_issued · paid · partial_cancelled · cancelled · failed');
            $t->text('va_info')->nullable()->comment('가상계좌 정보(암호화)');
            $t->timestamp('va_due_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->json('raw')->nullable()->comment('결제대행사 응답(카드번호 등 민감 정보 제외)');
            $t->timestamps();
            $t->unique('order_id', 'pay_order_uq');
            $t->index(['reservation_id', 'kind'], 'pay_rsv_kind_idx');
            $t->index(['status', 'created_at'], 'pay_status_idx');
        });

        Schema::create('starttoo_pay_refunds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->unsignedInteger('amount')->comment('결제 수단으로 돌려줄 금액');
            $t->unsignedInteger('points_restored')->default(0);
            $t->string('reason', 40)->comment('customer_cancel · artist_cancel · admin …');
            $t->string('status', 20)->default('requested')->comment('requested · done · failed');
            $t->string('provider_cancel_id', 100)->nullable();
            $t->text('refund_account')->nullable()->comment('계좌 환불(암호화)');
            $t->unsignedInteger('delay_interest')->default(0)->comment('지연배상금');
            $t->timestamp('occurred_at')->comment('환불 사유 발생');
            $t->timestamp('due_at')->comment('3서비스 영업일');
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('action_id')->nullable();
            $t->timestamps();
            $t->index(['status', 'due_at'], 'refund_status_due_idx');
        });

        // ── 정산 원장 · 회사 손익 원장 · 적립금 원장 ─────────────
        Schema::create('starttoo_stl_entries', function (Blueprint $t) {
            $t->id()->comment('작가에게 주거나 빼는 돈 한 건. 고치지 않고 반대 부호 줄로 바로잡는다');
            $t->unsignedBigInteger('artist_id');
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->json('payment_ids')->nullable();
            $t->unsignedBigInteger('origin_id')->nullable()->comment('역분개 · 조정이면 원래 줄');
            $t->unsignedBigInteger('action_id')->nullable();
            $t->string('type', 24)->comment('service · cancel_fee · noshow · unpaid · box_session · box_terminate · deduct · reclaim · manual · reversal');
            $t->bigInteger('gross')->default(0);
            $t->bigInteger('points_covered')->default(0)->comment('적립금 충당분(회사 보전)');
            $t->decimal('fee_rate', 5, 4)->default(0);
            $t->bigInteger('fee')->default(0);
            $t->bigInteger('fee_vat')->default(0);
            $t->bigInteger('pg_fee')->default(0);
            $t->bigInteger('income_tax')->default(0);
            $t->bigInteger('local_tax')->default(0);
            $t->bigInteger('net')->default(0);
            $t->timestamp('settled_at')->nullable()->comment('사유 확정 시각');
            $t->timestamp('pay_by')->nullable()->comment('지급 기한(확정 + 7은행 영업일)');
            $t->date('scheduled_on')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->string('status', 12)->default('waiting')->comment('waiting · held · batched · requested · paid · failed · carried');
            $t->json('basis')->nullable()->comment('계산에 쓴 값 스냅샷');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['artist_id', 'status'], 'stl_artist_status_idx');
            $t->index('reservation_id', 'stl_rsv_idx');
        });

        Schema::create('starttoo_stl_company_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('action_id')->nullable();
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->string('kind', 24)->comment('fee_revenue · vat_payable · points_cost · company_refund · company_pg_fee · delay_interest · withholding_payable');
            $t->bigInteger('amount');
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['kind', 'created_at'], 'company_kind_idx');
        });

        Schema::create('starttoo_point_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('kind', 10)->comment('earn · use · restore · revoke · expire');
            $t->integer('amount')->comment('적립 +, 사용 · 회수 · 소멸 −');
            $t->unsignedBigInteger('earn_id')->nullable()->comment('사용 · 소멸이 어느 적립 건에서 빠졌는지');
            $t->unsignedInteger('remaining')->default(0)->comment('적립 건의 남은 금액');
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'kind', 'expires_at'], 'point_user_kind_idx');
        });

        // ── 알림 로그 ─────────────────────────────────
        Schema::create('starttoo_notify_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('channel', 10)->comment('push · alimtalk · email');
            $t->string('template', 60);
            $t->json('payload')->nullable();
            $t->string('status', 10)->comment('queued · sent · failed · skipped');
            $t->string('provider_message_id', 100)->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at'], 'notify_user_idx');
            $t->index('reservation_id', 'notify_rsv_idx');
        });

        // ── 약관 버전 · 조항 ───────────────────────────
        Schema::create('starttoo_policy_versions', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12)->comment('service · artist · privacy · location · marketing · ops');
            $t->string('version', 20);
            $t->string('title', 100);
            $t->longText('body');
            $t->timestamp('effective_at');
            $t->boolean('unfavorable')->default(false)->comment('불리한 변경(30일 전 고지)');
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->timestamps();
            $t->unique(['kind', 'version'], 'policy_kind_ver_uq');
        });

        Schema::create('starttoo_policy_clauses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('policy_version_id');
            $t->string('clause_key', 60)->comment('번호와 무관한 고정 이름(예: SVC.CANCEL.CUSTOMER)');
            $t->string('article', 20)->comment('제26조 제1항');
            $t->string('title', 100);
            $t->text('body');
            $t->index(['policy_version_id', 'clause_key'], 'clause_ver_key_idx');
        });

        Schema::create('starttoo_policy_function_clauses', function (Blueprint $t) {
            $t->id();
            $t->string('function_key', 60)->comment('어드민 화면 · 기능 키');
            $t->string('clause_key', 60);
            $t->unsignedTinyInteger('sort')->default(0);
            $t->string('highlight', 30)->nullable();
            $t->unique(['function_key', 'clause_key'], 'func_clause_uq');
        });

        // ── 작가 셀러(지급대행) 등록 ───────────────────────
        Schema::create('starttoo_seller_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('artist_id');
            $t->string('seller_type', 12)->comment('business 사업자 · individual 개인 판매자');
            $t->string('provider', 20)->nullable();
            $t->string('provider_seller_id', 100)->nullable();
            $t->string('status', 12)->default('draft')->comment('draft · requested · approved · rejected · suspended');
            $t->string('kyc_status', 12)->nullable();
            $t->text('bank_account')->nullable()->comment('은행 · 계좌번호 · 예금주(암호화)');
            $t->string('ci_hash', 64)->nullable();
            $t->text('rrn')->nullable()->comment('개인 판매자 주민등록번호(암호화)');
            $t->text('business_info')->nullable()->comment('사업자 정보(암호화 JSON)');
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique('artist_id', 'seller_artist_uq');
            $t->index('ci_hash', 'seller_ci_idx');
        });

        // ── 운영 조치(되돌리기 · 감사 단위) ─────────────────
        Schema::create('starttoo_admin_actions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('admin_id');
            $t->string('kind', 40);
            $t->string('reason_code', 40);
            $t->text('memo');
            $t->json('clause_keys')->nullable()->comment('근거로 쓴 조항 키 · 버전');
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unsignedBigInteger('reverted_by_action')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['kind', 'created_at'], 'action_kind_idx');
        });
    }

    public function down(): void
    {
        foreach (['starttoo_admin_actions', 'starttoo_seller_accounts', 'starttoo_policy_function_clauses', 'starttoo_policy_clauses',
            'starttoo_policy_versions', 'starttoo_notify_logs', 'starttoo_point_ledger', 'starttoo_stl_company_entries', 'starttoo_stl_entries',
            'starttoo_pay_refunds', 'starttoo_pay_payments', 'starttoo_rsv_fulfillment', 'starttoo_rsv_events', 'starttoo_rsv_reservations',
            'starttoo_rsv_projects', 'starttoo_timers', 'starttoo_holidays', 'starttoo_rule_values'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
