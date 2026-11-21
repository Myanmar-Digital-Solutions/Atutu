<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeSignatureRequest;
use App\Modules\Users\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Hook between trade contracts and an external signature provider. Internal
 * two-party signing stays authoritative: a signed callback simply calls
 * ContractService::sign() with the pre-approved signer, so both hashes stay
 * consistent.
 */
class ESignatureService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly ContractService $contracts,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    public function request(
        User $actor,
        TradeContract $contract,
        string $provider,
        ?int $signerUserId = null,
    ): TradeSignatureRequest {
        $providers = array_values((array) config('atutu.trades.esign.providers', ['internal']));

        if (! in_array($provider, $providers, true)) {
            throw ValidationException::withMessages([
                'provider' => ['Choose a supported signature provider.'],
            ]);
        }

        $side = $this->sideFor($actor, $contract);

        if ($side === null) {
            throw new AccessDeniedHttpException('Only the contracting organizations can request signatures.');
        }

        if (in_array($contract->status, [TradeContract::STATUS_TERMINATED, TradeContract::STATUS_COMPLETED], true)) {
            throw ValidationException::withMessages([
                'contract' => ['This contract can no longer be signed.'],
            ]);
        }

        $organizationId = $side === 'buyer' ? $contract->buyer_org_id : $contract->seller_org_id;
        $alreadySigned = $side === 'buyer'
            ? $contract->buyer_signed_at !== null
            : $contract->seller_signed_at !== null;

        if ($alreadySigned) {
            throw ValidationException::withMessages([
                'contract' => ['Your organization has already signed this contract.'],
            ]);
        }

        $organization = TradeOrganization::query()->findOrFail($organizationId);
        $signer = $signerUserId === null
            ? $actor
            : User::query()->findOrFail($signerUserId);

        if (! $this->access->canManage($signer, $organization)) {
            throw ValidationException::withMessages([
                'signer_user_id' => ['The signer must be an owner or admin of the signing organization.'],
            ]);
        }

        $open = TradeSignatureRequest::query()
            ->where('contract_id', $contract->id)
            ->where('signer_org_id', $organization->id)
            ->open()
            ->first();

        if ($open !== null) {
            return $open->load(['contract', 'signerOrg', 'signerUser']);
        }

        $request = TradeSignatureRequest::query()->create([
            'contract_id' => $contract->id,
            'provider' => $provider,
            'provider_reference' => $this->nextReference(),
            'status' => TradeSignatureRequest::STATUS_SENT,
            'signer_org_id' => $organization->id,
            'signer_user_id' => $signer->id,
            'document_hash' => $this->documentHash($contract),
            'request_payload' => [
                'contract_number' => $contract->number,
                'side' => $side,
                'signer_name' => $signer->displayName(),
                'signer_email' => $signer->email,
            ],
        ]);

        $this->audit->record($request, 'esign.requested', $actor, (int) $organization->id, null, $request->status, null, [
            'provider' => $provider,
            'side' => $side,
        ]);

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) ($side === 'buyer' ? $contract->seller_org_id : $contract->buyer_org_id)),
            'trade.esign_requested',
            'Contract signature requested',
            'Contract '.$contract->number.' was sent for e-signature.',
            ['trade_signature_request_id' => $request->id, 'trade_contract_id' => $contract->id],
        );

        return $request->refresh()->load(['contract', 'signerOrg', 'signerUser']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload, ?string $signature, string $rawBody = ''): TradeSignatureRequest
    {
        $secret = (string) config('atutu.trades.esign.webhook_secret');

        if ($secret === '') {
            throw new AccessDeniedHttpException('E-signature callbacks are not configured.');
        }

        // Sign over the exact bytes received: re-encoding the parsed payload
        // would accept bodies whose key order or whitespace differs from what
        // the provider actually signed.
        $expected = hash_hmac('sha256', $rawBody, $secret);

        if (! is_string($signature) || ! hash_equals($expected, $signature)) {
            throw new AccessDeniedHttpException('Invalid signature callback.');
        }

        $reference = trim((string) ($payload['provider_reference'] ?? $payload['reference'] ?? ''));
        $status = (string) ($payload['status'] ?? '');

        if ($reference === '' || ! in_array($status, [
            TradeSignatureRequest::STATUS_SIGNED,
            TradeSignatureRequest::STATUS_DECLINED,
            TradeSignatureRequest::STATUS_FAILED,
        ], true)) {
            throw ValidationException::withMessages([
                'payload' => ['A provider reference and a signed, declined or failed status are required.'],
            ]);
        }

        $request = TradeSignatureRequest::query()
            ->where('provider_reference', $reference)
            ->firstOrFail();

        if ($request->isSettled()) {
            return $request->load(['contract', 'signerOrg', 'signerUser']);
        }

        $from = $request->status;
        $request->forceFill([
            'status' => $status,
            'signed_at' => $status === TradeSignatureRequest::STATUS_SIGNED ? now() : null,
            'response_payload' => $payload,
            'error_message' => $status === TradeSignatureRequest::STATUS_SIGNED
                ? null
                : Str::limit((string) ($payload['message'] ?? 'Provider reported '.$status.'.'), 480),
        ])->save();

        if ($status === TradeSignatureRequest::STATUS_SIGNED) {
            $signer = $request->signerUser()->first();
            $contract = $request->contract()->firstOrFail();

            if ($signer !== null) {
                try {
                    $this->contracts->sign($signer, $contract, (string) ($payload['signer_name'] ?? $signer->displayName()));
                } catch (ValidationException) {
                    // Already signed through another channel; keep the callback idempotent.
                }
            }
        }

        $this->audit->record($request, 'esign.callback', null, (int) $request->signer_org_id, $from, $status, null, [
            'provider' => $request->provider,
        ]);

        return $request->refresh()->load(['contract', 'signerOrg', 'signerUser']);
    }

    public function assertCanView(User $actor, TradeSignatureRequest $request): void
    {
        abort_if(! $this->access->canViewContract($actor, $request->contract()->firstOrFail()), 403);
    }

    private function sideFor(User $actor, TradeContract $contract): ?string
    {
        if ($contract->buyer_org_id !== null) {
            $buyer = $contract->buyerOrg()->first();
            if ($buyer !== null && $this->access->canManage($actor, $buyer)) {
                return 'buyer';
            }
        }

        if ($contract->seller_org_id !== null) {
            $seller = $contract->sellerOrg()->first();
            if ($seller !== null && $this->access->canManage($actor, $seller)) {
                return 'seller';
            }
        }

        return null;
    }

    private function documentHash(TradeContract $contract): string
    {
        return hash('sha256', json_encode([
            'number' => $contract->number,
            'type' => $contract->type,
            'currency' => $contract->currency,
            'value' => (int) $contract->value,
            'buyer_org_id' => $contract->buyer_org_id,
            'seller_org_id' => $contract->seller_org_id,
            'starts_at' => optional($contract->starts_at)->toIso8601String(),
            'ends_at' => optional($contract->ends_at)->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES));
    }

    private function nextReference(): string
    {
        do {
            $reference = 'ESG-'.now()->format('ymd').'-'.strtoupper(Str::random(8));
        } while (TradeSignatureRequest::query()->where('provider_reference', $reference)->exists());

        return $reference;
    }
}
