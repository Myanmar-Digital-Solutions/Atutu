@extends('admin.layouts.app')

@section('title', 'Edit job #'.$job->id)
@section('heading', 'Jobs')
@section('subheading', $job->title.' · '.$job->company)

@section('content')
    @include('admin.jobs.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ route('admin.jobs.update', $job) }}">
            @csrf
            @method('PUT')

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title', $job->title) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="company">Company</label>
                    <input class="input" id="company" type="text" name="company" value="{{ old('company', $job->company) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category" required>
                        @foreach (\App\Modules\Jobs\Models\JobPosting::CATEGORIES as $option)
                            <option value="{{ $option }}" @selected(old('category', $job->category) === $option)>{{ str_replace('_', ' ', ucfirst($option)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="employment_type">Employment type</label>
                    <select class="select" id="employment_type" name="employment_type" required>
                        @foreach (\App\Modules\Jobs\Models\JobPosting::EMPLOYMENT_TYPES as $option)
                            <option value="{{ $option }}" @selected(old('employment_type', $job->employment_type) === $option)>{{ str_replace('_', ' ', ucfirst($option)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="location">Location</label>
                    <input class="input" id="location" type="text" name="location" value="{{ old('location', $job->location) }}" maxlength="120">
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input mono" id="currency" type="text" name="currency" value="{{ old('currency', $job->currency) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="salary_min">Salary min</label>
                    <input class="input" id="salary_min" type="number" name="salary_min" value="{{ old('salary_min', $job->salary_min) }}" min="0">
                </div>
                <div class="field">
                    <label for="salary_max">Salary max</label>
                    <input class="input" id="salary_max" type="number" name="salary_max" value="{{ old('salary_max', $job->salary_max) }}" min="0">
                </div>
                <div class="field">
                    <label for="contact_email">Contact email</label>
                    <input class="input" id="contact_email" type="email" name="contact_email" value="{{ old('contact_email', $job->contact_email) }}" maxlength="160">
                </div>
                <div class="field">
                    <label for="contact_phone">Contact phone</label>
                    <input class="input" id="contact_phone" type="text" name="contact_phone" value="{{ old('contact_phone', $job->contact_phone) }}" maxlength="40">
                </div>
                <div class="field">
                    <label for="apply_url">Apply URL</label>
                    <input class="input" id="apply_url" type="url" name="apply_url" value="{{ old('apply_url', $job->apply_url) }}" maxlength="500" placeholder="Leave empty for in-app applications">
                </div>
                <div class="field">
                    <label for="expires_at">Closes at</label>
                    <input class="input" id="expires_at" type="datetime-local" name="expires_at" value="{{ old('expires_at', $job->expires_at?->format('Y-m-d\TH:i')) }}">
                    <div class="cell-sub">Leave empty for no deadline.</div>
                </div>
                <div class="field full">
                    <label for="skills">Skills</label>
                    <input class="input" id="skills" type="text" name="skills" value="{{ old('skills', implode(', ', $job->skills ?? [])) }}" maxlength="600" placeholder="php, laravel, mysql">
                    <div class="cell-sub">Comma-separated tags used by search and alerts. Up to 12.</div>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="6" maxlength="20000">{{ old('description', $job->description) }}</textarea>
                </div>
                <div class="field full">
                    <label for="requirements">Requirements</label>
                    <textarea class="input" id="requirements" name="requirements" rows="5" maxlength="20000">{{ old('requirements', $job->requirements) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="is_remote" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_remote" value="1" @checked((bool) old('is_remote', $job->is_remote))>
                    Remote role
                </label>
                <input type="hidden" name="is_featured" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_featured" value="1" @checked((bool) old('is_featured', $job->is_featured))>
                    Featured
                </label>
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $job->is_active))>
                    Accepting applications
                </label>
                <button class="btn btn-primary" type="submit">Save changes</button>
                <a class="btn btn-muted" href="{{ route('admin.jobs.show', $job) }}">Cancel</a>
            </div>
        </form>

        <div class="panel-body">
            <div class="cell-sub">
                Slug <span class="mono">{{ $job->slug }}</span>
                · Employer
                @if ($job->employer)
                    <a href="{{ route('admin.users.show', $job->user_id) }}">{{ $job->employer->displayName() }}</a>
                @else
                    Platform
                @endif
                @if ($job->business)
                    · Business <span class="badge is-blue tiny">{{ $job->business->name }}</span>
                @endif
                · Posting fee {{ \App\Modules\Wallet\Support\Money::format($job->fee_paid, $job->currency) }}
            </div>
        </div>
    </section>
@endsection
