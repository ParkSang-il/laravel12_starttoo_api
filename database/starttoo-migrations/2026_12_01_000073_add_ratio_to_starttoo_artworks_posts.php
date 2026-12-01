<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 홈 피드 G2(2026-12-01): 게시물 사진 칸 비율.
 * 대표(첫) 사진이 가로면 4:3, 아니면 4:5. 사진은 앱 편집기에서 그 비율로 잘라 올린다(기존 사진은 모두 4:5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_artworks', function (Blueprint $t) {
            $t->string('ratio', 3)->default('4:5')->after('kind')->comment('사진 칸 비율: 4:5 세로 · 4:3 가로');
        });
        Schema::table('starttoo_posts', function (Blueprint $t) {
            $t->string('ratio', 3)->default('4:5')->after('content')->comment('사진 칸 비율: 4:5 세로 · 4:3 가로');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_artworks', fn (Blueprint $t) => $t->dropColumn('ratio'));
        Schema::table('starttoo_posts', fn (Blueprint $t) => $t->dropColumn('ratio'));
    }
};
