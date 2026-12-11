<?php

namespace App\Services\Starttoo;

use Illuminate\Support\Facades\Http;

/**
 * 포트원 V2 파트너 정산 자동화(Platform) API 클라이언트. 결제(PaymentGateway)와 같은 API Secret 을 쓴다.
 * 공식 스펙: developers.portone.io v2.openapi.json(2026-12-11 확인).
 * - 테스트 데이터는 ?test=true 로 라이브와 완전히 분리된다(STARTTOO_PORTONE_TEST_MODE).
 * - 실제 이체(지급)는 포트원 콘솔 일괄 이체(OTP 인증)에서 실행한다 — API 로 지급을 만들거나 실행할 수 없다.
 *   그래서 우리는 정산건(수기)을 등록하고, 상태(PAID_OUT 등)를 다시 읽어 반영한다.
 */
class PortonePlatform
{
    private function config(string $key): string { return (string) config("starttoo.portone.{$key}"); }

    public function configured(): bool { return $this->config('api_secret') !== ''; }

    private function test(): bool { return (bool) config('starttoo.portone.test_mode'); }

    private function http()
    {
        if (!$this->configured()) throw new \RuntimeException('결제대행 키가 설정되지 않았어요(STARTTOO_PORTONE_API_SECRET).');
        return Http::baseUrl(rtrim($this->config('base_url'), '/'))
            ->withHeaders(['Authorization' => 'PortOne '.$this->config('api_secret')])
            ->withQueryParameters(['test' => $this->test() ? 'true' : 'false'])
            ->acceptJson()->timeout(20)->retry(2, 400, throw: false);
    }

    // ── 예금주 · 파트너 ─────────────────────────────

