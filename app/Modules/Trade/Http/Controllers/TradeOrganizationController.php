<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeOrganizationResource;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeSupplierProfile;
use App\Modules\Trade\Services\OrganizationService;
use App\Modules\Trade\Services\TradeAccessService;
use App\Modules\Trade\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeOrganizationController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly OrganizationService $organizations,
        private readonly VerificationService $verifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $memberships = $this->access->memberships($request->user());

        $organizations = $memberships
            ->map(fn (TradeOrganizationMember $member) => $member->organization)
            ->filter()
            ->values();

        $organizations->load(['supplierProfile', 'members.user']);

        return response()->json([
            'data' => $organizations
                ->map(fn (TradeOrganization $organization) => (new TradeOrganizationResource($organization))->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $organization = $this->organizations->create($request->user(), $validated);
        $organization->load('members.user');

        return response()->json([
            'data' => (new TradeOrganizationResource($organization))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->member($request->user(), $organization);

        $organization->load([
            'members.user',
            'supplierProfile',
            'verifications' => fn ($query) => $query->latest('id')->limit(10),
        ])->loadCount(['products', 'members']);

        return response()->json([
            'data' => (new TradeOrganizationResource($organization))->resolve($request),
        ]);
    }

    public function update(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $validated = $request->validate($this->rules(true));

        $organization = $this->organizations->update($request->user(), $organization, $validated);

        return response()->json([
            'data' => (new TradeOrganizationResource($organization->load('members.user')))->resolve($request),
        ]);
    }

    public function inviteMember(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['nullable', Rule::in(TradeOrganizationMember::ROLES)],
            'title' => ['nullable', 'string', 'max:120'],
        ]);

        $member = $this->organizations->addMember(
            $request->user(),
            $organization,
            (int) $validated['user_id'],
            $validated['role'] ?? TradeOrganizationMember::ROLE_VIEWER,
            $validated['title'] ?? null,
        );

        return response()->json([
            'data' => [
                'id' => $member->id,
                'organization_id' => $member->organization_id,
                'user_id' => $member->user_id,
                'role' => $member->role,
                'status' => $member->status,
            ],
        ], 201);
    }

    public function updateMember(
        Request $request,
        TradeOrganization $organization,
        TradeOrganizationMember $member,
    ): JsonResponse {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $validated = $request->validate([
            'role' => ['nullable', Rule::in(TradeOrganizationMember::ROLES)],
            'title' => ['nullable', 'string', 'max:120'],
            'capabilities' => ['nullable', 'array'],
            'status' => ['nullable', Rule::in(TradeOrganizationMember::STATUSES)],
        ]);

        $member = $this->organizations->updateMember($request->user(), $organization, $member, $validated);

        return response()->json([
            'data' => [
                'id' => $member->id,
                'user_id' => $member->user_id,
                'role' => $member->role,
                'title' => $member->title,
                'status' => $member->status,
                'capabilities' => $member->capabilities,
            ],
        ]);
    }

    public function removeMember(
        Request $request,
        TradeOrganization $organization,
        TradeOrganizationMember $member,
    ): JsonResponse {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $member = $this->organizations->removeMember($request->user(), $organization, $member);

        return response()->json([
            'data' => [
                'id' => $member->id,
                'status' => $member->status,
            ],
        ]);
    }

    public function acceptInvitation(Request $request, TradeOrganizationMember $member): JsonResponse
    {
        $member = $this->organizations->acceptInvitation($request->user(), $member);

        return response()->json([
            'data' => [
                'id' => $member->id,
                'organization_id' => $member->organization_id,
                'role' => $member->role,
                'status' => $member->status,
            ],
        ]);
    }

    public function updateSupplierProfile(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $validated = $request->validate([
            'business_type' => ['required', Rule::in(TradeSupplierProfile::TYPES)],
            'year_established' => ['nullable', 'integer', 'min:1800', 'max:'.now()->year],
            'factory_area_sqm' => ['nullable', 'integer', 'min:0'],
            'employee_count' => ['nullable', 'integer', 'min:0'],
            'production_lines' => ['nullable', 'integer', 'min:0'],
            'main_markets' => ['nullable', 'array'],
            'main_markets.*' => ['string', 'max:60'],
            'certifications' => ['nullable', 'array'],
            'certifications.*' => ['string', 'max:120'],
            'port_of_loading' => ['nullable', 'string', 'max:120'],
            'incoterms' => ['nullable', 'array'],
            'incoterms.*' => ['string', 'max:8'],
            'payment_terms' => ['nullable', 'array'],
            'payment_terms.*' => ['string', 'max:80'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'sample_available' => ['nullable', 'boolean'],
            'oem_odm' => ['nullable', 'array'],
            'capabilities' => ['nullable', 'string', 'max:5000'],
        ]);

        $profile = $this->organizations->upsertSupplierProfile($request->user(), $organization, $validated);

        return response()->json([
            'data' => [
                'id' => $profile->id,
                'business_type' => $profile->business_type,
                'year_established' => $profile->year_established,
                'factory_area_sqm' => $profile->factory_area_sqm,
                'employee_count' => $profile->employee_count,
                'production_lines' => $profile->production_lines,
                'main_markets' => $profile->main_markets,
                'certifications' => $profile->certifications,
                'port_of_loading' => $profile->port_of_loading,
                'incoterms' => $profile->incoterms,
                'payment_terms' => $profile->payment_terms,
                'lead_time_days' => $profile->lead_time_days,
                'sample_available' => $profile->sample_available,
                'oem_odm' => $profile->oem_odm,
                'capabilities' => $profile->capabilities,
            ],
        ]);
    }

    public function verifications(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->member($request->user(), $organization);

        $rows = $organization->verifications()->with('reviewer')->latest('id')->limit(20)->get();

        return response()->json([
            'data' => $rows->map(fn ($verification) => [
                'id' => $verification->id,
                'level' => $verification->level,
                'status' => $verification->status,
                'documents' => $verification->documents,
                'review_note' => $verification->review_note,
                'submitted_at' => optional($verification->submitted_at)->toIso8601String(),
                'reviewed_at' => optional($verification->reviewed_at)->toIso8601String(),
                'expires_at' => optional($verification->expires_at)->toIso8601String(),
                'reviewer' => $verification->reviewer === null ? null : [
                    'id' => $verification->reviewer->id,
                    'name' => $verification->reviewer->displayName(),
                ],
            ])->all(),
        ]);
    }

    public function submitVerification(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
        ]);

        $validated = $request->validate([
            'level' => ['nullable', 'string', Rule::in([
                'identity', 'business', 'export_ready', 'government',
            ])],
            'documents' => ['nullable', 'array', 'max:20'],
            'documents.*.label' => ['required_with:documents', 'string', 'max:120'],
            'documents.*.path' => ['required_with:documents', 'string', 'max:500'],
        ]);

        $verification = $this->verifications->submit($request->user(), $organization, $validated);

        return response()->json([
            'data' => [
                'id' => $verification->id,
                'level' => $verification->level,
                'status' => $verification->status,
                'submitted_at' => optional($verification->submitted_at)->toIso8601String(),
                'expires_at' => optional($verification->expires_at)->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';

        return [
            'kind' => ['nullable', Rule::in([
                TradeOrganization::KIND_COMPANY,
                TradeOrganization::KIND_GOVERNMENT,
                TradeOrganization::KIND_NGO,
                TradeOrganization::KIND_INDIVIDUAL,
            ])],
            'name' => [$required, 'string', 'max:180'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'registration_no' => ['nullable', 'string', 'max:80'],
            'tax_id' => ['nullable', 'string', 'max:80'],
            'trade_license_no' => ['nullable', 'string', 'max:80'],
            'gov_agency_code' => ['nullable', 'string', 'max:40'],
            'gov_level' => ['nullable', 'string', 'max:20'],
            'established_year' => ['nullable', 'integer', 'min:1800', 'max:'.now()->year],
            'website' => ['nullable', 'url', 'max:255'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'employee_count_band' => ['nullable', 'string', 'max:20'],
            'annual_revenue_band' => ['nullable', 'string', 'max:20'],
        ];
    }
}
