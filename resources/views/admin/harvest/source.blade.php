@extends('admin.layouts.app')

@section('title', $source->exists ? 'Edit source' : 'Add a harvest source')
@section('heading', $source->exists ? 'Edit '.$source->name : 'Add a harvest source')
@section('subheading', 'What may be fetched, how often, and what happens when it moves')

@section('content')
    @include('admin.harvest.partials.tabs')

    @php
        $hostsValue = old('hosts', implode(', ', (array) ($source->hosts ?? [])));
        $paramsValue = old('params', $source->params === null ? '' : json_encode($source->params, JSON_UNESCAPED_SLASHES));
        $queryValue = old('query', (string) ($source->query ?? ''));
    @endphp

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">The source</h2>
                <span class="cell-sub">Only hosts named here — plus the platform allow-list in <span class="mono">config/harvest.php</span> — may ever be fetched, and always over https</span>
            </div>
            <form method="POST" action="{{ $source->exists ? route('admin.harvest.sources.update', $source) : route('admin.harvest.sources.store') }}">
                @csrf
                @if ($source->exists)
                    @method('PUT')
                @endif

                <div class="panel-body form-grid">
                    <div class="field">
                        <label for="name">Name</label>
                        <input @class(['input', 'is-invalid' => $errors->has('name')]) id="name" type="text" name="name" maxlength="160"
                               value="{{ old('name', $source->name) }}" placeholder="YBS official route list" required>
                        @error('name')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="target">Fills which catalogue</label>
                        <select @class(['select', 'is-invalid' => $errors->has('target')]) id="target" name="target" required>
                            @foreach ($targets as $key)
                                <option value="{{ $key }}" @selected(old('target', $source->target) === $key)>{{ $labels[$key] ?? $key }}</option>
                            @endforeach
                        </select>
                        @error('target')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="kind">Shape to read</label>
                        <select @class(['select', 'is-invalid' => $errors->has('kind')]) id="kind" name="kind" required>
                            @foreach ($connectorKinds as $key => $label)
                                <option value="{{ $key }}" @selected(old('kind', $source->kind) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('kind')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="url">Address</label>
                        <input @class(['input mono', 'is-invalid' => $errors->has('url')]) id="url" type="url" name="url" maxlength="500"
                               value="{{ old('url', $source->url) }}" placeholder="https://example.org/api/routes.json">
                        <p class="cell-sub">https only. A local file source names its path in the Query box below, and Wiktionary and Commons default to their own hosts.</p>
                        @error('url')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="hosts">Extra hosts this source may use</label>
                        <input class="input mono" id="hosts" type="text" name="hosts" maxlength="500"
                               value="{{ $hostsValue }}" placeholder="data.overpass.example, feeds.partner.example">
                        <p class="cell-sub">Comma separated, host names only. Leave blank to use the platform allow-list.</p>
                        @error('hosts')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="max_items">Rows per run</label>
                        <input @class(['input', 'is-invalid' => $errors->has('max_items')]) id="max_items" type="number" name="max_items"
                               min="1" max="500" value="{{ old('max_items', $source->max_items ?: 100) }}" required>
                        <p class="cell-sub">Capped by <span class="mono">harvest.max_items_per_run</span> so one feed cannot flood the queue.</p>
                        @error('max_items')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field" style="grid-column:1 / -1;">
                        <label for="query">Overpass query, or the path of a local file</label>
                        <textarea class="input mono" id="query" name="query" rows="5" maxlength="5000"
                                  placeholder="[out:json][timeout:60];&#10;area[&quot;ISO3166-1&quot;=&quot;MM&quot;][admin_level=2]-&gt;.country;&#10;area[&quot;name:en&quot;=&quot;Yangon Region&quot;](area.country)-&gt;.city;&#10;nwr[&quot;amenity&quot;=&quot;pharmacy&quot;][&quot;name&quot;](area.city);&#10;out center 100;&#10;&#10;# or, for a file source: storage/app/harvest/prices.json">{{ $queryValue }}</textarea>
                        @error('query')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field" style="grid-column:1 / -1;">
                        <label for="params">Parameters, as a JSON object</label>
                        <textarea class="input mono" id="params" name="params" rows="4" maxlength="4000"
                                  placeholder='{"path":"data.quotes","id":"ref"} or {"words":["mingalabar","thanaka"]} or {"search":"Inle Lake video","limit":8}'>{{ $paramsValue }}</textarea>
                        <p class="cell-sub">
                            <span class="mono">path</span> is where the list of rows sits inside a JSON feed, <span class="mono">id</span> names the field
                            the feed uses to identify a row. The panel on the right lists what each catalogue is read on.
                        </p>
                        @error('params')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field">
                        <label for="schedule">Run</label>
                        <select class="select" id="schedule" name="schedule">
                            @foreach (\App\Modules\Harvest\Models\HarvestSource::SCHEDULES as $option)
                                <option value="{{ $option }}" @selected(old('schedule', $source->schedule) === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                        <p class="cell-sub">The scheduler runs due sources; a source that never ran is due at once.</p>
                    </div>

                    <div class="field">
                        <label for="on_change">When it changes something already published</label>
                        <select class="select" id="on_change" name="on_change">
                            <option value="approve" @selected(old('on_change', $source->on_change) === 'approve')>Ask again — send it back to the queue</option>
                            <option value="auto" @selected(old('on_change', $source->on_change) === 'auto')>Apply it without review (trusted feed)</option>
                            <option value="ignore" @selected(old('on_change', $source->on_change) === 'ignore')>Keep what is published</option>
                        </select>
                        <p class="cell-sub">New rows always need a decision; this only governs changes to rows you already approved.</p>
                        @error('on_change')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="field" style="grid-column:1 / -1;">
                        <label for="notes">Notes for whoever reads this next</label>
                        <textarea class="input" id="notes" name="notes" rows="3" maxlength="500"
                                  placeholder="Who publishes it, how often it updates, what to distrust.">{{ old('notes', $source->notes) }}</textarea>
                        @error('notes')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                        <input type="hidden" name="review_required" value="0">
                        <input type="checkbox" name="review_required" value="1" @checked(old('review_required', $source->review_required ?? true))>
                        An admin must approve before anything here is public
                    </label>

                    <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $source->enabled ?? true))>
                        Enabled
                    </label>
                </div>

                <div class="panel-body">
                    <button class="btn btn-primary" type="submit">{{ $source->exists ? 'Save the source' : 'Create the source' }}</button>
                    <a class="btn" href="{{ $source->exists ? route('admin.harvest.sources.show', $source) : route('admin.harvest.sources') }}">Cancel</a>
                    <p class="cell-sub" style="margin-top:10px;">
                        {{ ($source->review_required ?? true)
                            ? 'Unchecking approval lets this feed write the catalogue by itself. Only do it for a source you would trust with a phone number.'
                            : 'This source writes without review. Every write is still audited and says so in the queue.' }}
                    </p>
                </div>
            </form>
        </section>

        <div>
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">What each catalogue lists</h2>
                    <span class="cell-sub">The fields a proposal is read on — a feed that names nothing a catalogue needs queues nothing</span>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                            @foreach ($targets as $key)
                                <tr>
                                    <td style="width:170px;">{{ $labels[$key] ?? $key }}</td>
                                    <td class="mono cell-sub">{{ implode(', ', $targetFields[$key] ?? []) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Rules that do not move</h2>
                </div>
                <div class="panel-body">
                    <ul class="cell-sub" style="margin:0; padding-left:18px; line-height:1.7;">
                        <li>Requests only leave this box to a host named above or in <span class="mono">config/harvest.php</span>, over https, redirects re-checked hop by hop.</li>
                        <li>Scores, ratings, earnings and featured flags are Atutu's own — no feed can write them.</li>
                        <li>Video is copied only when its licence allows it, and only up to the size cap.</li>
                        <li>A re-run that found the same content queues nothing; the audit trail keeps the earlier decision.</li>
                    </ul>
                </div>
            </section>
        </div>
    </div>
@endsection
