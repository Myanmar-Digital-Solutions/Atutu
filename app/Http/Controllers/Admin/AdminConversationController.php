<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminConversationController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');
        $filter = (string) $request->query('filter', 'all');

        if (! in_array($type, ['all', 'direct', 'group'], true)) {
            $type = 'all';
        }

        if (! in_array($filter, ['all', 'pinned', 'active'], true)) {
            $filter = 'all';
        }

        [$sort, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'last_message_at',
            'oldest' => 'created_at',
            'messages' => 'messages_count',
            'participants' => 'participants_count',
        ], 'newest');

        $conversations = $this->filteredConversations($request, $search, $type, $filter)
            ->withCount('participants')
            ->when(in_array($sort, ['newest', 'oldest'], true), fn (Builder $q) => $q->orderBy($column, $direction))
            ->when(! in_array($sort, ['newest', 'oldest'], true), fn (Builder $q) => $q->orderBy($column, $direction))
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => Conversation::query()->count(),
            'direct' => Conversation::query()->where('type', 'direct')->count(),
            'group' => Conversation::query()->where('type', 'group')->count(),
            'active_today' => Conversation::query()->where('last_message_at', '>=', now()->startOfDay())->count(),
            'messages_24h' => Message::query()->where('created_at', '>=', now()->subDay())->count(),
            'live_calls' => Call::query()->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])->count(),
        ];

        $messageSeries = $this->dailySeries($request, 'messages', 'created_at', 'COUNT(*)', 14);
        $threadSeries = $this->dailySeries($request, 'conversations', 'created_at', 'COUNT(*)', 14);

        return view('admin.conversations.index', compact(
            'conversations',
            'search',
            'type',
            'filter',
            'sort',
            'direction',
            'stats',
            'messageSeries',
            'threadSeries',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');
        $filter = (string) $request->query('filter', 'all');

        if (! in_array($type, ['all', 'direct', 'group'], true)) {
            $type = 'all';
        }

        if (! in_array($filter, ['all', 'pinned', 'active'], true)) {
            $filter = 'all';
        }

        $rows = $this->filteredConversations($request, $search, $type, $filter)
            ->withCount('messages')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Conversation $conversation) => [
                $conversation->id,
                $conversation->type,
                $conversation->title,
                $conversation->participants->map->displayName()->implode(', '),
                (int) $conversation->messages_count,
                optional($conversation->last_message_at)->toDateTimeString(),
                optional($conversation->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.conversations_exported', $request->user(), null, [
            'search' => $search,
            'type' => $type,
            'filter' => $filter,
        ]);

        return $this->csvDownload(
            'atutu-conversations-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Type', 'Title', 'Participants', 'Messages', 'Last message', 'Created'],
            $rows,
        );
    }

    public function exportMessages(Request $request, Conversation $conversation, AuditLogger $audit): StreamedResponse
    {
        $rows = $conversation->messages()
            ->with('sender')
            ->orderBy('id')
            ->cursor()
            ->map(fn (Message $message) => [
                $message->id,
                $message->type,
                $message->sender?->displayName(),
                $message->sender_id,
                $message->body,
                optional($message->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.conversation_messages_exported', $request->user(), $conversation);

        return $this->csvDownload(
            'atutu-conversation-'.$conversation->id.'-messages-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Type', 'Sender', 'Sender ID', 'Body', 'Sent'],
            $rows,
        );
    }

    public function show(Request $request, Conversation $conversation): View
    {
        $conversation->load(['participants', 'lastMessage.sender', 'pinnedMessage']);

        $search = trim((string) $request->query('q'));
        $messageType = (string) $request->query('message_type', 'all');

        $base = $conversation->messages()
            ->with('sender')
            ->when($search !== '', fn (Builder $query) => $query->where('body', 'like', '%'.$search.'%'))
            ->when($messageType !== 'all', fn (Builder $query) => $query->where('type', $messageType));

        $messages = (clone $base)
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $messagesByType = (clone $base)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type')
            ->map(fn ($total) => (int) $total);

        $messageTypes = $conversation->messages()
            ->select('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type');

        $calls = $conversation->calls()
            ->with(['caller', 'callee'])
            ->latest('id')
            ->take(6)
            ->get();

        $callsCount = $conversation->calls()->count();
        $activeCalls = $conversation->calls()
            ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
            ->count();

        $mediaCounts = [
            'photos' => (clone $conversation->messages())
                ->whereNotNull('attachment_path')
                ->where('attachment_mime', 'like', 'image/%')
                ->count(),
            'videos' => (clone $conversation->messages())
                ->whereNotNull('attachment_path')
                ->where('attachment_mime', 'like', 'video/%')
                ->count(),
            'files' => (clone $conversation->messages())
                ->whereNotNull('attachment_path')
                ->where('attachment_mime', 'not like', 'image/%')
                ->where('attachment_mime', 'not like', 'video/%')
                ->count(),
        ];

        return view('admin.conversations.show', compact(
            'conversation',
            'messages',
            'calls',
            'callsCount',
            'activeCalls',
            'mediaCounts',
            'search',
            'messageType',
            'messageTypes',
            'messagesByType',
        ));
    }

    private function filteredConversations(Request $request, string $search, string $type, string $filter = 'all'): Builder
    {
        $query = Conversation::query()
            ->with(['participants', 'lastMessage.sender'])
            ->withCount('messages')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('participants', function (Builder $query) use ($search): void {
                    $query->matchingSearch($search);
                });
            })
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($filter === 'pinned', fn (Builder $query) => $query->whereNotNull('pinned_message_id'))
            ->when($filter === 'active', fn (Builder $query) => $query->where('last_message_at', '>=', now()->startOfDay()));

        return $this->applyDateRange($query, $request, 'created_at');
    }
}
