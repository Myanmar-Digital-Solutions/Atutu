<?php

namespace App\Modules\Shared\Support;

use App\Modules\Donations\Models\Donation;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Savings\Models\SavingsTransaction;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Support\Money;
use App\Modules\Wallet\Support\WalletTransactionPresenter;
use Illuminate\Support\Carbon;

/**
 * Record rows the admin console can open in detail without their own page.
 *
 * Ledger entries, receipts and audit rows are listed by the dozen but never had
 * a show route, so the row itself is the only place their data appears. Each
 * definition lists the fields to reveal, which keeps the inspector from dumping
 * whatever a model happens to carry.
 */
final class AdminRecordDetails
{
    /**
     * @return array<string, array{model: class-string, name: string, loads: list<string>, present: callable}>
     */
    public static function definitions(): array
    {
        return [
            'donation' => [
                'model' => Donation::class,
                'name' => 'Donation receipt',
                'loads' => ['campaign', 'user', 'refundedBy'],
                'present' => fn (Donation $record): array => self::donation($record),
            ],
            'wallet-transaction' => [
                'model' => WalletTransaction::class,
                'name' => 'Wallet ledger entry',
                'loads' => ['user', 'wallet', 'counterpartyWallet.user', 'reference'],
                'present' => fn (WalletTransaction $record): array => self::walletTransaction($record),
            ],
            'loyalty-transaction' => [
                'model' => LoyaltyTransaction::class,
                'name' => 'Loyalty ledger entry',
                'loads' => ['user', 'order'],
                'present' => fn (LoyaltyTransaction $record): array => self::loyaltyTransaction($record),
            ],
            'savings-transaction' => [
                'model' => SavingsTransaction::class,
                'name' => 'Savings ledger entry',
                'loads' => ['account', 'user'],
                'present' => fn (SavingsTransaction $record): array => self::savingsTransaction($record),
            ],
            'audit-log' => [
                'model' => AuditLog::class,
                'name' => 'Audit entry',
                'loads' => ['actor'],
                'present' => fn (AuditLog $record): array => self::auditLog($record),
            ],
            'moment-reaction' => [
                'model' => MomentReaction::class,
                'name' => 'Moment reaction',
                'loads' => ['user', 'moment'],
                'present' => fn (MomentReaction $record): array => self::momentReaction($record),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null null when the type or row does not exist
     */
    public static function show(string $slug, int $id): ?array
    {
        $definition = self::definitions()[$slug] ?? null;

        if ($definition === null) {
            return null;
        }

        $model = $definition['model'];
        $record = $model::query()->with($definition['loads'])->find($id);

        if ($record === null) {
            return null;
        }

        return $definition['present']($record) + [
            'slug' => $slug,
            'id' => $record->getKey(),
            'name' => $definition['name'],
            'record_url' => route('admin.records.show', ['record' => $slug, 'id' => $record->getKey()]),
        ];
    }

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * @return array<string, mixed>
     */
    private static function donation(Donation $record): array
    {
        $donor = $record->anonymous ? null : $record->user;

        return [
            'title' => $record->reference ?: ('Receipt #'.$record->id),
            'badge' => [
                'label' => ucfirst($record->status),
                'tone' => $record->isRefunded() ? 'is-red' : 'is-green',
            ],
            'fields' => self::fields([
                self::field('Receipt', '#'.$record->id, ['mono' => true]),
                self::field('Campaign', $record->campaign?->title, [
                    'href' => $record->campaign ? route('admin.donations.show', $record->campaign) : null,
                ]),
                self::field('Organization', $record->campaign?->organization),
                self::field('Donor', $record->anonymous
                    ? 'Anonymous'
                    : ($record->user?->displayName() ?? 'Deleted member'), [
                        'href' => $donor ? route('admin.users.show', $donor) : null,
                    ]),
                self::field('Donor contact', $donor?->phone, ['mono' => true]),
                self::field('Amount', Money::format($record->amount, $record->currency)),
                self::field('Recurring plan', $record->recurring_plan_id ? '#'.$record->recurring_plan_id : null, ['mono' => true]),
                self::field('Message', $record->message, ['full' => true]),
                self::field('Refund reason', $record->refund_reason, ['full' => true]),
                self::field('Refunded by', $record->refundedBy?->displayName(), [
                    'href' => $record->refundedBy ? route('admin.users.show', $record->refundedBy) : null,
                ]),
                self::field('Refunded at', self::stamp($record->refunded_at)),
                self::field('Received', self::stamp($record->created_at)),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function walletTransaction(WalletTransaction $record): array
    {
        $detail = (new WalletTransactionPresenter)->present($record);
        $wallet = $record->wallet;
        $counterparty = $detail['counterparty_user'] ?? null;
        $walletLabel = null;

        if ($wallet !== null) {
            $walletLabel = $wallet->isSystem()
                ? $wallet->label()
                : 'Wallet #'.$wallet->id.' · '.Money::label($wallet->currency);
        }

        return [
            'title' => 'Entry #'.$record->id,
            'badge' => [
                'label' => ucfirst((string) $record->type),
                'tone' => $detail['signed_amount'] >= 0 ? 'is-green' : 'is-red',
            ],
            'fields' => self::fields([
                self::field('Customer', $record->user?->displayName() ?? ($wallet?->isSystem() ? 'System treasury' : 'Deleted member'), [
                    'href' => $record->user ? route('admin.users.show', $record->user) : null,
                ]),
                self::field('Wallet', $walletLabel, [
                    'href' => $wallet !== null && ! $wallet->isSystem() ? route('admin.wallets.show', $wallet) : null,
                    'mono' => $wallet?->isSystem() === true,
                ]),
                self::field('Amount', ($detail['signed_amount'] >= 0 ? '+' : '−')
                    .Money::format(abs((int) $detail['signed_amount']), $record->currency)),
                self::field('Balance before', number_format((int) $detail['balance_before']).' '
                    .Money::label($record->currency)),
                self::field('Balance after', number_format((int) $record->balance_after).' '
                    .Money::label($record->currency)),
                self::field('Reason', self::humanize($record->reason)),
                self::field('Counterparty', $detail['counterparty'], [
                    'href' => empty($counterparty['id']) ? null : route('admin.users.show', $counterparty['id']),
                ]),
                self::field('Payment method', $detail['payment_method']),
                self::field('Fee', $detail['fee'] > 0 ? Money::format((int) $detail['fee'], $record->currency) : null),
                self::field('Entry group', $record->entry_group, ['mono' => true]),
                self::field('Reverses', $record->reverses_transaction_id ? '#'.$record->reverses_transaction_id : null, ['mono' => true]),
                self::field('Linked record', $detail['reference_type'] === null
                    ? null
                    : $detail['reference_type'].' #'.$detail['reference_id'], ['mono' => true]),
                self::field('Linked number', $detail['reference_number'], ['mono' => true]),
                self::field('Linked status', self::humanize($detail['reference_status'])),
                self::field('Description', $record->description, ['full' => true]),
                self::field('Metadata', self::json($record->metadata), ['code' => true, 'full' => true]),
                self::field('Booked', self::stamp($record->created_at)),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loyaltyTransaction(LoyaltyTransaction $record): array
    {
        return [
            'title' => 'Entry #'.$record->id,
            'badge' => [
                'label' => ($record->points >= 0 ? '+' : '−').number_format(abs((int) $record->points)).' pts',
                'tone' => $record->points >= 0 ? 'is-green' : 'is-red',
            ],
            'fields' => self::fields([
                self::field('Member', $record->user?->displayName() ?? 'Deleted member', [
                    'href' => $record->user_id ? route('admin.loyalty.show', $record->user_id) : null,
                ]),
                self::field('Points', ($record->points >= 0 ? '+' : '−').number_format(abs((int) $record->points))),
                self::field('Balance after', number_format((int) $record->balance_after)),
                self::field('Value spent', $record->spend_amount > 0
                    ? Money::format((int) $record->spend_amount, Money::walletCode())
                    : null),
                self::field('Reason', self::humanize($record->reason)),
                self::field('Source', self::humanize($record->source)),
                self::field('Source record', $record->source_id ? '#'.$record->source_id : null, ['mono' => true]),
                self::field('Order', $record->order?->number, [
                    'href' => $record->order ? route('admin.shop.orders.show', $record->order) : null,
                    'mono' => true,
                ]),
                self::field('Note', $record->note, ['full' => true]),
                self::field('Booked', self::stamp($record->created_at)),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function savingsTransaction(SavingsTransaction $record): array
    {
        $currency = $record->account?->currency;

        return [
            'title' => 'Entry #'.$record->id,
            'badge' => [
                'label' => ucfirst($record->type),
                'tone' => match ($record->type) {
                    SavingsTransaction::TYPE_DEPOSIT => 'is-green',
                    SavingsTransaction::TYPE_INTEREST => 'is-violet',
                    SavingsTransaction::TYPE_WITHDRAWAL => 'is-red',
                    default => 'is-gray',
                },
            ],
            'fields' => self::fields([
                self::field('Account', $record->account?->number, [
                    'href' => $record->account ? route('admin.savings.accounts.show', $record->account) : null,
                    'mono' => true,
                ]),
                self::field('Account name', $record->account?->name),
                self::field('Holder', $record->user?->displayName() ?? 'Deleted member', [
                    'href' => $record->user_id ? route('admin.users.show', $record->user_id) : null,
                ]),
                self::field('Holder contact', $record->user?->phone, ['mono' => true]),
                self::field('Amount', $currency === null
                    ? number_format((int) $record->amount)
                    : Money::format((int) $record->amount, $currency)),
                self::field('Balance after', $currency === null
                    ? number_format((int) $record->balance_after)
                    : Money::format((int) $record->balance_after, $currency)),
                self::field('Description', $record->description, ['full' => true]),
                self::field('Metadata', self::json($record->metadata), ['code' => true, 'full' => true]),
                self::field('Booked', self::stamp($record->created_at)),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function auditLog(AuditLog $record): array
    {
        return [
            'title' => $record->action,
            'badge' => ['label' => 'Audit', 'tone' => 'is-blue'],
            'fields' => self::fields([
                self::field('Entry', '#'.$record->id, ['mono' => true]),
                self::field('Actor', $record->actor?->displayName() ?? 'System', [
                    'href' => $record->actor ? route('admin.users.show', $record->actor) : null,
                ]),
                self::field('Actor contact', $record->actor?->phone, ['mono' => true]),
                self::field('Subject', $record->subject_type === null
                    ? null
                    : class_basename($record->subject_type).' #'.$record->subject_id, ['mono' => true]),
                self::field('IP address', $record->ip_address, ['mono' => true]),
                self::field('Request ID', $record->request_id, ['mono' => true]),
                self::field('User agent', $record->user_agent, ['full' => true]),
                self::field('Metadata', self::json($record->metadata), ['code' => true, 'full' => true]),
                self::field('Recorded', self::stamp($record->created_at, true)),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function momentReaction(MomentReaction $record): array
    {
        return [
            'title' => ucfirst($record->type).' · Moment #'.$record->moment_id,
            'badge' => ['label' => ucfirst($record->type), 'tone' => 'is-violet'],
            'fields' => self::fields([
                self::field('Reaction', '#'.$record->id, ['mono' => true]),
                self::field('Member', $record->user?->displayName() ?? 'Deleted member', [
                    'href' => $record->user_id ? route('admin.users.show', $record->user_id) : null,
                ]),
                self::field('Member contact', $record->user?->phone, ['mono' => true]),
                self::field('Moment', 'Moment #'.$record->moment_id, [
                    'href' => $record->moment_id ? route('admin.moments.show', $record->moment_id) : null,
                ]),
                self::field('Moment body', $record->moment?->body ?: '[media only]', ['full' => true]),
                self::field('Reacted', self::stamp($record->created_at, true)),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @param  array{href?: string|null, mono?: bool, code?: bool, full?: bool}  $options
     * @return array<string, mixed>|null
     */
    private static function field(string $label, mixed $value, array $options = []): ?array
    {
        if (is_array($value)) {
            $value = $value === [] ? null : self::json($value);
        }

        if ($value instanceof Carbon) {
            $value = self::stamp($value);
        }

        if (is_bool($value)) {
            $value = $value ? 'Yes' : 'No';
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return array_merge(
            ['label' => $label, 'value' => (string) $value],
            array_filter($options, fn (mixed $option): bool => $option !== null && $option !== false),
        );
    }

    /**
     * @param  list<array<string, mixed>|null>  $fields
     * @return list<array<string, mixed>>
     */
    private static function fields(array $fields): array
    {
        return array_values(array_filter($fields));
    }

    private static function humanize(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : ucfirst(str_replace('_', ' ', $value));
    }

    /**
     * @param  array<array-key, mixed>|null  $metadata
     */
    private static function json(?array $metadata): ?string
    {
        if (empty($metadata)) {
            return null;
        }

        return (string) json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function stamp(?Carbon $moment, bool $withSeconds = false): ?string
    {
        return $moment?->format($withSeconds ? 'M j, Y H:i:s' : 'M j, Y H:i');
    }
}
