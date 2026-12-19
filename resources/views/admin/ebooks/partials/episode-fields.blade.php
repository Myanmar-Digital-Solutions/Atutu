<div class="form-grid">
    <div class="field">
        <label for="ep-number-{{ $episode?->id ?: 'new' }}">Number</label>
        <input class="input" id="ep-number-{{ $episode?->id ?: 'new' }}" name="number" type="number" min="1" max="100000" required
               value="{{ old('number', $episode?->number ?? $nextNumber) }}">
        <div class="field-help">Unique inside the run — the reader sorts by this, not by date.</div>
    </div>
    <div class="field">
        <label for="ep-title-{{ $episode?->id ?: 'new' }}">Title</label>
        <input class="input" id="ep-title-{{ $episode?->id ?: 'new' }}" name="title" maxlength="220" required
               value="{{ old('title', $episode?->title) }}">
    </div>
    <div class="field">
        <label for="ep-title-my-{{ $episode?->id ?: 'new' }}">Title (Myanmar)</label>
        <input class="input" id="ep-title-my-{{ $episode?->id ?: 'new' }}" name="title_my" maxlength="255"
               value="{{ old('title_my', $episode?->title_my) }}" placeholder="အခန်းခေါင်းစဉ်">
    </div>
    <div class="field">
        <label for="ep-format-{{ $episode?->id ?: 'new' }}">Body format</label>
        <select class="select" id="ep-format-{{ $episode?->id ?: 'new' }}" name="format" required>
            <option value="text" @selected(old('format', $episode?->format ?? 'text') === 'text')>Plain text — laid out by the reader</option>
            <option value="html" @selected(old('format', $episode?->format) === 'html')>HTML</option>
        </select>
    </div>
    <div class="field">
        <label for="ep-status-{{ $episode?->id ?: 'new' }}">State</label>
        <select class="select" id="ep-status-{{ $episode?->id ?: 'new' }}" name="status" required>
            <option value="draft" @selected(old('status', $episode?->status ?? 'draft') === 'draft')>Draft — only the desk sees it</option>
            <option value="scheduled" @selected(old('status', $episode?->status) === 'scheduled')>Scheduled — goes live at its time</option>
            <option value="published" @selected(old('status', $episode?->status) === 'published')>Published</option>
        </select>
    </div>
    <div class="field">
        <label for="ep-published-{{ $episode?->id ?: 'new' }}">Live at</label>
        <input class="input" id="ep-published-{{ $episode?->id ?: 'new' }}" type="datetime-local" name="published_at"
               value="{{ old('published_at', $episode?->published_at?->format('Y-m-d\TH:i')) }}">
        <div class="field-help">Blank means the moment you publish it.</div>
    </div>
    <div class="field">
        <label for="ep-issue-{{ $episode?->id ?: 'new' }}">Issue label</label>
        <input class="input" id="ep-issue-{{ $episode?->id ?: 'new' }}" name="issue_label" maxlength="80"
               value="{{ old('issue_label', $episode?->issue_label) }}" placeholder="March issue · Vol. 12">
    </div>
    <div class="field">
        <label for="ep-pages-{{ $episode?->id ?: 'new' }}">Pages</label>
        <input class="input" id="ep-pages-{{ $episode?->id ?: 'new' }}" name="pages" type="number" min="0" max="100000"
               value="{{ old('pages', $episode?->pages ?? '') }}">
        <div class="field-help">Used for the progress bar when the chapter ships a PDF.</div>
    </div>
    <div class="field full">
        <label for="ep-body-{{ $episode?->id ?: 'new' }}">Chapter text</label>
        <textarea class="input" id="ep-body-{{ $episode?->id ?: 'new' }}" name="body" rows="12"
                  placeholder="Paste the chapter. A daily novel is usually written the night before.">{{ old('body', $episode?->body) }}</textarea>
    </div>
    <div class="field">
        <label for="ep-file-{{ $episode?->id ?: 'new' }}">File instead of text</label>
        <input class="input" id="ep-file-{{ $episode?->id ?: 'new' }}" type="file" name="file" accept=".pdf,application/pdf">
        <div class="field-help">
            @if ($episode?->file_path)
                Current: {{ $episode->file_path }} — uploading replaces it.
            @else
                For a magazine issue or a cartoon page-set.
            @endif
        </div>
    </div>
    <div class="field">
        <label>Price</label>
        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
            <input type="hidden" name="is_free" value="0">
            <input type="checkbox" name="is_free" value="1" @checked(old('is_free', $episode?->is_free ?? false))>
            This chapter is free to read
        </label>
    </div>
</div>
