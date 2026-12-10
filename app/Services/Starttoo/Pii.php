<?php

namespace App\Services\Starttoo;

use Illuminate\Encryption\Encrypter;

/**
 * 개인정보 암호화 · 검색 해시(기술검토 6.1).
 * - 주민등록번호 · 계좌번호 · CI · 생년월일 · 휴대전화번호: AES-256-GCM 양방향 암호화.
 *   키는 APP_KEY 와 따로 둔 STARTTOO_PII_KEY. (운영이 아닌 환경에서 키가 없으면 APP_KEY 로 대신한다)
 * - CI · 휴대전화번호 중복 확인: 암호문으로는 못 찾으므로 HMAC-SHA256 해시 컬럼을 따로 둔다(STARTTOO_HMAC_KEY).
 * 키를 한 번 정하면 바꾸지 않는다. 바꾸면 기존 암호문 · 해시를 읽을 수 없다.
 */
class Pii
{
    private ?Encrypter $encrypter = null;

    private function encrypter(): Encrypter
    {
        if ($this->encrypter) return $this->encrypter;
        $key = $this->key('pii_key');
        return $this->encrypter = new Encrypter($key, 'aes-256-gcm');
    }

    private function key(string $name): string
    {
        $raw = (string) config("starttoo.{$name}");
        if ($raw === '') {
            if (app()->environment('production')) throw new \RuntimeException("STARTTOO_".strtoupper($name)." 가 비어 있어요.");
            $raw = (string) config('app.key');
        }
        $raw = trim($raw, " \t\r\n\"'");
        if (str_starts_with($raw, 'base64:')) $raw = substr($raw, 7);
        // base64 로 적은 32바이트 키(44글자)는 「base64:」를 빼먹어도 받아준다
        $key = strlen($raw) === 32 ? $raw : base64_decode($raw, true);
        if (!is_string($key) || strlen($key) !== 32) {
            // 값 자체는 출력하지 않고 길이 · 형식만 알려준다
            throw new \RuntimeException("{$name} 는 32바이트(base64:) 키여야 해요. 지금: 글자 ".strlen($raw)."개, "
                .(is_string($key) ? '풀면 '.strlen($key).'바이트' : 'base64 해석 실패'));
        }
        return $key;
    }

    public function encrypt(?string $plain): ?string
    {
        return $plain === null || $plain === '' ? null : $this->encrypter()->encryptString($plain);
    }

    public function decrypt(?string $cipher): ?string
    {
        return $cipher === null || $cipher === '' ? null : $this->encrypter()->decryptString($cipher);
    }

    public function encryptJson(?array $value): ?string
    {
        return $value === null ? null : $this->encrypt(json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    public function decryptJson(?string $cipher): ?array
    {
        $plain = $this->decrypt($cipher);
        return $plain === null ? null : json_decode($plain, true);
    }

    /** 검색용 해시. 공백 · 하이픈을 지우고 정규화한 뒤 HMAC */
    public function hash(?string $value): ?string
    {
        if ($value === null) return null;
        $normalized = preg_replace('/[\s\-]/', '', $value);
        return $normalized === '' ? null : hash_hmac('sha256', $normalized, $this->key('hmac_key'));
    }

    // ── 화면 마스킹 ─────────────────────────────

    public static function maskName(?string $name): string
    {
        if ($name === null || $name === '') return '';
        $len = mb_strlen($name);
        if ($len <= 1) return '*';
        if ($len === 2) return mb_substr($name, 0, 1).'*';
        return mb_substr($name, 0, 1).str_repeat('*', $len - 2).mb_substr($name, -1);
    }

    public static function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        return strlen($digits) < 8 ? '' : substr($digits, 0, 3).'-****-'.substr($digits, -4);
    }

    public static function maskAccount(?string $account): string
    {
        $digits = preg_replace('/\D/', '', (string) $account);
        return strlen($digits) < 4 ? '' : str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4);
    }

    public static function maskRrn(?string $rrn): string
    {
        $digits = preg_replace('/\D/', '', (string) $rrn);
        return strlen($digits) < 7 ? '' : substr($digits, 0, 6).'-'.substr($digits, 6, 1).'******';
    }
}
