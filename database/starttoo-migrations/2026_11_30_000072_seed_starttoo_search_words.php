<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 검색 · 태그 관리(M-18) 초기 목록: 금칙어 · 스타일 태그 사전. 콘솔에서 더하고 빼며 다듬는다.
 * - 금칙어: resources/starttoo/banned-words.txt(2,739개 · 출처와 라이선스는 banned-words.LICENSE.txt).
 *   띄어쓰기 · 기호를 빼고 「글자 안에 들어 있으면」 막아서, 평범한 말에 섞이는 항목은 미리 뺐다.
 *   플랫폼 밖 거래 · 연락 유도(현금 · 선입금 · 계좌번호 · 카톡 · 오픈채팅 등)를 포함한다.
 * - 태그는 # 없이 소문자. 한 말은 한 묶음에만 둔다.
 * 이미 있는 단어 · 태그는 건너뛴다(insertOrIgnore).
 */
return new class extends Migration
{
    /** @return string[] */
    private function bans(): array
    {
        $lines = file(resource_path('starttoo/banned-words.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_unique(array_filter(array_map('trim', $lines), fn ($w) => $w !== '' && !str_starts_with($w, '#'))));
    }

    /** 대표 태그 => 동의어 */
    private const TAGS = [
        '파인라인' => ['fineline', '얇은선', '미니멀', '미니멀타투'],
        '레터링' => ['lettering', '글씨타투', '문구타투', '레터링타투'],
        '블랙워크' => ['blackwork', '블랙웍'],
        '블랙앤그레이' => ['blackandgrey', 'blackandgray', '블랙그레이', '흑회색'],
        '이레즈미' => ['irezumi', '재패니즈', 'japanese', '일본전통'],
        '올드스쿨' => ['oldschool', '트래디셔널', 'traditional', '아메리칸트래디셔널'],
        '뉴스쿨' => ['newschool'],
        '수채화' => ['watercolor', '워터컬러', '수채화타투'],
        '미니타투' => ['미니', '작은타투', '스몰타투', 'smalltattoo', 'minitattoo'],
        '커버업' => ['coverup', '커버업타투', '흉터커버'],
        '지오메트릭' => ['geometric', '기하학', '기하학타투'],
        '도트워크' => ['dotwork', '점묘'],
        '리얼리즘' => ['realism', '극사실', '사실주의'],
        '일러스트' => ['illustration', '일러스트레이션', '일러스트타투'],
        '치카노' => ['chicano'],
        '트라이벌' => ['tribal'],
        '컬러타투' => ['colortattoo', '컬러'],
        '커플타투' => ['coupletattoo', '커플', '우정타투'],
        '플래시' => ['flash', '플래시도안', '도안'],
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $now = now();
        $bans = $this->bans();
        foreach (array_chunk($bans, 500, true) as $chunk) {
            $db->table('starttoo_search_words')->insertOrIgnore(array_map(fn ($w, $i) => [
                'kind' => 'ban', 'word' => mb_substr($w, 0, 50), 'sort' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk, array_keys($chunk)));
        }
        foreach (self::TAGS as $tag => $synonyms) {
            $db->table('starttoo_tag_dictionary')->insertOrIgnore([
                'tag' => $tag, 'synonyms' => json_encode($synonyms, JSON_UNESCAPED_UNICODE), 'hidden' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        foreach (array_chunk($this->bans(), 500) as $chunk) {
            $db->table('starttoo_search_words')->where('kind', 'ban')->whereIn('word', $chunk)->delete();
        }
        $db->table('starttoo_tag_dictionary')->whereIn('tag', array_keys(self::TAGS))->delete();
    }
};
