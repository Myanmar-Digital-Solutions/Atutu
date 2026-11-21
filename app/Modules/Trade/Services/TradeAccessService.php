<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Single source of truth for organization scope. Controllers never trust a
 * client-supplied organization id without resolving it through here.
 */
class TradeAccessService
{
    /**
     * @return Collection<int, TradeOrganizationMember>
     */
    public function memberships(User $user): Collection
    {
        return TradeOrganizationMember::query()
            ->with('organization')
            ->where('user_id', $user->id)
            ->where('status', TradeOrganizationMember::STATUS_ACTIVE)
            ->get()
            ->filter(fn (TradeOrganizationMember $member) => $member->organization !== null)
            ->values();
    }

    /**
     * @return Collection<int, TradeOrganization>
     */
    public function organizations(User $user): Collection
    {
        return $this->memberships($user)
            ->map(fn (TradeOrganizationMember $member) => $member->organization)
            ->values();
    }

    public function member(User $user, TradeOrganization $organization): TradeOrganizationMember
    {
        $member = $organization->memberFor($user);

        abort_if(
            $member === null || ! $member->isActive(),
            403,
            'You are not an active member of this organization.',
        );

        return $member;
    }

    public function resolveOrganization(User $user, ?int $organizationId = null): TradeOrganization
    {
        if ($organizationId !== null) {
            return TradeOrganization::query()->findOrFail($organizationId);
        }

        $organization = $this->organizations($user)->first();

        abort_if($organization === null, 403, 'Create or join a trade organization first.');

        return $organization;
    }

    /**
     * Resolve an organization the user belongs to and assert the role.
     *
     * @param  list<string>  $roles
     */
    public function requireRole(User $user, TradeOrganization $organization, array $roles): TradeOrganizationMember
    {
        $member = $this->member($user, $organization);

        abort_if(
            ! in_array($member->role, $roles, true),
            403,
            'Your organization role cannot perform this action.',
        );

        return $member;
    }

    public function canManage(User $user, TradeOrganization $organization): bool
    {
        $member = $organization->memberFor($user);

        return $member !== null
            && $member->isActive()
            && in_array($member->role, [
                TradeOrganizationMember::ROLE_OWNER,
                TradeOrganizationMember::ROLE_ADMIN,
            ], true);
    }

    public function canSell(User $user, TradeOrganization $organization): bool
    {
        $member = $organization->memberFor($user);

        return $member !== null
            && $member->isActive()
            && in_array($member->role, [
                TradeOrganizationMember::ROLE_OWNER,
                TradeOrganizationMember::ROLE_ADMIN,
                TradeOrganizationMember::ROLE_SALES,
            ], true);
    }

    public function canBuy(User $user, TradeOrganization $organization): bool
    {
        $member = $organization->memberFor($user);

        return $member !== null
            && $member->isActive()
            && in_array($member->role, [
                TradeOrganizationMember::ROLE_OWNER,
                TradeOrganizationMember::ROLE_ADMIN,
                TradeOrganizationMember::ROLE_PROCUREMENT,
            ], true);
    }

    public function canApprove(User $user, TradeOrganization $organization): bool
    {
        $member = $organization->memberFor($user);

        return $member !== null
            && $member->isActive()
            && in_array($member->role, [
                TradeOrganizationMember::ROLE_OWNER,
                TradeOrganizationMember::ROLE_APPROVER,
            ], true);
    }

    public function canViewRfq(User $user, TradeRfq $rfq): bool
    {
        if ($rfq->buyer_user_id === $user->id) {
            return true;
        }

        if ($rfq->buyer_org_id !== null && $this->memberForOrg($user, (int) $rfq->buyer_org_id) !== null) {
            return true;
        }

        if ($rfq->invites()->whereHas('supplierOrg.members', function ($query) use ($user): void {
            $query->where('user_id', $user->id)
                ->where('status', TradeOrganizationMember::STATUS_ACTIVE);
        })->exists()) {
            return true;
        }

        return $rfq->quotes()->whereHas('supplierOrg.members', function ($query) use ($user): void {
            $query->where('user_id', $user->id)
                ->where('status', TradeOrganizationMember::STATUS_ACTIVE);
        })->exists();
    }

    public function canViewQuote(User $user, TradeQuote $quote): bool
    {
        if ($quote->created_by === $user->id) {
            return true;
        }

        $quote->loadMissing('rfq');

        if ($quote->rfq->buyer_user_id === $user->id) {
            return true;
        }

        if ($quote->rfq->buyer_org_id !== null && $this->memberForOrg($user, (int) $quote->rfq->buyer_org_id) !== null) {
            return true;
        }

        return $this->memberForOrg($user, (int) $quote->supplier_org_id) !== null;
    }

    public function assertCanViewRfq(User $user, TradeRfq $rfq): void
    {
        abort_if(! $this->canViewRfq($user, $rfq), 403, 'You cannot view this RFQ.');
    }

    public function assertCanViewQuote(User $user, TradeQuote $quote): void
    {
        abort_if(! $this->canViewQuote($user, $quote), 403, 'You cannot view this quote.');
    }

    public function canViewOrder(User $user, TradeOrder $order): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ((int) $order->buyer_user_id === (int) $user->id
            || (int) $order->seller_user_id === (int) $user->id) {
            return true;
        }

        foreach ([$order->buyer_org_id, $order->seller_org_id] as $organizationId) {
            if ($organizationId !== null && $this->memberForOrg($user, (int) $organizationId) !== null) {
                return true;
            }
        }

