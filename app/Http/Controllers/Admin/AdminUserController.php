<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Message;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Reports\Models\Report;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminUserController extends Controller
{
    use InteractsWithAdminPanel;

    private const SECTIONS = [
        'all' => [
            'title' => 'Members',
            'heading' => 'Members',
            'subheading' => 'Search, inspect and moderate member accounts',
            'route' => 'admin.users.index',
            'status' => null,
            'role' => null,
        ],
        'admins' => [
            'title' => 'Administrators',
            'heading' => 'Administrators',
            'subheading' => 'Staff accounts with access to the admin console',
            'route' => 'admin.users.admins',
            'status' => 'all',
            'role' => 'admins',
        ],
        'verified' => [
            'title' => 'Verified members',
            'heading' => 'Verified members',
            'subheading' => 'Accounts carrying the verified badge',
            'route' => 'admin.users.verified',
            'status' => 'verified',
            'role' => 'all',
        ],
        'banned' => [
            'title' => 'Banned members',
            'heading' => 'Banned members',
            'subheading' => 'Accounts whose access has been revoked',
            'route' => 'admin.users.banned',
            'status' => 'banned',
            'role' => 'all',
        ],
        'deactivated' => [
            'title' => 'Deactivated members',
            'heading' => 'Deactivated members',
            'subheading' => 'Accounts that deactivated themselves',
            'route' => 'admin.users.deactivated',
            'status' => 'deactivated',
            'role' => 'all',
        ],
    ];

    public function index(Request $request): View
    {
        return $this->directory($request, 'all');
    }

    public function admins(Request $request): View
    {
        return $this->directory($request, 'admins');
    }

    public function verified(Request $request): View
    {
        return $this->directory($request, 'verified');
    }

    public function banned(Request $request): View
    {
        return $this->directory($request, 'banned');
    }

    public function deactivated(Request $request): View
    {
        return $this->directory($request, 'deactivated');
    }

    public function overview(Request $request): View
    {
        $stats = $this->stats();
        $series = $this->dailySeries($request, 'users', 'created_at', 'COUNT(*)', 14);

        $recentUsers = User::query()
            ->withCount(['messages', 'conversations'])
            ->latest('id')
            ->take(8)
            ->get();

        $flaggedUsers = User::query()
            ->where(function (Builder $query): void {
                $query->whereNotNull('banned_at')->orWhereNotNull('deactivated_at');
            })
            ->latest('id')
            ->take(8)
            ->get();

        $adminUsers = User::query()
            ->where('is_admin', true)
            ->latest('id')
            ->take(8)
            ->get();

        return view('admin.users.overview', compact('stats', 'series', 'recentUsers', 'flaggedUsers', 'adminUsers'));
    }

    private function directory(Request $request, string $section): View
    {
        $config = self::SECTIONS[$section];

        $search = trim((string) $request->query('q'));
        $status = $config['status'] ?? (string) $request->query('status', 'all');
        $role = $config['role'] ?? (string) $request->query('role', 'all');
        $accountType = (string) $request->query('type', 'all');

        if (! in_array($status, ['all', 'active', 'banned', 'verified', 'deactivated'], true)) {
            $status = 'all';
        }

        if (! in_array($role, ['all', 'admins', 'users'], true)) {
            $role = 'all';
        }

        if ($accountType !== 'all' && ! in_array($accountType, User::ACCOUNT_TYPES, true)) {
            $accountType = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'messages' => 'messages_count',
            'last_seen' => 'last_seen_at',
            'name' => 'name',
        ], 'newest');
        $direction = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = $this->filteredUsers($request, $search, $status, $role, $accountType);

        match ($sort) {
            'oldest' => $query->orderBy('id'),
            'messages' => $query->orderBy('messages_count', $direction),
            'last_seen' => $query->orderBy('last_seen_at', $direction),
            'name' => $query->orderBy('name', $direction),
            default => $query->orderByDesc('id'),
        };

        $users = $query->paginate(100)->withQueryString();

        $stats = $this->stats();
        $series = $this->dailySeries($request, 'users', 'created_at', 'COUNT(*)', 14);

        return view('admin.users.index', compact(
            'users',
            'search',
            'status',
            'role',
            'accountType',
            'sort',
            'direction',
            'stats',
            'series',
            'section',
            'config',
        ));
    }

    private function stats(): array
    {
        return [
            'total' => User::query()->count(),
            'active' => User::query()->whereNull('banned_at')->whereNull('deactivated_at')->count(),
            'banned' => User::query()->whereNotNull('banned_at')->count(),
            'new_7d' => User::query()->where('created_at', '>=', now()->subDays(7))->count(),
            'verified' => User::query()->whereNotNull('verified_at')->count(),
            'online_24h' => User::query()->where('last_seen_at', '>=', now()->subDay())->count(),
            'admins' => User::query()->where('is_admin', true)->count(),
            'deactivated' => User::query()->whereNotNull('deactivated_at')->count(),
        ];
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $role = (string) $request->query('role', 'all');
        $accountType = (string) $request->query('type', 'all');

        if (! in_array($status, ['all', 'active', 'banned', 'verified', 'deactivated'], true)) {
            $status = 'all';
        }

        if (! in_array($role, ['all', 'admins', 'users'], true)) {
            $role = 'all';
        }

        if ($accountType !== 'all' && ! in_array($accountType, User::ACCOUNT_TYPES, true)) {
            $accountType = 'all';
        }

        $rows = $this->filteredUsers($request, $search, $status, $role, $accountType)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (User $user) => [
                $user->id,
                $user->displayName(),
                $user->phone,
                $user->username,
                $user->email,
                $user->accountTypeLabel(),
                $user->isBanned() ? 'banned' : ($user->isDeactivated() ? 'deactivated' : 'active'),
                $user->isVerified() ? 'yes' : 'no',
                (int) $user->messages_count,
                (int) $user->conversations_count,
                optional($user->created_at)->toDateTimeString(),
                optional($user->last_seen_at)->toDateTimeString(),
            ]);

        $audit->log('admin.users_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
            'role' => $role,
            'account_type' => $accountType,
        ]);

        return $this->csvDownload(
            'atutu-users-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Phone', 'Username', 'Email', 'Account type', 'Status', 'Verified', 'Messages', 'Conversations', 'Joined', 'Last seen'],
            $rows,
        );
    }

    public function bulk(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:verify,unverify,ban,unban'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'exists:users,id'],
        ]);

        $ids = $this->selectedIds($request);
        $action = $validated['action'];
        $affected = 0;
        $skipped = 0;

        foreach (User::query()->whereKey($ids)->get() as $user) {
            if (in_array($action, ['ban', 'unban'], true) && ($user->isAdmin() || $user->id === $request->user()->id)) {
                $skipped++;

                continue;
            }

            if ($action === 'verify') {
                $user->forceFill(['verified_at' => now()])->save();
                $audit->log('admin.user_verified', $request->user(), $user);
            } elseif ($action === 'unverify') {
                $user->forceFill(['verified_at' => null])->save();
                $audit->log('admin.user_unverified', $request->user(), $user);
            } elseif ($action === 'ban') {
                $user->forceFill(['banned_at' => now()])->save();
                $user->tokens()->delete();
                $user->deviceTokens()->delete();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $audit->log('admin.user_banned', $request->user(), $user);
            } else {
                $user->forceFill(['banned_at' => null])->save();
                $audit->log('admin.user_unbanned', $request->user(), $user);
            }

            $affected++;
        }

        $suffix = $skipped > 0 ? ' '.$skipped.' protected account(s) were skipped.' : '';

        return back()->with('status', ucfirst($action).' applied to '.$affected.' member(s).'.$suffix);
    }

    public function show(User $user): View
    {
        $user->loadCount([
            'messages',
            'conversations',
            'deviceTokens',
            'orders',
            'moments',
            'payments',
            'membershipSubscriptions',
        ]);

        $wallet = $user->wallet;
        $loyalty = $user->loyaltyAccount;
        $membership = $user->membershipSubscriptions()->with('plan')->current()->first();
        $vendor = $user->vendor()->first();
        $spent = (int) $user->orders()->where('payment_status', Order::PAYMENT_PAID)->sum('total');
        $recentOrders = $user->orders()->latest('id')->take(8)->get();
        $reportsFiled = $user->reports()->count();
        $reportsAgainst = Report::query()
            ->where('reportable_type', $user->getMorphClass())
            ->where('reportable_id', $user->id)
            ->count();
        $reportsAgainstList = Report::query()
            ->with('reporter')
            ->where('reportable_type', $user->getMorphClass())
            ->where('reportable_id', $user->id)
            ->latest('id')
            ->take(10)
            ->get();

        $counts = [
            'calls_made' => Call::query()->where('caller_id', $user->id)->count(),
            'calls_received' => Call::query()->where('callee_id', $user->id)->count(),
            'contacts' => Contact::query()->where('user_id', $user->id)->count(),
            'blocks_given' => $user->blockedUsers()->count(),
            'blocks_received' => $user->blockedByUsers()->count(),
            'sessions' => $user->tokens()->count(),
            'devices' => (int) $user->device_tokens_count,
        ];

        $conversations = $user->conversations()
            ->withCount('messages')
            ->orderByDesc('conversations.last_message_at')
            ->take(10)
            ->get();

        $recentMessages = Message::query()
            ->with('conversation')
            ->where('user_id', $user->id)
            ->latest('id')
            ->take(12)
            ->get();

        $contacts = Contact::query()
            ->with('matchedUser')
            ->where('user_id', $user->id)
            ->orderByDesc('last_synced_at')
            ->take(12)
            ->get();

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->take(10)
            ->get();

        $devices = $user->deviceTokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->take(10)
            ->get();

        $walletTransactions = $wallet
            ? WalletTransaction::query()
                ->where('wallet_id', $wallet->id)
                ->latest('id')
                ->take(10)
                ->get()
            : collect();

        $blockedUsers = $user->blockedUsers()->orderBy('users.id')->take(10)->get();
        $blockedBy = $user->blockedByUsers()->orderBy('users.id')->take(10)->get();

        $auditLogs = AuditLog::query()
            ->where(function ($query) use ($user): void {
                $query->where('actor_id', $user->id)
                    ->orWhere(function ($query) use ($user): void {
                        $query->where('subject_type', $user->getMorphClass())
                            ->where('subject_id', $user->id);
                    });
            })
            ->latest('id')
            ->take(12)
            ->get();

        $recentCalls = Call::query()
            ->with(['caller', 'callee'])
            ->where('caller_id', $user->id)
            ->orWhere('callee_id', $user->id)
            ->latest('id')
            ->take(8)
            ->get();

        return view('admin.users.show', compact(
            'user',
            'counts',
            'conversations',
            'recentMessages',
            'contacts',
            'sessions',
            'devices',
            'blockedUsers',
            'blockedBy',
            'auditLogs',
            'recentCalls',
            'wallet',
            'loyalty',
            'membership',
            'vendor',
            'spent',
            'recentOrders',
            'reportsFiled',
            'reportsAgainst',
            'reportsAgainstList',
            'walletTransactions',
        ));
    }

    private function filteredUsers(Request $request, string $search, string $status, string $role, string $accountType = 'all'): Builder
    {
        $query = User::query()
            ->withCount(['messages', 'conversations'])
            ->when($search !== '', fn (Builder $query) => $query->matchingSearch($search))
            ->when($status === 'active', fn (Builder $query) => $query->whereNull('banned_at')->whereNull('deactivated_at'))
            ->when($status === 'banned', fn (Builder $query) => $query->whereNotNull('banned_at'))
            ->when($status === 'verified', fn (Builder $query) => $query->whereNotNull('verified_at'))
            ->when($status === 'deactivated', fn (Builder $query) => $query->whereNotNull('deactivated_at'))
            ->when($accountType !== 'all', fn (Builder $query) => $query->where('account_type', $accountType))
            ->when($role === 'admins', fn (Builder $query) => $query->where('is_admin', true))
            ->when($role === 'users', fn (Builder $query) => $query->where('is_admin', false));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function toggleBan(Request $request, User $user, AuditLogger $audit): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('status', 'You cannot ban your own account.');
        }

        if ($user->isAdmin()) {
            return back()->with('status', 'Administrator accounts cannot be banned.');
        }

        if ($user->isBanned()) {
            $user->forceFill(['banned_at' => null])->save();
            $audit->log('admin.user_unbanned', $request->user(), $user);

            return back()->with('status', $user->displayName().' has been unbanned.');
        }

        $user->forceFill(['banned_at' => now()])->save();
        $user->tokens()->delete();
        $user->deviceTokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $audit->log('admin.user_banned', $request->user(), $user);

        return back()->with('status', $user->displayName().' has been banned.');
    }

    public function toggleVerified(Request $request, User $user, AuditLogger $audit): RedirectResponse
    {
        $verified = ! $user->isVerified();

        $user->forceFill(['verified_at' => $verified ? now() : null])->save();

        $audit->log(
            $verified ? 'admin.user_verified' : 'admin.user_unverified',
            $request->user(),
            $user,
        );

        return back()->with(
            'status',
            $verified
                ? $user->displayName().' now has a verified badge.'
                : 'Verification badge removed from '.$user->displayName().'.',
        );
    }

    public function forceLogout(Request $request, User $user, AuditLogger $audit): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('status', 'You cannot force logout your own account.');
        }

        $tokens = $user->tokens()->delete();
        $sessions = DB::table('sessions')->where('user_id', $user->id)->delete();

        $audit->log('admin.user_force_logout', $request->user(), $user, [
            'tokens' => $tokens,
            'sessions' => $sessions,
        ]);

        return back()->with(
            'status',
            'Signed '.$user->displayName().' out of '.$tokens.' session(s) and revoked '.$sessions.' browser session(s).',
        );
    }

    public function export(Request $request, User $user, AuditLogger $audit): JsonResponse
    {
        $user->loadCount(['messages', 'conversations', 'deviceTokens']);

        $payload = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => $request->user()->id,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'username' => $user->username,
                'about' => $user->about,
                'date_of_birth' => optional($user->date_of_birth)->toDateString(),
                'gender' => $user->gender,
                'location' => $user->location,
                'website' => $user->website,
                'avatar_url' => app(AvatarStorage::class)->url($user->avatar_url),
                'is_verified' => $user->isVerified(),
                'is_admin' => $user->isAdmin(),
                'is_banned' => $user->isBanned(),
                'is_deactivated' => $user->isDeactivated(),
                'discoverable' => (bool) $user->discoverable,
                'message_privacy' => $user->message_privacy,
                'call_privacy' => $user->call_privacy,
                'last_seen_visibility' => $user->last_seen_visibility,
                'profile_photo_visibility' => $user->profile_photo_visibility,
                'read_receipts' => (bool) $user->read_receipts,
                'last_seen_at' => optional($user->last_seen_at)->toIso8601String(),
                'created_at' => optional($user->created_at)->toIso8601String(),
                'updated_at' => optional($user->updated_at)->toIso8601String(),
            ],
            'stats' => [
                'messages' => (int) $user->messages_count,
                'conversations' => (int) $user->conversations_count,
                'devices' => (int) $user->device_tokens_count,
                'sessions' => $user->tokens()->count(),
                'contacts' => Contact::query()->where('user_id', $user->id)->count(),
                'calls_made' => Call::query()->where('caller_id', $user->id)->count(),
                'calls_received' => Call::query()->where('callee_id', $user->id)->count(),
                'blocks_given' => $user->blockedUsers()->count(),
                'blocks_received' => $user->blockedByUsers()->count(),
            ],
            'sessions' => $user->tokens()->orderByDesc('id')->get()->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'last_used_at' => optional($token->last_used_at)->toIso8601String(),
                'created_at' => optional($token->created_at)->toIso8601String(),
            ])->values(),
            'devices' => $user->deviceTokens()->orderByDesc('id')->get()->map(fn ($device) => [
                'platform' => $device->platform,
                'device_name' => $device->device_name,
                'last_used_at' => optional($device->last_used_at)->toIso8601String(),
                'created_at' => optional($device->created_at)->toIso8601String(),
            ])->values(),
            'blocks' => [
                'blocked_users' => $user->blockedUsers()->pluck('users.id')->values(),
                'blocked_by' => $user->blockedByUsers()->pluck('users.id')->values(),
            ],
            'contacts' => Contact::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Contact $contact) => [
                    'name' => $contact->name,
                    'phone' => $contact->phone,
                    'matched_user_id' => $contact->matched_user_id,
                    'last_synced_at' => optional($contact->last_synced_at)->toIso8601String(),
                ])->values(),
            'conversations' => $user->conversations()
                ->orderBy('conversations.id')
                ->get()
                ->map(fn ($conversation) => [
                    'id' => $conversation->id,
                    'type' => $conversation->type,
                    'last_message_at' => optional($conversation->last_message_at)->toIso8601String(),
                    'created_at' => optional($conversation->created_at)->toIso8601String(),
                ])->values(),
            'messages' => Message::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Message $message) => [
                    'id' => $message->id,
                    'conversation_id' => $message->conversation_id,
                    'body' => $message->body,
                    'type' => $message->type,
                    'created_at' => optional($message->created_at)->toIso8601String(),
                ])->values(),
            'calls' => Call::query()
                ->where('caller_id', $user->id)
                ->orWhere('callee_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Call $call) => [
                    'id' => $call->id,
                    'conversation_id' => $call->conversation_id,
                    'caller_id' => $call->caller_id,
                    'callee_id' => $call->callee_id,
                    'status' => $call->status,
                    'ended_reason' => $call->ended_reason,
                    'answered_at' => optional($call->answered_at)->toIso8601String(),
                    'ended_at' => optional($call->ended_at)->toIso8601String(),
                    'created_at' => optional($call->created_at)->toIso8601String(),
                ])->values(),
        ];

        $audit->log('admin.user_exported', $request->user(), $user);

        return response()->json(
            $payload,
            200,
            [
                'Content-Disposition' => 'attachment; filename="atutu-user-'.$user->id.'.json"',
            ],
            JSON_PRETTY_PRINT,
        );
    }
}
