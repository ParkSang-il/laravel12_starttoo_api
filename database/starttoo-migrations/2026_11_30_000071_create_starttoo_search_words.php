<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 운영 콘솔 「검색 · 태그 관리」(M-18).
 * - starttoo_search_logs: 검색어 기록(회원 구분 없이 단어 · 시각만, 30일 보관) → 인기 검색어(최근 24시간)
 * - starttoo_search_words: 운영자 단어 — rec 추천 검색어 · hide 인기 검색어에서 숨김 · ban 금칙어
 * - starttoo_tag_dictionary: 스타일 태그 사전(대표 태그 · 동의어 · 노출)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starttoo_search_logs', function (Blueprint $t) {
            $t->id();
            $t->string('word', 50)->comment('소문자 · 앞뒤 공백 · # 제거');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['created_at', 'word']);
        });
        Schema::create('starttoo_search_words', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 8)->comment('rec 추천 · hide 인기 검색어 숨김 · ban 금칙어');
            $t->string('word', 50);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
            $t->unique(['kind', 'word']);
        });
        Schema::create('starttoo_tag_dictionary', function (Blueprint $t) {
            $t->id();
            $t->string('tag', 50)->unique()->comment('대표 태그(# 없이 소문자)');
            $t->json('synonyms')->comment('같은 뜻 태그 · 검색어 목록');
            $t->boolean('hidden')->default(false)->comment('스타일 탐색 · 인기 태그에서 숨김');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_tag_dictionary');
        Schema::dropIfExists('starttoo_search_words');
        Schema::dropIfExists('starttoo_search_logs');
    }
};