        return false;
    }

    public function assertCanViewOrder(User $user, TradeOrder $order): void
    {
        abort_if(! $this->canViewOrder($user, $order), 403, 'You cannot view this order.');
    }

    public function canViewContract(User $user, TradeContract $contract): bool
    {
        if ($this->isAdmin($user) || (int) $contract->created_by === (int) $user->id) {
            return true;
        }

        foreach ([$contract->buyer_org_id, $contract->seller_org_id] as $organizationId) {
            if ($organizationId !== null && $this->memberForOrg($user, (int) $organizationId) !== null) {
                return true;
            }
        }

        return false;
    }

    public function assertCanViewContract(User $user, TradeContract $contract): void
    {
        abort_if(! $this->canViewContract($user, $contract), 403, 'You cannot view this contract.');
    }

    public function canViewDispute(User $user, TradeDispute $dispute): bool
    {
        $dispute->loadMissing('order');

        return $dispute->order !== null && $this->canViewOrder($user, $dispute->order);
    }

    public function assertCanViewDispute(User $user, TradeDispute $dispute): void
    {
        abort_if(! $this->canViewDispute($user, $dispute), 403, 'You cannot view this dispute.');
    }

    public function memberForOrg(User $user, int $organizationId): ?TradeOrganizationMember
    {
        return TradeOrganizationMember::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->where('status', TradeOrganizationMember::STATUS_ACTIVE)
            ->first();
    }

    /**
     * Users that should receive organization-level notifications.
     *
     * @return Collection<int, int>
     */
    public function activeUserIds(TradeOrganization|int $organization): Collection
    {
        $organizationId = $organization instanceof TradeOrganization ? (int) $organization->id : $organization;

        return TradeOrganizationMember::query()
            ->where('organization_id', $organizationId)
            ->where('status', TradeOrganizationMember::STATUS_ACTIVE)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    public function isAdmin(User $user): bool
    {
        return $user->isAdmin();
    }

    public function isGovernmentOrg(?TradeOrganization $organization): bool
    {
        return $organization !== null
            && $organization->kind === TradeOrganization::KIND_GOVERNMENT;
    }

    public function canManageTender(User $user, TradeOrganization $organization): bool
    {
        if (! $this->isGovernmentOrg($organization)) {
            return false;
        }

        return $this->canBuy($user, $organization);
    }

    public function isCommitteeMember(User $user, TradeOrganization $organization): bool
    {
        $member = $this->memberForOrg($user, (int) $organization->id);

        if ($member === null) {
            return false;
        }

        return $member->canManage()
            || $member->role === TradeOrganizationMember::ROLE_APPROVER
            || $member->hasCapability(TradeOrganizationMember::CAPABILITY_COMMITTEE);
    }

    public function canViewTender(User $user, TradeTender $tender): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ($tender->isPublic()) {
            return true;
        }

        if ($this->memberForOrg($user, (int) $tender->agency_org_id) !== null) {
            return true;
        }

        $tender->loadMissing('bids');

        return $tender->bids->contains(fn ($bid) => $this->memberForOrg($user, (int) $bid->supplier_org_id) !== null);
    }

    public function assertCanViewTender(User $user, TradeTender $tender): void
    {
        abort_if(! $this->canViewTender($user, $tender), 403, 'You cannot view this tender.');
    }

    public function canViewTenderBids(User $user, TradeTender $tender): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ($tender->agency_org_id !== null && $this->memberForOrg($user, (int) $tender->agency_org_id) !== null) {
            return true;
        }

        return $this->isCommitteeMember($user, TradeOrganization::query()->findOrFail((int) $tender->agency_org_id));
    }

    /**
     * Committee members evaluate bids on behalf of the procuring agency only.
     */
    public function canEvaluateBid(User $user, TradeTender $tender): bool
    {
        $agency = TradeOrganization::query()->find((int) $tender->agency_org_id);

        return $agency !== null && $this->isCommitteeMember($user, $agency);
    }

    public function canViewG2gAgreement(User $user, TradeG2gAgreement $agreement): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        foreach ([$agreement->buyer_agency_org_id, $agreement->seller_agency_org_id] as $organizationId) {
            if ($organizationId !== null && $this->memberForOrg($user, (int) $organizationId) !== null) {
                return true;
            }
        }

        return false;
    }

    public function assertCanViewG2gAgreement(User $user, TradeG2gAgreement $agreement): void
    {
        abort_if(! $this->canViewG2gAgreement($user, $agreement), 403, 'You cannot view this agreement.');
    }

    public function canRecordTreasury(User $user, TradeOrder $order): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        $buyerOrgId = $order->buyer_org_id !== null ? (int) $order->buyer_org_id : null;

        if ($buyerOrgId === null) {
            return false;
        }

        $member = $this->memberForOrg($user, $buyerOrgId);

        return $member !== null
            && ($member->role === TradeOrganizationMember::ROLE_FINANCE
                || $member->role === TradeOrganizationMember::ROLE_OWNER
                || $member->hasCapability(TradeOrganizationMember::CAPABILITY_TREASURY));
    }

    public function canRecordGrn(User $user, TradeOrder $order): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        $buyerOrgId = $order->buyer_org_id !== null ? (int) $order->buyer_org_id : null;

        if ($buyerOrgId === null) {
            return false;
        }

        $member = $this->memberForOrg($user, $buyerOrgId);

        return $member !== null
            && ($member->role === TradeOrganizationMember::ROLE_PROCUREMENT
                || $member->role === TradeOrganizationMember::ROLE_ADMIN
                || $member->role === TradeOrganizationMember::ROLE_OWNER
                || $member->hasCapability(TradeOrganizationMember::CAPABILITY_RECEIVING));
    }
}
