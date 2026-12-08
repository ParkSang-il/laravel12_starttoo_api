<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 중고거래 운영 관리(기획안 「추가 운영 관리 포인트」 우선 높음 · 보통, 2026-12-08 결정).
 * - ban_hidden: 중고거래 이용 정지 동안 판매자의 글을 숨긴다(정지가 끝나면 다시 보인다)
 * - review_flag · review_note: 검토 필요(금지 품목 단어 · 중복 글). 자동으로 숨기지 않고 운영자가 확인한다
 * - stale_notified_at: 90일 넘게 「판매 중」인 글에 상태 확인 알림을 보낸 시각(14일 뒤에도 그대로면 목록에서 내린다)
 * - starttoo_used_watch_words: 금지 품목 감지 단어(콘솔에서 고친다)
 * - used_ban_lifted_at: 정지가 끝나 자동으로 풀린 시각(정지 끝 알림을 한 번만 보낸다)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_used_items', function (Blueprint $t) {
            $t->boolean('ban_hidden')->default(false)->after('owner_hidden')->comment('판매자가 중고거래 정지 중이라 숨김');
            $t->string('review_flag', 20)->nullable()->after('moderation_removed_at')->comment('검토 필요: banned_word 금지 품목 단어 · duplicate 중복 글');
            $t->string('review_note', 200)->nullable()->after('review_flag')->comment('검토 이유(감지된 단어 · 겹친 글 번호)');
            $t->timestamp('stale_notified_at')->nullable()->comment('오래된 판매 중 글 상태 확인 알림을 보낸 시각');
            $t->index(['review_flag'], 'st_used_items_review');
        });

        Schema::create('starttoo_used_watch_words', function (Blueprint $t) {
            $t->id();
            $t->string('word', 30)->unique();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        // 기획안 「거래 품목 기준」 금지 품목에서 뽑은 기본 단어(콘솔에서 더하고 뺀다)
        $now = now();
        foreach (['바늘', '니들', '카트리지', '잉크', '염료', '마취', '연고', '크림', '시술권', '예약권', '계정', '팔로워', '도안 판매'] as $word) {
            // 마이그레이션이 쓰는 연결(--database=starttoo)과 같은 연결로 넣는다
            Schema::getConnection()->table('starttoo_used_watch_words')->insertOrIgnore(['word' => $word, 'created_at' => $now]);
        }

        Schema::table('starttoo_users', function (Blueprint $t) {
            $t->timestamp('used_ban_lifted_at')->nullable()->after('used_banned_until')->comment('중고거래 정지가 끝나 자동으로 풀린 시각');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_users', fn (Blueprint $t) => $t->dropColumn('used_ban_lifted_at'));
        Schema::dropIfExists('starttoo_used_watch_words');
        Schema::table('starttoo_used_items', function (Blueprint $t) {
            $t->dropIndex('st_used_items_review');
            $t->dropColumn(['ban_hidden', 'review_flag', 'review_note', 'stale_notified_at']);
        });
    }
};
