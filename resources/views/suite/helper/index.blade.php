@extends('suite.layouts.app')

@php
    $currentApp = (string) request()->route('app');
    $threadId = $thread?->id;
@endphp

@section('title', 'Guide')

@section('chips')
    <span class="suite-chip">{{ count($subjects) }} subjects, written into this build</span>
    <span class="suite-chip is-ok">No model, no network, no keys</span>
@endsection

@section('actions')
    @if ($threadId)
        <form method="POST" action="{{ route('suite.helper.clear') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="thread" value="{{ $threadId }}">
            <button class="btn btn-ghost btn-sm" type="submit">Start over</button>
        </form>
    @endif
    <a class="btn btn-ghost btn-sm" href="{{ route('suite.home') }}">Dashboard</a>
@endsection

@section('lede', 'Ask how a screen works or what a number means. Every answer is written into this build or read from the screens you can already open — the guide has no outside knowledge and will not invent one.')

@section('content')
    <div class="guide">
        <div class="guide-log" id="guide-log" role="log" aria-live="polite">
            @forelse ($turns as $turn)
                @include('suite.helper.partials.turn', ['turn' => $turn])
            @empty
                <div class="panel guide-blank">
                    <div class="panel-body">
                        <p class="cell-sub">Nothing asked yet. These are the questions the guide answers best:</p>
                        <div class="suite-chip-set">
                            @foreach ($suggestions as $suggestion)
                                <button type="button" class="suite-chip" data-ask="{{ $suggestion }}">{{ $suggestion }}</button>
                            @endforeach
                        </div>
                        @if ($threads !== [])
                            <div class="guide-resume">
                                <span class="guide-shelf-name">Earlier conversations</span>
                                @foreach ($threads as $past)
                                    <a class="guide-resume-link" href="{{ route('suite.helper', ['t' => $past->id]) }}">
                                        {{ $past->title ?? 'Untitled' }}
                                        <span class="badge tiny is-gray">{{ $past->turns_count }} {{ Str::plural('question', $past->turns_count) }}</span>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            @endforelse

            <div class="guide-pending" id="guide-pending" hidden>
                <span>Reading your workspace</span>
                <i></i><i></i><i></i>
            </div>
        </div>

        <form method="POST" action="{{ route('suite.helper.ask') }}" id="guide-form" class="guide-bar">
            @csrf
            <input type="hidden" name="thread" value="{{ $threadId }}">
            <input type="hidden" name="app" value="{{ $currentApp }}">
            <label class="field-label" for="guide-question">Ask the guide</label>
            <div class="guide-bar-row">
                <input class="input" id="guide-question" name="question" maxlength="300" autocomplete="off"
                       placeholder="How do I approve a leave request?" required>
                <button class="btn btn-primary" type="submit">Ask</button>
            </div>
            <span class="field-help" id="guide-hint">A question, in plain words. Numbers come from your own workspace.</span>
        </form>
    </div>

    @if ($turns !== [])
        <details class="panel guide-subjects">
            <summary class="panel-head">
                <h2 class="panel-title">What the guide knows</h2>
            </summary>
            <div class="panel-body">
                @foreach ($subjects as $group => $titles)
                    <div class="guide-shelf">
                        <span class="guide-shelf-name">{{ $group }}</span>
                        <div class="suite-chip-set">
                            @foreach ($titles as $subject)
                                <button type="button" class="suite-chip" data-ask="{{ $subject['title'] }}">{{ $subject['title'] }}</button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </details>
    @endif
@endsection

@section('script')
<script>
    (function () {
        var form = document.getElementById('guide-form');
        var log = document.getElementById('guide-log');

        if (! form || ! log) {
            return;
        }

        var input = document.getElementById('guide-question');
        var pending = document.getElementById('guide-pending');
        var hint = document.getElementById('guide-hint');
        var token = form.querySelector('input[name="_token"]');
        var thread = form.querySelector('input[name="thread"]');

        function row(html) {
            pending.insertAdjacentHTML('beforebegin', html);
        }

        // The desk is a conversation, so a question and its answer appear together
        // instead of the page reloading. Without this the form still posts normally.
        form.addEventListener('submit', function (event) {
            if (form.classList.contains('is-busy') || input.value.trim() === '') {
                return;
            }

            event.preventDefault();

            var body = new FormData(form);
            body.set('partial', '1');

            form.classList.add('is-busy');
            form.setAttribute('aria-busy', 'true');
            log.appendChild(pending);
            pending.hidden = false;
            log.scrollTop = log.scrollHeight;

            fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': token ? token.value : '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'text/html'
                }
            }).then(function (reply) {
                if (! reply.ok) {
                    throw new Error('unavailable');
                }

                var minted = reply.headers.get('X-Guide-Thread');

                if (minted) {
                    thread.value = minted;
                }

                return reply.text();
            }).then(function (html) {
                var blank = log.querySelector('.guide-blank');

                if (blank) {
                    blank.remove();
                }

                row(html);
                input.value = '';
                hint.textContent = 'Ask another, or pick a subject under the answers.';
                log.scrollTop = log.scrollHeight;
            }).catch(function () {
                row('<div class="guide-error" role="alert">The guide could not reach the workspace just now. '
                    + 'Your question is still in the box — press Ask again.</div>');
            }).finally(function () {
                pending.hidden = true;
                form.classList.remove('is-busy');
                form.removeAttribute('aria-busy');
                input.focus();
            });
        });

        // Delegated on the document, not on the log: the subjects under the answers
        // are the same kind of prompt as a chip inside one, and a name a person can
        // see has to be a name they can ask.
        document.addEventListener('click', function (event) {
            var chip = event.target.closest('[data-ask]');

            if (! chip || form.classList.contains('is-busy')) {
                return;
            }

            input.value = chip.getAttribute('data-ask');
            form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        });
    })();
</script>
@endsection
