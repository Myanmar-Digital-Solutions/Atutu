@extends('admin.layouts.app')

@section('title', 'Chat #'.$conversation->id)
@section('heading', $conversation->title ?: 'Conversation #'.$conversation->id)
@section('subheading', ucfirst($conversation->type).' thread · '.$conversation->participants->count().' participants · '.number_format($messages->total()).' messages')

@section('content')
    @include('admin.conversations.partials.tabs')

    @php
        $tgPalette = ['#e17076', '#7bc862', '#e5ca77', '#65aadd', '#a695e7', '#ee7aae', '#6ec9cb', '#faa774'];

        $tgColor = function ($seed) use ($tgPalette) {
            return $tgPalette[abs((int) $seed) % count($tgPalette)];
        };

        $tgAvatarStyle = function ($seed, $label = null) use ($tgColor) {
            $color = $tgColor($seed);

            return 'background-color: '.$color.'; background-image: linear-gradient(150deg, '.$color.', color-mix(in srgb, '.$color.' 68%, #173042));';
        };

        $tgInitial = function ($label) {
            $letter = mb_strtoupper(mb_substr(ltrim((string) $label), 0, 1));

            return $letter !== '' ? $letter : '#';
        };

        $tgOnline = fn ($user) => $user !== null
            && $user->last_seen_at !== null
            && $user->last_seen_at->gt(now()->subMinute());

        $tgSeen = function ($user) use ($tgOnline) {
            if ($tgOnline($user)) {
                return 'online';
            }

            if ($user !== null && $user->last_seen_at !== null) {
                return 'last seen '.$user->last_seen_at->diffForHumans(short: true);
            }

            return 'last seen a long time ago';
        };

        $tgSize = function ($bytes) {
            $b = (int) $bytes;

            if ($b >= 1048576) {
                return round($b / 1048576, 1).' MB';
            }

            if ($b >= 1024) {
                return round($b / 1024, 1).' KB';
            }

            return $b.' B';
        };

        $tgAttachmentKind = function ($message) {
            $mime = (string) $message->attachment_mime;

            return match (true) {
                str_starts_with($mime, 'image/') => 'image',
                str_starts_with($mime, 'video/') => 'video',
                str_starts_with($mime, 'audio/') => 'audio',
                default => 'file',
            };
        };

        $selfId = $conversation->created_by;
        $displayUser = $conversation->participants
            ->firstWhere('id', '!=', $selfId) ?? $conversation->participants->first();
        $onlineCount = $conversation->participants->filter($tgOnline)->count();
        $threadTitle = $conversation->title
            ?: ($conversation->isGroup()
                ? $conversation->participants->map->displayName()->implode(', ')
                : $displayUser?->displayName() ?? 'Conversation #'.$conversation->id);

        $hasSearch = $search !== '' || $messageType !== 'all';
    @endphp

    <div class="tg-messenger">
        <section class="tg-chatpane">
            <header class="tg-head">
                <a class="tg-iconbtn" href="{{ route('admin.conversations.index') }}" title="Back to conversations" aria-label="Back to conversations">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
                </a>
                <span class="tg-avatar" style="{{ $tgAvatarStyle($conversation->id) }}" aria-hidden="true">{{ $tgInitial($threadTitle) }}</span>
                <div class="tg-head-info">
                    <span class="tg-head-title">{{ $threadTitle }}</span>
                    <span class="tg-head-sub">
                        @if ($conversation->isGroup())
                            {{ $conversation->participants->count() }} {{ Str::plural('member', $conversation->participants->count()) }}
                            @if ($onlineCount > 0)
                                , {{ $onlineCount }} online
                            @endif
                        @else
                            {{ $tgSeen($displayUser) }}
                        @endif
                    </span>
                </div>
                <div class="tg-head-actions">
                    <a class="tg-iconbtn" href="{{ route('admin.conversations.messages.export', $conversation) }}" title="Export messages" aria-label="Export messages">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></svg>
                    </a>
                    <a class="tg-iconbtn" href="{{ route('admin.calls.history') }}" title="Call history" aria-label="Call history">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.7 2Z"/></svg>
                    </a>
                </div>
            </header>

            <details class="tg-searchbar" @if ($hasSearch) open @endif>
                <summary>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
                    Search in conversation
                </summary>
                <form method="GET" action="{{ route('admin.conversations.show', $conversation) }}">
                    <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search message text">
                    <select class="select" name="message_type" onchange="this.form.submit()">
                        <option value="all">All types</option>
                        @foreach ($messageTypes as $option)
                            <option value="{{ $option }}" @selected($messageType === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-sm" type="submit">Search</button>
                    @if ($hasSearch)
                        <a class="btn btn-sm btn-muted" href="{{ route('admin.conversations.show', $conversation) }}">Reset</a>
                    @endif
                </form>
            </details>

            @if ($conversation->pinnedMessage)
                <div class="tg-pinned">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14.6 2.3a1 1 0 0 0-1.4 0l-1.1 1.1 8.5 8.5 1.1-1.1a1 1 0 0 0 0-1.4l-7.1-7.1ZM10.9 5.1l-6.7 1.4a1 1 0 0 0-.5 1.7l4.6 4.6-4.4 8.9a.5.5 0 0 0 .7.7l8.9-4.4 4.6 4.6a1 1 0 0 0 1.7-.5l1.4-6.7-10.3-10.3Z" opacity=".9"/></svg>
                    <span class="tg-pinned-label">Pinned</span>
                    <span class="tg-pinned-text">{{ \Illuminate\Support\Str::limit($conversation->pinnedMessage->body, 120) }}</span>
                </div>
            @endif

            <div class="tg-scroll">
                @php
                    $pageMessages = $messages->getCollection()->reverse();
                    $previousSenderId = null;
                    $previousDate = null;
                @endphp

                @forelse ($pageMessages as $message)
                    @php
                        $sender = $message->sender;
                        $senderName = $sender?->displayName() ?? 'Deleted member';
                        $isOut = $message->user_id !== null && (int) $message->user_id === (int) $selfId;
                        $messageDate = $message->created_at?->format('Y-m-d');
                        $newDay = $messageDate !== null && $messageDate !== $previousDate;
                        $isContinuation = $previousSenderId !== null
                            && (int) $previousSenderId === (int) ($message->user_id ?? 0)
                            && ! $newDay;
                        $attachmentUrl = $message->attachmentUrl();
                        $attachmentKind = $message->attachment_path !== null
                            ? $tgAttachmentKind($message)
                            : null;
                    @endphp

                    @if ($message->isSystem())
                        <div class="tg-day"><span>{{ $message->body }}</span></div>
                    @else
                        @if ($newDay)
                            <div class="tg-day"><span>{{ $message->created_at?->format('F j') }}</span></div>
                        @endif

                        <div class="tg-row {{ $isOut ? 'tg-row-out' : '' }} {{ (! $isOut && ! $isContinuation) ? 'has-avatar' : '' }}">
                            @if (! $isOut)
                                <a class="tg-avatar" style="{{ $tgAvatarStyle($message->user_id ?? $message->id) }}" href="{{ route('admin.users.show', $message->user_id) }}" aria-hidden="true">{{ $tgInitial($senderName) }}</a>
                            @endif

                            <div class="tg-bubble">
                                @if (! $isOut && $conversation->isGroup() && ! $isContinuation)
                                    <span class="tg-sender" style="color: {{ $tgColor($message->user_id ?? 0) }};">
                                        <a href="{{ route('admin.users.show', $message->user_id) }}" style="color: inherit;">{{ $senderName }}</a>
                                    </span>
                                @endif

                                @if ($attachmentKind === 'image' && $attachmentUrl)
                                    <a class="tg-photo" href="{{ $attachmentUrl }}" target="_blank" rel="noopener">
                                        <img src="{{ $attachmentUrl }}" alt="{{ $message->attachment_name }}" loading="lazy">
                                    </a>
                                @elseif ($attachmentKind !== null)
                                    <div class="tg-file">
                                        <span class="tg-file-icon" aria-hidden="true">
                                            @if ($attachmentKind === 'video')
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4Z"/></svg>
                                            @elseif ($attachmentKind === 'audio')
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>
                                            @else
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg>
                                            @endif
                                        </span>
                                        <span class="tg-file-main">
                                            <span class="tg-file-name">{{ $message->attachment_name ?: ucfirst($attachmentKind) }}</span>
                                            <span class="tg-file-size">
                                                {{ $tgSize($message->attachment_size ?? 0) }}
                                                @if ($attachmentKind === 'audio' && $message->attachment_duration)
                                                    · {{ intdiv($message->attachment_duration, 60).':'.str_pad((string) ($message->attachment_duration % 60), 2, '0', STR_PAD_LEFT) }}
                                                @endif
                                            </span>
                                        </span>
                                        @if ($attachmentUrl)
                                            <a class="tg-file-dl" href="{{ $attachmentUrl }}" target="_blank" rel="noopener" title="Download" aria-label="Download attachment">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/></svg>
                                            </a>
                                        @endif
                                    </div>
                                @endif

                                @if (trim((string) $message->body) !== '')
                                    <p class="tg-text">{!! nl2br(e($message->body)) !!}</p>
                                @endif

                                <span class="tg-meta">
                                    @if ($message->type !== 'text')
                                        <span class="tg-type-tag">{{ $message->type }}</span>
                                    @endif
                                    @if ($message->edited_at)
                                        <span title="Edited">edited</span>
                                    @endif
                                    {{ $message->created_at?->format('g:i A') }}
                                </span>
                            </div>
                        </div>

                        @php
                            $previousSenderId = $message->user_id;
                            $previousDate = $messageDate;
                        @endphp
                    @endif
                @empty
                    <div class="tg-empty">{{ $search !== '' || $messageType !== 'all' ? 'No messages match this search.' : 'This conversation has no messages.' }}</div>
                @endforelse
            </div>

            <div class="tg-composer">
                <span class="tg-iconbtn" title="Read-only admin view" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                </span>
                <input class="tg-compose-input" type="text" placeholder="Write a message..." disabled title="Admin view is read-only">
                <span class="tg-iconbtn" title="Read-only admin view" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><path d="M9 9h.01"/><path d="M15 9h.01"/></svg>
                </span>
                <span class="tg-iconbtn" title="Read-only admin view" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v1a7 7 0 0 0 14 0v-1"/><path d="M12 18v4"/></svg>
                </span>
                <span class="tg-composer-note">Read-only</span>
            </div>

            <div class="tg-chat-foot">
                @include('admin.partials.pagination', ['paginator' => $messages])
            </div>
        </section>

        <aside class="tg-profile">
            <div class="tg-profile-top">
                <a class="tg-iconbtn" href="{{ route('admin.conversations.index') }}" title="Close" aria-label="Close profile panel">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </a>
            </div>

            <div class="tg-profile-head">
                <span class="tg-avatar tg-avatar-lg" style="{{ $tgAvatarStyle($conversation->id) }}" aria-hidden="true">{{ $tgInitial($threadTitle) }}</span>
                <div>
                    <div class="tg-profile-name">{{ $threadTitle }}</div>
                    <div class="tg-profile-sub">
                        @if ($conversation->isGroup())
                            {{ $conversation->participants->count() }} {{ Str::plural('member', $conversation->participants->count()) }}
                            @if ($onlineCount > 0)
                                , {{ $onlineCount }} online
                            @endif
                        @else
                            {{ $tgSeen($displayUser) }}
                        @endif
                    </div>
                </div>
            </div>

            <div class="tg-profile-actions">
                <a class="tg-pbtn" href="{{ route('admin.conversations.messages.export', $conversation) }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></svg>
                    Export
                </a>
                <a class="tg-pbtn" href="{{ route('admin.calls.history') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.7 2Z"/></svg>
                    Calls
                </a>
                <a class="tg-pbtn" href="{{ route('admin.users.show', $displayUser) }}" @if (! $displayUser) style="pointer-events: none; opacity: 0.5;" @endif>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    Member
                </a>
            </div>

            <div class="tg-sec">
                <div class="tg-info-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg>
                    <span>Photos</span>
                    <strong>{{ number_format($mediaCounts['photos']) }}</strong>
                </div>
                <div class="tg-info-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4Z"/></svg>
                    <span>Videos</span>
                    <strong>{{ number_format($mediaCounts['videos']) }}</strong>
                </div>
                <div class="tg-info-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg>
                    <span>Files</span>
                    <strong>{{ number_format($mediaCounts['files']) }}</strong>
                </div>
                <div class="tg-info-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.7 2Z"/></svg>
                    <span>Calls</span>
                    <strong>{{ number_format($callsCount) }}</strong>
                </div>
                <div class="tg-info-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4"/><path d="M8 3v4"/><path d="M3 11h18"/></svg>
                    <span>Created</span>
                    <strong>{{ $conversation->created_at?->format('M j, Y') }}</strong>
                </div>
            </div>

            <div class="tg-sec">
                <div class="tg-sec-title">
                    <span>{{ number_format($conversation->participants->count()) }} members</span>
                </div>
                @foreach ($conversation->participants as $participant)
                    @php($role = $conversation->participantRole($participant->id))
                    <a class="tg-member" href="{{ route('admin.users.show', $participant) }}">
                        <span class="tg-avatar tg-avatar-sm" style="{{ $tgAvatarStyle($participant->id) }}" aria-hidden="true">{{ $tgInitial($participant->displayName()) }}</span>
                        <span class="tg-member-main">
                            <span class="tg-member-name">
                                {{ $participant->displayName() }}
                                @if ($participant->isBanned())
                                    <span class="tg-role is-banned">banned</span>
                                @endif
                            </span>
                            <span class="tg-member-sub">
                                @if ($tgOnline($participant))
                                    <span class="is-online">online</span>
                                @else
                                    {{ $tgSeen($participant) }}
                                @endif
                            </span>
                        </span>
                        @if ($role && $role !== 'member')
                            <span class="tg-role {{ $role === 'admin' ? 'is-admin' : '' }}">{{ $role }}</span>
                        @endif
                    </a>
                @endforeach
            </div>

            <div class="tg-sec">
                <div class="tg-sec-title">
                    <span>Recent calls</span>
                    <a href="{{ route('admin.calls.history') }}">All calls</a>
                </div>
                @forelse ($calls as $call)
                    <div class="tg-call">
                        <span class="tg-avatar tg-avatar-sm" style="{{ $tgAvatarStyle($call->caller?->id ?? $call->id) }}" aria-hidden="true">{{ $tgInitial($call->caller?->displayName() ?? '?') }}</span>
                        <span class="tg-call-main">
                            <span class="tg-call-name">{{ $call->caller?->displayName() }} → {{ $call->callee?->displayName() }}</span>
                            <span class="tg-call-sub">
                                {{ $call->created_at?->format('M j, g:i A') }}
                                @php($duration = $call->durationSeconds())
                                @if ($duration !== null)
                                    · {{ intdiv($duration, 60).':'.str_pad((string) ($duration % 60), 2, '0', STR_PAD_LEFT) }}
                                @endif
                            </span>
                        </span>
                        @if ($call->isActive())
                            <span class="tg-state is-active">Active</span>
                        @elseif ($call->isRinging())
                            <span class="tg-state is-ringing">Ringing</span>
                        @else
                            <span class="tg-state is-ended">Ended</span>
                        @endif
                    </div>
                @empty
                    <div class="tg-empty is-plain">No calls in this conversation.</div>
                @endforelse
            </div>
        </aside>
    </div>

    @if ($messagesByType->isNotEmpty())
        <section class="panel" style="margin-top: 20px;">
            <div class="panel-head">
                <h2 class="panel-title">Message mix</h2>
                <span class="badge is-gray">{{ number_format($messagesByType->sum()) }} messages</span>
            </div>
            @include('admin.partials.bar-list', ['items' => $messagesByType->map(fn ($total, $type) => ['label' => ucfirst($type), 'value' => $total])->values()->all()])
        </section>
    @endif
@endsection
