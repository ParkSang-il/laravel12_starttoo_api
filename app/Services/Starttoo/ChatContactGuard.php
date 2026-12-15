<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;

/**
 * 상담 채팅 연락처 · 계좌 · 외부 메신저 감지(기획안 F08 「채팅 감지 로직」).
 * - 메시지를 보낼 때 서버에서 검사한다. 감지돼도 메시지는 그대로 보낸다.
 * - 양쪽 채팅창에 「서비스 밖 거래는 보호받지 못해요」 안내를 띄운다(시스템 메시지, 푸시 없음).
 * - 감지 기록(채팅방 · 유형 · 시각 · 보낸 쪽)만 남기고 메시지 내용은 복사하지 않는다.
 * - 같은 채팅방에서 3회 이상이면 운영 큐(상담 · 채팅 모니터링)에 자동 건을 만든다.
 */
class ChatContactGuard
{
    public const KINDS = ['phone' => '휴대전화번호', 'account' => '계좌번호', 'messenger' => '외부 메신저 · SNS', 'email' => '이메일',
        'handle' => '아이디로 보이는 글(기록만)'];
    /** 기록만 남기는 유형: 안내 · 운영 큐 횟수에 넣지 않는다(영문+숫자 아이디만 단독으로 온 경우, 오탐이 많다) */
    public const RECORD_ONLY = ['handle'];
    public const CASE_THRESHOLD = 3;
    public const NOTICE = '서비스 밖 거래는 보호받지 못해요. 연락처나 계좌로 따로 거래하면 결제 보호 · 환불 · 분쟁 조정을 받을 수 없어요.';
    /** 같은 방에 안내가 연달아 쌓이지 않게: 이 시간 안에 이미 안내했으면 다시 띄우지 않는다(감지 기록은 매번 남김) */
    private const NOTICE_GAP_MINUTES = 5;

