<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 운영 콘솔 댓글 관리(게시물 · 작품 → 댓글 탭).
 * 콘텐츠와 같이 「삭제」 = 복구 가능한 숨김: moderation_hidden 을 켜고 moderation_removed_at 을 남긴다(되돌리기는 최고 관리자만).
 * 작성자 본인 삭제(deleted_at)와는 다른 칸이다.
 */
return new class extends Migration
{
    private const TABLES = ['starttoo_artwork_comments', 'starttoo_post_comments', 'starttoo_community_comments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('moderation_removed_at')->nullable()->after('moderation_hidden')->comment('운영자 삭제 시각(복구 가능한 숨김)');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('moderation_removed_at');
            });
        }
    }
};