    /**
     * 예금주 조회. 개인은 생년월일(yyyy-MM-dd), 사업자는 사업자등록번호로 실명까지 대조된다.
     * 반환: [holderName, accountVerificationId]
     */
    public function holder(string $bank, string $number, ?string $birthdate = null, ?string $brn = null): array
    {
        $query = array_filter(['birthdate' => $birthdate, 'businessRegistrationNumber' => $brn ? preg_replace('/\D/', '', $brn) : null]);
        $res = $this->http()->get('/platform/bank-accounts/'.rawurlencode($bank).'/'.rawurlencode(preg_replace('/\D/', '', $number)).'/holder', $query);
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '예금주를 확인하지 못했어요.');
        return [(string) $res->json('holderName'), (string) $res->json('accountVerificationId')];
    }

    /** 파트너 생성 또는 수정. $type = ['business' => [...]] · ['whtPayer' => [...]] · ['nonWhtPayer' => [...]] */
    public function upsertPartner(string $id, array $body): array
    {
        $existing = $this->http()->get('/platform/partners/'.rawurlencode($id));
        if ($existing->successful()) {
            $patch = array_intersect_key($body, array_flip(['name', 'contact', 'account', 'type', 'memo', 'tags', 'userDefinedProperties']));
            $res = $this->http()->patch('/platform/partners/'.rawurlencode($id), $patch + ['isForTest' => $this->test()]);
        } else {
            $res = $this->http()->post('/platform/partners', ['id' => $id, 'defaultContractId' => $this->config('platform_contract_id'), 'tags' => []]
                + $body + ['isForTest' => $this->test()]);
        }
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '셀러 등록에 실패했어요.');
        return (array) ($res->json('partner') ?? []);
    }

    public function partner(string $id): ?array
    {
        $res = $this->http()->get('/platform/partners/'.rawurlencode($id));
        if ($res->status() === 404) return null;
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '');
        return $res->json();
    }

    /**
     * 기본 계약. 플랫폼 수수료는 우리 원장에서 이미 뺐으므로 0%, 정산 주기는 수기 정산일(매일 · 지연 1일)로 둔다.
     * (수기 정산건은 settlementDate 를 직접 정한다.)
     */
    public function ensureContract(): array
    {
        $id = $this->config('platform_contract_id');
        $res = $this->http()->get('/platform/contracts/'.rawurlencode($id));
        if ($res->successful()) return $res->json();
        $res = $this->http()->post('/platform/contracts', [
            'id' => $id, 'name' => 'STARTTOO 기본', 'memo' => '수수료는 STARTTOO 원장에서 계산 · 수기 정산건만 사용',
            'platformFee' => ['fixedRate' => 0],
            'settlementCycle' => ['lagDays' => 1, 'datePolicy' => 'HOLIDAY_AFTER', 'method' => ['daily' => (object) []]],
            'platformFeeVatPayer' => 'PARTNER', 'subtractPaymentVatAmount' => false, 'isForTest' => $this->test(),
        ]);
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '계약을 만들지 못했어요.');
        return (array) $res->json('contract');
    }

    public function setting(): array
    {
        $res = $this->http()->get('/platform/setting');
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '');
        return $res->json() ?? [];
    }

    /** 원천징수는 지급 단계에서 포트원이 계산 · 차감하게 한다(deductWht) */
    public function configureSetting(): array
    {
        $res = $this->http()->patch('/platform/setting', ['deductWht' => true, 'defaultDepositMemo' => 'STARTTOO 정산', 'defaultWithdrawalMemo' => 'STARTTOO 정산']);
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '');
        return $res->json() ?? [];
    }

    // ── 정산건 ─────────────────────────────

    /** 수기 정산건: 우리 원장의 작가 지급액(원천징수 전)을 그대로 등록. id 는 우리가 정해 중복 등록을 막는다 */
    public function manualTransfer(string $id, string $partnerId, int $amount, string $settlementDate, string $memo): array
    {
        $res = $this->http()->post('/platform/transfers/manual', [
            'id' => $id, 'partnerId' => $partnerId, 'settlementAmount' => $amount, 'settlementDate' => $settlementDate,
            'memo' => mb_substr($memo, 0, 200), 'isForTest' => $this->test(),
        ]);
        if ($res->status() === 409 || in_array($res->json('type'), ['PLATFORM_TRANSFER_ID_ALREADY_USED', 'PLATFORM_TRANSFER_ALREADY_EXISTS'], true)) {
            return $this->transfer($id) ?? ['id' => $id];
        }
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '정산건을 등록하지 못했어요.');
        return (array) $res->json('transfer');
    }

    public function transfer(string $id): ?array
    {
        $res = $this->http()->get('/platform/transfers/'.rawurlencode($id));
        if ($res->status() === 404) return null;
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '');
        return $res->json();
    }

    /** 지급 전(SCHEDULED · IN_PROCESS) 정산건만 지울 수 있다 */
    public function deleteTransfer(string $id): bool
    {
        $res = $this->http()->delete('/platform/transfers/'.rawurlencode($id));
        return $res->successful() || $res->status() === 404;
    }

    /** 파트너 · 정산일의 정산내역(지급 실패 사유 확인용) */
    public function partnerSettlements(string $partnerId, string $date): array
    {
        $res = $this->http()->get('/platform/partner-settlements', ['requestBody' => json_encode([
            'page' => ['number' => 0, 'size' => 20], 'filter' => ['partnerIds' => [$partnerId], 'settlementDates' => [$date]],
        ])]);
        if (!$res->successful()) throw new PortoneException($res->json('type') ?? 'HTTP_'.$res->status(), $res->json('message') ?? '');
        return (array) ($res->json('items') ?? []);
    }

    /** 지급 내역(원천징수액 확인용) */
    public function payouts(string $partnerId, string $from, string $until): array
    {
        $res = $this->http()->get('/platform/payouts', ['requestBody' => json_encode([
            'page' => ['number' => 0, 'size' => 50],
            'filter' => ['partnerIds' => [$partnerId], 'criteria' => ['timestampRange' => ['from' => $from, 'until' => $until]]],
        ])]);
        if (!$res->successful()) return [];
        return (array) ($res->json('items') ?? []);
    }
}
