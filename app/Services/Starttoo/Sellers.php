<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * 판매자(셀러 · 지급 받는 사람) 등록과 정산 계좌(기획안 F06 3단계, 작가 제3 · 4조, 디자인 PayoutAccount).
 * 1) 본인인증(CI)이 끝난 작가만 등록할 수 있다.
 * 2) 계좌는 본인 또는 본인 사업자 명의만: 결제대행사 예금주 조회 → 이름 대조(개인은 본인인증 실명, 사업자는 상호 또는 대표자).
 * 3) 결제대행사 파트너 등록(사업자 · 원천징수 대상 개인). 파트너 ID = artist_{회원번호}.
 * 4) 작가 승인 + 예금주 일치 + 파트너 등록이 모두 끝나면 approved → 결제 예약 견적이 열린다(Reservations::sellerReady).
 */
class Sellers
{
    private function db() { return app(ProjectDatabase::class)->database(); }

    public function view(int $artist): array
    {
        $a = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first();
        $identity = app(IdentityVerifications::class)->summary($artist);
        $bank = $a?->bank_account ? (app(Pii::class)->decryptJson($a->bank_account) ?: []) : [];
        $info = $a?->business_info ? (app(Pii::class)->decryptJson($a->business_info) ?: []) : [];
        $holderOk = $a && $a->kyc_status === 'verified';
        return [
            'status' => $a->status ?? 'none', 'seller_type' => $a->seller_type ?? null,
            'bank' => $bank['bank'] ?? null, 'bank_name' => isset($bank['bank']) ? (Refunds::BANKS[$bank['bank']] ?? $bank['bank']) : null,
            'account_masked' => isset($bank['number']) ? Pii::maskAccount($bank['number']) : null,
            'holder' => $a?->holder_name ? Pii::maskName($a->holder_name) : null,
            'business' => $a?->seller_type === 'business' ? array_intersect_key($info, array_flip(['company_name', 'representative', 'business_number', 'phone', 'address', 'mail_order_number'])) : null,
            'email' => $info['email'] ?? null,
            'last_error' => $a->last_error ?? null,
            'banks' => collect(Refunds::BANKS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values()->all(),
            // 디자인의 확인 목록
            'checks' => [
                ['key' => 'identity', 'label' => '셀러 본인인증', 'value' => $identity['verified'] ? ($identity['name'] ?? '') : '본인인증이 필요해요', 'state' => $identity['verified'] ? 'ok' : 'todo'],
                ['key' => 'holder', 'label' => '예금주 확인', 'value' => $a?->holder_name ? Pii::maskName($a->holder_name) : '계좌를 등록해 주세요',
                    'state' => $holderOk ? 'ok' : ($a && $a->kyc_status === 'mismatch' ? 'bad' : 'todo')],
                ['key' => 'partner', 'label' => '지급대행 셀러 등록', 'value' => $a?->provider_seller_id ? '등록 완료' : ($holderOk ? '등록 대기' : '예금주 확인 뒤 진행'),
                    'state' => $a?->provider_seller_id ? 'ok' : 'todo'],
            ],
            'payout_provider' => app(PayoutProviders::class)->name(),
        ];
    }

    /**
     * 정산 계좌 저장. 개인 판매자: bank · number. 사업자: + business{company_name, representative, business_number, phone, address, mail_order_number?}
     */
    public function save(int $artist, array $input): array
    {
        $v = Validator::make($input, [
            'seller_type' => ['required', 'in:business,individual'],
            'bank' => ['required', 'string', 'in:'.implode(',', array_keys(Refunds::BANKS))],
            'number' => ['required', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:150'],
            'business.company_name' => ['required_if:seller_type,business', 'nullable', 'string', 'max:60'],
            'business.representative' => ['required_if:seller_type,business', 'nullable', 'string', 'max:30'],
            'business.business_number' => ['required_if:seller_type,business', 'nullable', 'string', 'max:20'],
            'business.phone' => ['required_if:seller_type,business', 'nullable', 'string', 'max:20'],
            'business.address' => ['required_if:seller_type,business', 'nullable', 'string', 'max:200'],
            'business.mail_order_number' => ['nullable', 'string', 'max:40'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_SELLER', $v->errors()->first() ?: '입력 내용을 확인해 주세요.');
        $in = $v->validated();
        $number = preg_replace('/\D/', '', (string) $in['number']);
        if (!preg_match('/^\d{8,16}$/', $number)) $this->fail(422, 'INVALID_ACCOUNT', '계좌번호를 확인해 주세요.');
        $user = $this->db()->table('starttoo_users')->where('id', $artist)->first(['id', 'artist_status']);
        if (!$user) $this->fail(404, 'USER_NOT_FOUND', '회원을 찾을 수 없어요.');
        if ($user->artist_status === 'revoked') $this->fail(403, 'ARTIST_REVOKED', '작가 자격이 철회돼 정산 계좌를 바꿀 수 없어요.');
        $identity = app(IdentityVerifications::class);
        $realName = $identity->realName($artist);
        if (!$realName) $this->fail(409, 'IDENTITY_REQUIRED', '본인인증을 먼저 해 주세요.');
        $business = $in['seller_type'] === 'business' ? array_map(fn ($s) => is_string($s) ? trim($s) : $s, (array) ($in['business'] ?? [])) : null;
        $brn = $business ? preg_replace('/\D/', '', (string) $business['business_number']) : null;
        if ($business && !preg_match('/^\d{10}$/', (string) $brn)) $this->fail(422, 'INVALID_BRN', '사업자등록번호 10자리를 확인해 주세요.');
        $birth = $this->birth($artist);

        // 1) 예금주 조회(결제대행사). 결제대행사 미설정(manual)이면 운영이 확인하도록 대기
        $platform = app(PortonePlatform::class);
        $holder = null;
        $verificationId = null;
        $error = null;
        if ($platform->configured()) {
            try {
                [$holder, $verificationId] = $platform->holder($in['bank'], $number, $business ? null : $birth, $business ? $brn : null);
            } catch (PortoneException $e) {
                $error = $e->type === 'PLATFORM_NOT_SUPPORTED_BANK' ? '지원하지 않는 은행이에요.' : '예금주를 확인하지 못했어요. 계좌번호를 확인해 주세요.';
                Log::info('starttoo seller holder check failed', ['artist' => $artist, 'type' => $e->type]);
            }
        }
        // 2) 이름 대조: 본인 또는 본인 사업자 명의만
        $normalize = fn (?string $s) => preg_replace('/\s|\(주\)|주식회사|㈜/u', '', (string) $s);
        $match = $holder !== null && (
            $normalize($holder) === $normalize($realName)
            || ($business && ($normalize($holder) === $normalize($business['company_name']) || $normalize($holder) === $normalize($business['representative'])))
        );
        $kyc = $holder === null ? ($error ? 'error' : 'pending') : ($match ? 'verified' : 'mismatch');
        if ($holder !== null && !$match) $error = '예금주('.Pii::maskName($holder).')가 본인인증 이름과 달라요. 본인 명의 계좌를 등록해 주세요.';

        $before = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first();
        $oldBank = $before?->bank_account ? (app(Pii::class)->decryptJson($before->bank_account) ?: []) : [];
        $changed = $before && (($oldBank['number'] ?? null) !== $number || ($oldBank['bank'] ?? null) !== $in['bank']);
        $row = [
            'seller_type' => $in['seller_type'], 'partner_type' => $business ? 'BUSINESS' : 'WHT_PAYER',
            'bank_account' => app(Pii::class)->encryptJson(['bank' => $in['bank'], 'number' => $number, 'holder' => $holder]),
            'bank_code' => $in['bank'], 'account_last4' => substr($number, -4), 'holder_name' => $holder,
            'holder_verified_at' => $match ? now() : null, 'kyc_status' => $kyc,
            'business_info' => app(Pii::class)->encryptJson(($business ? $business + ['business_number' => $brn] : []) + ['email' => mb_strtolower(trim($in['email']))]),
            'ci_hash' => $this->db()->table('starttoo_identity_verifications')->where('user_id', $artist)->value('person_hash'),
            'last_error' => $error, 'updated_at' => now(),
        ] + ($changed ? ['account_changed_at' => now()] : []);
        if ($before) $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->update($row);
        else $this->db()->table('starttoo_seller_accounts')->insert($row + ['artist_id' => $artist, 'status' => 'draft', 'created_at' => now()]);

        // 3) 파트너 등록 · 4) 승인 판단
        if ($match) $this->syncPartner($artist, $verificationId);
        $this->refreshStatus($artist);
        if ($error) $this->fail(422, $kyc === 'mismatch' ? 'HOLDER_MISMATCH' : 'HOLDER_CHECK_FAILED', $error, ['seller' => $this->view($artist)]);
        return $this->view($artist);
    }

    /** 결제대행사 파트너 등록 · 수정. 실패하면 last_error 에 남기고 운영이 다시 시도한다 */
    public function syncPartner(int $artist, ?string $verificationId = null): bool
    {
        $platform = app(PortonePlatform::class);
        if (app(PayoutProviders::class)->name() !== 'portone') return false;
        $a = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first();
        if (!$a || $a->kyc_status !== 'verified') return false;
        $bank = app(Pii::class)->decryptJson($a->bank_account) ?: [];
        $info = $a->business_info ? (app(Pii::class)->decryptJson($a->business_info) ?: []) : [];
        $realName = app(IdentityVerifications::class)->realName($artist) ?? '';
        $phone = $this->phone($artist);
        $email = (string) ($info['email'] ?? '');
        $type = $a->seller_type === 'business'
            ? ['business' => array_filter([
                'companyName' => $info['company_name'] ?? '', 'businessRegistrationNumber' => $info['business_number'] ?? '',
                'representativeName' => $info['representative'] ?? '', 'companyAddress' => $info['address'] ?? null,
            ])]
            : ['whtPayer' => array_filter(['birthdate' => $this->birth($artist)])];
        try {
            $partner = $platform->upsertPartner(PayoutProviders::partnerId($artist), [
                'name' => $a->seller_type === 'business' ? ($info['company_name'] ?? $realName) : $realName,
                'contact' => array_filter(['name' => $realName, 'email' => $email, 'phoneNumber' => $phone]),
                'account' => array_filter(['bank' => $bank['bank'] ?? '', 'currency' => 'KRW', 'number' => $bank['number'] ?? '',
                    'holder' => $bank['holder'] ?? $realName, 'accountVerificationId' => $verificationId]),
                'type' => $type, 'memo' => 'STARTTOO 작가 #'.$artist,
            ]);
            $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->update([
                'provider' => 'portone', 'provider_seller_id' => (string) ($partner['id'] ?? PayoutProviders::partnerId($artist)),
                'provider_synced_at' => now(), 'last_error' => null, 'updated_at' => now(),
            ]);
            return true;
        } catch (\Throwable $e) {
            Log::warning('starttoo partner sync failed', ['artist' => $artist, 'error' => $e->getMessage()]);
            $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->update(['last_error' => '지급대행 셀러 등록 실패 · 운영이 확인해요', 'updated_at' => now()]);
            return false;
        }
    }

    /** 작가 승인 + 예금주 일치 + (portone 이면) 파트너 등록 → approved */
    public function refreshStatus(int $artist): string
    {
        $a = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first();
        if (!$a) return 'none';
        $artistOk = $this->db()->table('starttoo_users')->where('id', $artist)->value('artist_status') === 'approved';
        $partnerOk = app(PayoutProviders::class)->name() !== 'portone' || (bool) $a->provider_seller_id;
        $status = $a->status === 'suspended' ? 'suspended'
            : ($a->kyc_status === 'verified' && $partnerOk ? ($artistOk ? 'approved' : 'requested') : ($a->kyc_status === 'mismatch' ? 'rejected' : 'requested'));
        $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->update([
            'status' => $status, 'approved_at' => $status === 'approved' ? ($a->approved_at ?? now()) : $a->approved_at, 'updated_at' => now(),
        ]);
        return $status;
    }

    /** 운영: 예금주를 서류로 확인한 경우(결제대행사 조회 불가 은행 등) 수동 확인 */
    public function confirmHolderManually(int $artist, string $holder): void
    {
        $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->update([
            'holder_name' => $holder, 'kyc_status' => 'verified', 'holder_verified_at' => now(), 'last_error' => null, 'updated_at' => now(),
        ]);
        $this->syncPartner($artist);
        $this->refreshStatus($artist);
    }

    private function birth(int $artist): ?string
    {
        $enc = $this->db()->table('starttoo_identity_verifications')->where('user_id', $artist)->value('birth_enc');
        if (!$enc) return null;
        try {
            return Carbon::createFromFormat('!Y-m-d', Crypt::decryptString($enc))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function phone(int $artist): ?string
    {
        $enc = $this->db()->table('starttoo_identity_verifications')->where('user_id', $artist)->value('phone_enc');
        try {
            return $enc ? preg_replace('/\D/', '', Crypt::decryptString($enc)) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
