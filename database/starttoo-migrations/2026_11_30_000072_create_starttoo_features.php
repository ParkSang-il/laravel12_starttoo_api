<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 특집(큐레이션) 1차 — 기획서 「STARTTOO 특집(큐레이션) 기획서」, 디자인 FEAT-01 · FEAT-02 · 2-14 특집 제안 · M-23 특집 관리.
 * - starttoo_features: 특집 한 편(종류 · 제목 · 대표 이미지 · 기간 · 노출 위치 · 상태)
 * - starttoo_feature_blocks: 특집 페이지를 이루는 블록(순서 · 숨김 · 설정)
 * - starttoo_feature_invites: 작가별 섭외(동의) — 작가가 수락한 항목만 게시된다
 * - starttoo_feature_items: 블록에 담은 작가 · 작품 · 도안 · 무빙(원본을 복사하지 않고 참조)
 * - starttoo_feature_views: 본 사람(하루 한 번) — 본 사람 수 · 끝까지 본 비율 · 7일 안 상담 집계
 * - starttoo_feature_stats_daily: 날짜별 조회 · 블록 클릭 · 상점 방문 · 피팅 · 저장 · 공유
 * - starttoo_feature_saves: 회원이 저장한 특집
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starttoo_features', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 60)->unique()->comment('웹 주소 starttoo.kr/f/{slug}');
            $t->string('kind', 10)->comment('theme 테마 · artist 작가 · guide 가이드 · region 지역');
            $t->string('title', 60);
            $t->string('subtitle', 120)->default('');
            $t->string('badge', 20)->nullable()->comment('히어로 보조 표시(예: STARTTOO 첫 시즌)');
            $t->string('cover_path')->nullable();
            $t->json('tags')->nullable();
            $t->string('status', 10)->default('draft')->comment('draft 기획(섭외 중 포함) · scheduled 예약 · live 게시 중 · ended 종료');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable()->comment('없으면 상시');
            $t->json('placements')->nullable()->comment('discover 발견 캐러셀 · feed 홈 피드 카드');
            $t->unsignedSmallInteger('discover_order')->nullable()->comment('발견 캐러셀 순서(작을수록 앞)');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'starts_at']);
        });
        Schema::create('starttoo_feature_blocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->unsignedSmallInteger('position')->default(0);
            $t->string('type', 12)->comment('hero · text · artists · works · stencils · shorts · faq · button · related');
            $t->json('settings')->nullable();
            $t->boolean('is_hidden')->default(false);
            $t->timestamps();
            $t->index(['feature_id', 'position']);
        });
        Schema::create('starttoo_feature_invites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->unsignedBigInteger('artist_id');
            $t->string('status', 10)->default('pending')
                ->comment('pending 대기 · accepted 수락 · declined 거절 · expired 기한 지남 · withdrawn 작가가 뺌 · dropped 운영자가 뺌');
            $t->boolean('sns')->default(false)->comment('STARTTOO 공식 SNS 게시 동의(선택)');
            $t->string('message', 500)->nullable()->comment('운영팀이 작가에게 보내는 말');
            $t->timestamp('due_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
            $t->unique(['feature_id', 'artist_id']);
            $t->index(['artist_id', 'status']);
        });
        Schema::create('starttoo_feature_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->foreignId('block_id')->constrained('starttoo_feature_blocks')->cascadeOnDelete();
            $t->string('item_type', 10)->comment('artist 작가 · artwork 작품 · 도안 · video 무빙');
            $t->string('item_id', 36);
            $t->unsignedBigInteger('artist_id')->comment('동의를 받을 작가');
            $t->string('note', 200)->nullable()->comment('작가 카드 한마디 등');
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->unique(['block_id', 'item_type', 'item_id']);
            $t->index(['feature_id', 'artist_id']);
            $t->index(['item_type', 'item_id']);
        });
        Schema::create('starttoo_feature_views', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->date('day');
            $t->string('viewer_key', 64)->comment('회원 번호 또는 기기 해시');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('source', 10)->nullable()->comment('discover · feed · list · push · link · related');
            $t->boolean('completed')->default(false);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['feature_id', 'day', 'viewer_key']);
            $t->index(['user_id', 'created_at']);
        });
        Schema::create('starttoo_feature_stats_daily', function (Blueprint $t) {
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->date('day');
            $t->unsignedInteger('views')->default(0);
            $t->unsignedInteger('completes')->default(0);
            $t->json('block_clicks')->nullable()->comment('{블록 종류: 클릭 수}');
            $t->unsignedInteger('shop_visits')->default(0);
            $t->unsignedInteger('fittings')->default(0);
            $t->unsignedInteger('saves')->default(0);
            $t->unsignedInteger('shares')->default(0);
            $t->primary(['feature_id', 'day']);
        });
        Schema::create('starttoo_feature_saves', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->foreignId('feature_id')->constrained('starttoo_features')->cascadeOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->primary(['user_id', 'feature_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_feature_saves');
        Schema::dropIfExists('starttoo_feature_stats_daily');
        Schema::dropIfExists('starttoo_feature_views');
        Schema::dropIfExists('starttoo_feature_items');
        Schema::dropIfExists('starttoo_feature_invites');
        Schema::dropIfExists('starttoo_feature_blocks');
        Schema::dropIfExists('starttoo_features');
    }
};
