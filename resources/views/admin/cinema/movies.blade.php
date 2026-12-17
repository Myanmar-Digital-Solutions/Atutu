@extends('admin.layouts.app')

@section('title', 'Cinema movies')
@section('heading', 'Cinema movies')
@section('subheading', 'Titles, ratings, artwork and what is showing')

@section('content')
    @include('admin.cinema.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a movie</h2>
        </div>
        <form method="POST" action="{{ route('admin.cinema.movies.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="movie_slug">Slug</label>
                    <input class="input" id="movie_slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="160" placeholder="Auto from title">
                </div>
                <div class="field">
                    <label for="duration_minutes">Duration (minutes)</label>
                    <input class="input" id="duration_minutes" type="number" min="1" max="600" name="duration_minutes" value="{{ old('duration_minutes', 120) }}" required>
                </div>
                <div class="field">
                    <label for="age_rating">Age rating</label>
                    <select class="select" id="age_rating" name="age_rating">
                        @foreach ($ageRatings as $rating)
                            <option value="{{ $rating }}" @selected(old('age_rating', 'G') === $rating)>{{ $rating }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="language">Language</label>
                    <input class="input" id="language" type="text" name="language" value="{{ old('language', 'English') }}" maxlength="60">
                </div>
                <div class="field">
                    <label for="release_date">Release date</label>
                    <input class="input" id="release_date" type="date" name="release_date" value="{{ old('release_date') }}">
                </div>
                <div class="field">
                    <label for="movie_status">Status</label>
                    <select class="select" id="movie_status" name="status">
                        @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                            <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="poster_url">Poster URL</label>
                    <input class="input" id="poster_url" type="url" name="poster_url" value="{{ old('poster_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="backdrop_url">Backdrop URL</label>
                    <input class="input" id="backdrop_url" type="url" name="backdrop_url" value="{{ old('backdrop_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="trailer_url">Trailer URL</label>
                    <input class="input" id="trailer_url" type="url" name="trailer_url" value="{{ old('trailer_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="genres">Genres (one per line)</label>
                    <textarea class="input" id="genres" name="genres" rows="2" maxlength="500">{{ old('genres') }}</textarea>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured movie
                    </label>
                </div>
                <div class="field full">
                    <label for="synopsis">Synopsis</label>
                    <textarea class="input" id="synopsis" name="synopsis" rows="3" maxlength="5000">{{ old('synopsis') }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create movie</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Movies</h2>
            <span class="badge is-gray">{{ number_format($movies->total()) }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Movie</th>
                        <th>Rating</th>
                        <th class="num">Duration</th>
                        <th class="num">Upcoming showtimes</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($movies as $movie)
                        <tr>
                            <td>
                                <strong>{{ $movie->title }}</strong>
                                <span class="cell-sub">{{ $movie->slug }}</span>
                            </td>
                            <td>{{ $movie->age_rating }}</td>
                            <td class="num">{{ (int) $movie->duration_minutes }} min</td>
                            <td class="num">{{ (int) $movie->upcoming_showtimes_count }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.cinema.movies.status', $movie) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                                            <option value="{{ $status }}" @selected($movie->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <details class="cell-details">
                                    <summary>Edit</summary>
                                    <form method="POST" action="{{ route('admin.cinema.movies.update', $movie) }}" class="stack-form">
                                        @csrf
                                        <div class="form-grid">
                                            <div class="field">
                                                <label>Title</label>
                                                <input class="input" type="text" name="title" value="{{ $movie->title }}" maxlength="160" required>
                                            </div>
                                            <div class="field">
                                                <label>Slug</label>
                                                <input class="input" type="text" name="slug" value="{{ $movie->slug }}" maxlength="160">
                                            </div>
                                            <div class="field">
                                                <label>Duration (minutes)</label>
                                                <input class="input" type="number" min="1" max="600" name="duration_minutes" value="{{ $movie->duration_minutes }}" required>
                                            </div>
                                            <div class="field">
                                                <label>Age rating</label>
                                                <select class="select" name="age_rating">
                                                    @foreach ($ageRatings as $rating)
                                                        <option value="{{ $rating }}" @selected($movie->age_rating === $rating)>{{ $rating }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Language</label>
                                                <input class="input" type="text" name="language" value="{{ $movie->language }}" maxlength="60">
                                            </div>
                                            <div class="field">
                                                <label>Release date</label>
                                                <input class="input" type="date" name="release_date" value="{{ optional($movie->release_date)->toDateString() }}">
                                            </div>
                                            <div class="field">
                                                <label>Poster URL</label>
                                                <input class="input" type="url" name="poster_url" value="{{ $movie->poster_url }}" maxlength="500">
                                            </div>
                                            <div class="field">
                                                <label>Backdrop URL</label>
                                                <input class="input" type="url" name="backdrop_url" value="{{ $movie->backdrop_url }}" maxlength="500">
                                            </div>
                                            <div class="field">
                                                <label>Trailer URL</label>
                                                <input class="input" type="url" name="trailer_url" value="{{ $movie->trailer_url }}" maxlength="500">
                                            </div>
                                            <div class="field">
                                                <label>Genres (one per line)</label>
                                                <textarea class="input" name="genres" rows="2">{{ implode("\n", $movie->genres ?? []) }}</textarea>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select class="select" name="status">
                                                    @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                                                        <option value="{{ $status }}" @selected($movie->status === $status)>{{ ucfirst($status) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label class="check">
                                                    <input type="hidden" name="is_featured" value="0">
                                                    <input type="checkbox" name="is_featured" value="1" @checked($movie->is_featured)>
                                                    Featured
                                                </label>
                                            </div>
                                            <div class="field full">
                                                <label>Synopsis</label>
                                                <textarea class="input" name="synopsis" rows="2">{{ $movie->synopsis }}</textarea>
                                            </div>
                                        </div>
                                        <button class="btn btn-primary" type="submit">Save movie</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No movies yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $movies])
    </section>
@endsection
