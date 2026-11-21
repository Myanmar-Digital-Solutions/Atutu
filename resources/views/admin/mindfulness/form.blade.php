@extends('admin.layouts.app')

@section('title', $item->exists ? 'Edit mindfulness item' : 'Upload mindfulness content')
@section('heading', $item->exists ? 'Edit mindfulness item' : 'Upload mindfulness content')
@section('subheading', 'Books, MP3 talks, videos and guided practice for the Mindfulness mini app')

@section('content')
    <form method="POST"
          action="{{ $item->exists ? route('admin.mindfulness.update', $item) : route('admin.mindfulness.store') }}"
          enctype="multipart/form-data">
        @csrf
        @if ($item->exists)
            @method('PUT')
        @endif

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Content details</h2>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.mindfulness.index') }}">Back to list</a>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="type">Type</label>
                        <select class="select" id="type" name="type" required>
                            @foreach (\App\Modules\Mindfulness\Models\MindfulnessItem::TYPES as $option)
                                <option value="{{ $option }}" @selected(old('type', $item->type) === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="topic">Topic</label>
                        <select class="select" id="topic" name="topic" required>
                            @foreach ($topics as $option)
                                <option value="{{ $option }}" @selected(old('topic', $item->topic) === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="title">Title</label>
                        <input class="input" id="title" name="title" maxlength="180" value="{{ old('title', $item->title) }}" required>
                    </div>
                    <div class="field">
                        <label for="title_myanmar">Myanmar title</label>
                        <input class="input" id="title_myanmar" name="title_myanmar" maxlength="220" value="{{ old('title_myanmar', $item->title_myanmar) }}" placeholder="မြန်မာလို ခေါင်းစဉ်">
                    </div>
                    <div class="field">
                        <label for="teacher">Teacher / author</label>
                        <input class="input" id="teacher" name="teacher" maxlength="120" value="{{ old('teacher', $item->teacher) }}">
                    </div>
                    <div class="field">
                        <label for="narrator">Narrator</label>
                        <input class="input" id="narrator" name="narrator" maxlength="120" value="{{ old('narrator', $item->narrator) }}" placeholder="For audio and video">
                    </div>
                    <div class="field">
                        <label for="language">Language</label>
                        <select class="select" id="language" name="language" required>
                            <option value="my" @selected(old('language', $item->language) === 'my')>Myanmar</option>
                            <option value="en" @selected(old('language', $item->language) === 'en')>English</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="position">Position</label>
                        <input class="input" id="position" type="number" min="0" name="position" value="{{ old('position', $item->position ?? 0) }}">
                    </div>
                    <div class="field full">
                        <label for="description">Description</label>
                        <textarea class="input" id="description" name="description" rows="4" maxlength="5000" placeholder="What this talk or book covers">{{ old('description', $item->description) }}</textarea>
                        <div class="field-help">For articles this is the full text readers will see.</div>
                    </div>
                    <div class="field full">
                        <label for="excerpt">Excerpt</label>
                        <textarea class="input" id="excerpt" name="excerpt" rows="2" maxlength="280" placeholder="Short teaser shown on the article card">{{ old('excerpt', $item->excerpt) }}</textarea>
                        <div class="field-help">Used on Dhamma article cards. Leave empty for audio, video and books.</div>
                    </div>
                    <div class="field">
                        <label for="duration_seconds">Duration (seconds)</label>
                        <input class="input" id="duration_seconds" type="number" min="0" name="duration_seconds" value="{{ old('duration_seconds', $item->duration_seconds ?? 0) }}" placeholder="3600">
                        <div class="field-help">Used for audio, video and guided practice.</div>
                    </div>
                    <div class="field">
                        <label for="page_count">Pages</label>
                        <input class="input" id="page_count" type="number" min="0" name="page_count" value="{{ old('page_count', $item->page_count ?? 0) }}">
                        <div class="field-help">Used for PDF books.</div>
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_published" value="0">
                            <input type="checkbox" name="is_published" value="1" @checked(old('is_published', $item->is_published ?? true))>
                            Published
                        </label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $item->is_featured ?? false))>
                            Featured on the home screen
                        </label>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Files</h2>
                <span class="badge is-gray">Admin upload</span>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="cover">Cover image</label>
                        <input class="input" id="cover" type="file" name="cover" accept="image/jpeg,image/png,image/webp">
                        <div class="field-help">JPG, PNG or WebP. Max {{ number_format((int) config('atutu.mindfulness.cover_max_kb', 5120) / 1024) }} MB.</div>
                        @if ($item->cover_path)
                            <div class="field-help">A cover is already uploaded — choosing a new file replaces it.</div>
                        @endif
                        @error('cover')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="media">Content file</label>
                        <input class="input" id="media" type="file" name="media">
                        <div class="field-help" id="media-help">
                            Book: PDF · Article: no file (text only) · MP3: MP3, M4A, AAC, WAV · Video: MP4, WebM · Practice: MP3 or MP4 · Guide: no file (text only).
                            Max {{ number_format((int) config('atutu.mindfulness.media_max_kb', 512000) / 1024) }} MB.
                        </div>
                        @if ($item->hasMedia())
                            <div class="field-help">
                                Current file: <strong>{{ basename($item->media_path) }}</strong>
                                ({{ $item->media_mime ?: 'file' }} · {{ number_format($item->media_size / 1048576, 1) }} MB) — uploading a new file replaces it.
                            </div>
                        @endif
                        @error('media')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">{{ $item->exists ? 'Save changes' : 'Create item' }}</button>
            </div>
        </section>
    </form>

    <script>
        (function () {
            const rules = {
                book: { accept: '.pdf,application/pdf' },
                audio: { accept: '.mp3,.m4a,.aac,.wav,.ogg,.opus,audio/*' },
                video: { accept: '.mp4,.webm,.mov,.m4v,video/*' },
                practice: { accept: '.mp3,.m4a,.mp4,.webm,audio/*,video/*' },
                article: null,
                guide: null,
            };
            const type = document.getElementById('type');
            const media = document.getElementById('media');
            if (!type || !media) return;
            const apply = () => {
                const rule = rules[type.value] || rules.book;
                media.disabled = rule === null;
                media.accept = rule === null ? '' : rule.accept;
                media.closest('.field').style.opacity = rule === null ? '0.55' : '1';
            };
            apply();
            type.addEventListener('change', () => {
                apply();
                media.value = '';
            });
        })();
    </script>
@endsection
