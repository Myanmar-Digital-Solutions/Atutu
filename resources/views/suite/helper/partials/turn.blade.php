<article class="guide-turn">
    <div class="guide-ask">
        <p class="guide-question">{{ $turn['question'] }}</p>
        @if (! empty($turn['asked_at']))
            <span class="guide-when">{{ \Illuminate\Support\Carbon::parse($turn['asked_at'])->format('j M, H:i') }}</span>
        @endif
    </div>

    @include('suite.helper.partials.answer', ['answer' => $turn['answer']])
</article>
