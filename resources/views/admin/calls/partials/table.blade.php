@php($emptyMessage = $empty ?? 'No calls match this search.')
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th>Call</th>
                <th>Caller</th>
                <th>Callee</th>
                <th>Status</th>
                <th class="num">Duration</th>
                <th>Started</th>
                <th>Ended reason</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($calls as $call)
                @php($duration = $call->durationSeconds())
                <tr>
                    <td>
                        <div class="cell-main">
                            <a href="{{ route('admin.calls.show', $call) }}">#{{ $call->id }}</a>
                            <span class="badge {{ $call->media === 'video' ? 'is-violet' : 'is-gray' }} tiny">{{ $call->media }}</span>
                            @if ($call->type === 'group')
                                <span class="badge is-blue tiny">group</span>
                            @endif
                        </div>
                        <div class="cell-sub">
                            chat <a href="{{ route('admin.conversations.show', $call->conversation_id) }}">#{{ $call->conversation_id }}</a>
                        </div>
                    </td>
                    <td>
                        <div class="user-cell">
                            <x-admin-avatar :user="$call->caller" size="sm" />
                            <div>
                                <div class="cell-main">
                                    <a href="{{ route('admin.users.show', $call->caller_id) }}">{{ $call->caller?->displayName() ?? 'Deleted member' }}</a>
                                </div>
                                <div class="cell-sub mono" style="margin-top: 1px;">{{ $call->caller?->phone }}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="user-cell">
                            <x-admin-avatar :user="$call->callee" size="sm" />
                            <div>
                                <div class="cell-main">
                                    @if ($call->callee_id)
                                        <a href="{{ route('admin.users.show', $call->callee_id) }}">{{ $call->callee?->displayName() ?? 'Deleted member' }}</a>
                                    @else
                                        <span class="badge is-blue tiny">group</span>
                                    @endif
                                </div>
                                <div class="cell-sub mono" style="margin-top: 1px;">{{ $call->callee?->phone }}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        @if ($call->isActive())
                            <span class="badge is-green">Active</span>
                        @elseif ($call->isRinging())
                            <span class="badge is-amber">Ringing</span>
                        @else
                            <span class="badge is-gray">Ended</span>
                        @endif
                    </td>
                    <td class="num">
                        @if ($duration !== null)
                            {{ intdiv($duration, 60).':'.str_pad((string) ($duration % 60), 2, '0', STR_PAD_LEFT) }}
                        @else
                            —
                        @endif
                    </td>
                    <td class="cell-sub">
                        {{ $call->created_at?->format('M j, Y H:i') }}
                        @if ($call->answered_at)
                            <div style="margin-top: 1px;">answered {{ $call->answered_at->format('H:i:s') }}</div>
                        @endif
                    </td>
                    <td class="cell-sub">{{ $call->ended_reason ? str_replace('_', ' ', $call->ended_reason) : '—' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="empty">{{ $emptyMessage }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