    private const KOREAN_DIGITS = ['공' => '0', '영' => '0', '일' => '1', '이' => '2', '삼' => '3', '사' => '4', '오' => '5', '육' => '6', '륙' => '6', '칠' => '7', '팔' => '8', '구' => '9'];
    private const BANKS = ['국민', '신한', '우리', '하나', '농협', '기업', '카카오뱅크', '카뱅', '토스뱅크', '케이뱅크', '새마을', '우체국', '수협', '신협', '씨티', 'SC제일', '제일',
        '부산', '대구', '경남', '광주', '전북', '제주', '산업', 'IBK', 'NH', 'KB', '은행', '계좌'];
    private const MESSENGERS = ['카톡', '카카오톡', '카카오 아이디', '카톡아이디', '오픈채팅', '오픈카톡', '오픈 채팅', 'open.kakao', '인스타', 'instagram', 'insta', '디엠', 'dm',
        '텔레그램', 'telegram', 't.me/', '라인 아이디', '라인아이디', '위챗', 'wechat', '왓츠앱', 'whatsapp', '문자로', '문자 주세요', '전화 주세요', '번호 알려', '번호 드릴게'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 감지된 유형 목록(없으면 빈 배열) */
    public function detect(?string $text): array
    {
        $text = (string) $text;
        if (trim($text) === '') return [];
        $kinds = [];

        $digitRuns = $this->digitRuns($text);

        // 휴대전화번호: 01X 로 시작하는 10~11자리
        foreach ($digitRuns as $d) {
            if (preg_match('/^01[016789]\d{7,8}$/', $d)) { $kinds[] = 'phone'; break; }
        }
        // 계좌번호: 10~14자리 숫자 + 은행 이름(또는 「계좌」)
        $lower = mb_strtolower($text);
        $hasBank = false;
        foreach (self::BANKS as $b) if (str_contains($lower, mb_strtolower($b))) { $hasBank = true; break; }
        if ($hasBank) {
            foreach ($digitRuns as $d) {
                if (strlen($d) >= 10 && strlen($d) <= 14 && !preg_match('/^01[016789]\d{7,8}$/', $d)) { $kinds[] = 'account'; break; }
            }
        }
        // 메신저 · SNS 아이디 키워드(영문 dm 은 단어로만)
        $compact = preg_replace('/\s+/u', '', $lower);
        foreach (self::MESSENGERS as $w) {
            $w = mb_strtolower($w);
            $hit = $w === 'dm' ? (bool) preg_match('/(^|[^a-z])dm([^a-z]|$)/', $lower) : (str_contains($lower, $w) || str_contains($compact, str_replace(' ', '', $w)));
            if ($hit) { $kinds[] = 'messenger'; break; }
        }
        // 메신저 이름 변형: 깨톡 · 까톡 · 카콕 · 케톡 · ㅋㅌ · 콕(톡)으로 · 톡 아이디 · katalk 등
        if (!in_array('messenger', $kinds, true) && (
            preg_match('/(카|까|깨|캐|케|꺄|캬)(카|까|오)?(톡|콕|똑|톸)/u', $compact)
            || preg_match('/(톡|콕)(으로|아이디|아디|id|주세요|줘|ㄱ|하자|해요|할게|드릴게|추가)/u', $compact)
            || preg_match('/ㅋ\s*ㅌ|ka\s*(talk|톡)|katalk|kakao/u', $lower)
        )) $kinds[] = 'messenger';
        // 이메일: 주소 형식 + 「골뱅이 · (at) · 닷 · dot」 변형, 「네이버 메일」 같은 말
        if (preg_match('/[a-z0-9._%+\-]{2,}\s*(@|＠|골뱅이|\(at\)|\[at\])\s*[a-z0-9\-]+(\s*(\.|닷|dot|\(dot\))\s*[a-z]{2,})+/iu', $text)
            || preg_match('/(네이버|naver|지메일|gmail|다음|daum|한메일|hanmail)\s*(메일|mail)/iu', $text)) {
            $kinds[] = 'email';
        }
        // 영문+숫자 아이디만 단독으로 온 경우(예: tattoo_kim92): 기록만 남긴다
        if (!$kinds) {
            $alone = trim($text);
            if (preg_match('/^@?[a-z][a-z0-9._]{3,29}$/i', $alone) && preg_match('/\d/', $alone)) $kinds[] = 'handle';
        }
        return array_values(array_unique($kinds));
    }

    /**
     * 숫자 덩어리(구분자 제거). 한글 숫자(공일공 …)는 숫자로 바꾼다.
     * 숫자 · 한글 숫자 · 구분자가 7글자 이상 이어진 덩어리만 바꿔 일반 단어 오탐을 줄인다.
     */
    private function digitRuns(string $text): array
    {
        $normalized = preg_replace_callback('/[0-9공영일이삼사오육륙칠팔구][0-9공영일이삼사오육륙칠팔구\s\-\.\)\(]{6,}/u',
            fn ($m) => strtr($m[0], self::KOREAN_DIGITS), $text);
        preg_match_all('/\d[\d\s\-\.\)\(]{6,}\d/u', $normalized, $runs);
        return array_map(fn ($run) => preg_replace('/\D/', '', $run), $runs[0]);
    }

    public const PUBLIC_BLOCK_KINDS = ['phone' => '전화번호', 'messenger' => '메신저 아이디', 'email' => '이메일'];

    /**
     * 모두에게 보이는 글(오픈견적 요청 메모)에 적은 실제 연락처. 결제 설정 · 채팅 감지와 관계없이 항상 검사한다(2026-12-15 결정).
     * 막는 것: 전화번호(휴대전화 · 일반전화 · 한글 숫자 섞기) · 메신저 아이디 · 오픈채팅 등 메신저 링크 · 이메일 주소.
     * 「카톡으로 연락 원해요」「인스타에서 본 도안」처럼 메신저 이름만 있고 아이디가 없으면 막지 않는다(상시 안내 문구로 대신).
     * 앱 oq_contact_guard.dart 와 같은 기준. 반환: 걸린 유형(phone · messenger · email), 없으면 빈 배열
     */
    public function publicContactKinds(?string $text): array
    {
        $text = (string) $text;
        if (trim($text) === '') return [];
        $kinds = [];
        // 전화번호: 0으로 시작하는 9~11자리(휴대전화 01X · 02 · 031 · 070 등)
        foreach ($this->digitRuns($text) as $d) {
            if (preg_match('/^0\d{8,10}$/', $d)) { $kinds[] = 'phone'; break; }
        }
        // 메신저: 링크 · @아이디(이메일 제외) · 「아이디: abc」「아이디 abc12」 · 메신저 이름 바로 뒤 아이디(「카톡 abc12」「톡: abc」)
        $msgr = '(카카오톡|카톡|톡|카카오|라인|line|텔레그램|텔레|telegram|tg|인스타그램|인스타|instagram|insta|디엠|dm|위챗|wechat|왓츠앱|whatsapp)';
        if (preg_match('~(open\.kakao\.com|pf\.kakao\.com|qr\.kakao\.com|t\.me/|line\.me/|instagram\.com/|wa\.me/)~i', $text)
            || preg_match('/(^|[^a-z0-9._%+\-])@[a-z0-9][a-z0-9._]{2,}/iu', $text)
            || preg_match('/(아이디|아디|(^|[^a-z])id)\s*(는|은)?\s*[:：=]?\s*[a-z0-9][a-z0-9._\-]{2,}/iu', $text)
            || preg_match('/'.$msgr.'\s*[:：=]\s*\S{3,}/iu', $text)
            // 이름 바로 뒤 영문으로 시작하고 숫자 · 밑줄 · 점이 섞인 말(「라인 12cm」 같은 크기는 막지 않는다)
            || preg_match('/'.$msgr.'\s*[a-z][a-z0-9]*[0-9._][a-z0-9._\-]*/iu', $text)) {
            $kinds[] = 'messenger';
        }
        // 이메일 주소: 형식 + 「골뱅이 · (at) · 닷 · dot」 변형(「네이버 메일」 같은 말만으로는 막지 않는다)
        if (preg_match('/[a-z0-9._%+\-]{2,}\s*(@|＠|골뱅이|\(at\)|\[at\])\s*[a-z0-9\-]+(\s*(\.|닷|dot|\(dot\))\s*[a-z]{2,})+/iu', $text)) {
            $kinds[] = 'email';
        }
        return $kinds;
    }

    /**
     * 메시지 저장 뒤(같은 트랜잭션 · 방 잠금 안에서) 부른다.
     * 감지되면 기록 · 안내 · (3회 이상) 운영 큐. 반환: 감지 유형
     */
    public function inspect(object $room, int $messageId, int $senderId, ?string $text): array
    {
        // 2026-12-15 결정: 앱 결제를 끈 동안(직접 거래)에는 연락처 · 계좌 · 메신저 교환을 제한하지 않는다.
        // 감지 · 안내 · 운영 큐 모두 하지 않고, 결제를 다시 켜면 그대로 돌아온다
        if (!Reservations::paymentsEnabled()) return [];
        $kinds = $this->detect($text);
        if (!$kinds) return [];
        $now = now();
        $this->db()->table('starttoo_chat_detections')->insert([
            'consultation_id' => $room->id, 'message_id' => $messageId, 'sender_id' => $senderId,
            'sender_role' => (int) $room->artist_id === $senderId ? 'artist' : 'customer',
            'kinds' => json_encode($kinds), 'created_at' => $now,
        ]);
        // 기록만 남기는 유형(단독 아이디)이면 안내 · 운영 큐 없이 끝
        if (!array_diff($kinds, self::RECORD_ONLY)) return $kinds;

        // 양쪽 채팅창 안내(최근에 이미 안내했으면 생략)
        $recent = $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('kind', 'system')
            ->whereNull('sender_id')->where('created_at', '>=', $now->copy()->subMinutes(self::NOTICE_GAP_MINUTES))
            ->where('payload', 'like', '%"contact_warning"%')->exists();
        if (!$recent) app(Consultations::class)->contactNotice($room, $kinds);

        // 같은 방 3회 이상 → 운영 큐 자동 건(이미 있으면 횟수만 올리고, 처리된 건이면 다시 대기로)
        $count = $this->db()->table('starttoo_chat_detections')->where('consultation_id', $room->id)
            // 단독 아이디만 감지된 기록은 횟수에서 뺀다(JSON 열: 길이 1이고 handle 인 줄)
            ->whereRaw("NOT (JSON_LENGTH(kinds) = 1 AND JSON_CONTAINS(kinds, '\"handle\"'))")->count();
        if ($count >= self::CASE_THRESHOLD) {
            $case = $this->db()->table('starttoo_chat_detection_cases')->where('consultation_id', $room->id)->first();
            if ($case) {
                $this->db()->table('starttoo_chat_detection_cases')->where('id', $case->id)
                    ->update(['detections' => $count, 'last_at' => $now, 'status' => 'pending', 'resolved_by' => null, 'resolved_at' => null]);
            } else {
                $this->db()->table('starttoo_chat_detection_cases')->insert([
                    'consultation_id' => $room->id, 'detections' => $count, 'status' => 'pending', 'opened_at' => $now, 'last_at' => $now,
                ]);
            }
        }
        return $kinds;
    }

    /** 관리자: 채팅방 감지 기록(예약 상세 · 채팅 모니터링) */
    public function history(int $consultationId, int $limit = 20): array
    {
        return $this->db()->table('starttoo_chat_detections')->where('consultation_id', $consultationId)->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($d) => [
                'at' => $d->created_at, 'kinds' => array_map(fn ($k) => self::KINDS[$k] ?? $k, json_decode($d->kinds, true) ?: []),
                'who' => $d->sender_role === 'artist' ? '작가 → 고객' : '고객 → 작가',
            ])->all();
    }
}
