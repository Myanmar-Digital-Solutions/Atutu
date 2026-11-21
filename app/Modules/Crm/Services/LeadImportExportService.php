<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Support\LeadFilter;
use App\Modules\Integrations\Models\ExportJob;
use App\Modules\Integrations\Models\ImportJob;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Uploads\UploadValidator;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Leads arriving from a spreadsheet, and leaving as one.
 *
 * A trade show ends with a sheet of names, and a sales manager wants theirs back
 * in a sheet. Both live here because both are where a CRM most often injures its
 * own data: an import that half-applies leaves a list nobody trusts, and an export
 * that quietly differs from the screen is a report of a business that does not
 * exist.
 *
 * So an import is a job with a row-level report — every row is saved through the
 * same LeadService a person at a keyboard uses, so it faces the same validations,
 * takes its number from the same counter and leaves the same history — and an
 * export is built from LeadFilter, the code the list page itself runs, so the file
 * and the screen cannot disagree.
 */
class LeadImportExportService
{
    public const MAX_ROWS = 5000;

    public const MAX_ERROR_ROWS = 200;

    public const MAX_KB = 10_240;

    /**
     * The columns a sheet may carry. Anything else in the file is ignored, because
     * every export from every tool on earth has one extra column nobody asked for.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'name',
        'first_name',
        'last_name',
        'company',
        'email',
        'phone',
        'mobile',
        'website',
        'source',
        'status',
        'industry',
        'country',
        'state',
        'city',
        'address',
        'rating',
        'employees',
        'annual_revenue',
        'value',
        'notes',
        'owner',
    ];

    /**
     * What an export writes, in this order: the lead's own number first, so a file
     * can be matched back to the record it came from.
     *
     * @var list<string>
     */
    public const EXPORT_COLUMNS = [
        'number',
        'name',
        'first_name',
        'last_name',
        'company',
        'email',
        'phone',
        'mobile',
        'website',
        'source',
        'status',
        'industry',
        'country',
        'state',
        'city',
        'address',
        'rating',
        'score',
        'employees',
        'annual_revenue',
        'value',
        'currency',
        'notes',
        'owner',
        'created_at',
    ];

    public function __construct(
        private readonly LeadService $leads,
        private readonly LeadConfigService $config,
        private readonly LeadDuplicateService $duplicates,
        private readonly UploadValidator $uploads,
        private readonly AttachmentService $files,
    ) {}

    /**
     * Read a CSV of leads in and report what happened to each row.
     *
     * With `updateExisting`, a row that matches a lead already on the list — by
     * the same finder the screen warns with — refreshes it instead of being
     * refused. Without it, a match is reported and left alone, because an import
     * must not move a lead somebody else is working.
     *
     * @return array{job: ImportJob, created: int, updated: int, failed: int, errors: list<array<string, mixed>>}
     */
    public function import(
        SuiteWorkspace $workspace,
        UploadedFile $file,
        SuiteMember $actor,
        bool $updateExisting = false,
    ): array {
        $this->uploads->validate($file, 'document', self::MAX_KB);

        // Read the sheet before a job row exists: a file with no header or no rows
        // in it is refused outright, and must not leave a run sitting in
        // 'processing' forever with nothing ever coming for it.
        $rows = $this->rows($file);

        $disk = $this->files->disk();
        $job = ImportJob::query()->create([
            'app' => 'crm',
            'subject_type' => 'lead',
            'file_disk' => $disk,
            'file_path' => $file->store('crm/leads/imports/'.$workspace->id, $disk),
            'status' => ImportJob::STATUS_PROCESSING,
            'started_by_member_id' => $actor->id,
            'started_at' => now(),
        ]);

        $created = 0;
        $updated = 0;
        $errors = [];

        foreach ($rows as $number => $row) {
            try {
                $attributes = $this->attributes($workspace, $row);
                $match = $updateExisting
                    ? $this->duplicates->candidates($workspace, $attributes)->first()
                    : null;

                $this->leads->save($workspace, $attributes, $match, $actor, $match !== null);

                $match === null ? $created++ : $updated++;
            } catch (ValidationException $exception) {
                $errors[] = [
                    'row' => $number,
                    'name' => $row['name'] ?? $row['first_name'] ?? null,
                    'reason' => collect($exception->errors())->flatten()->first() ?? 'That row was refused.',
                ];
            } catch (\Throwable $exception) {
                report($exception);

                $errors[] = ['row' => $number, 'name' => $row['name'] ?? null, 'reason' => 'That row could not be saved.'];
            }
        }

        $job->forceFill([
            'status' => $created + $updated === 0 && $errors !== []
                ? ImportJob::STATUS_FAILED
                : ImportJob::STATUS_COMPLETED,
            'total_rows' => count($rows),
            'processed_rows' => $created + $updated,
            'failed_rows' => count($errors),
            'error_report' => array_slice($errors, 0, self::MAX_ERROR_ROWS),
            'finished_at' => now(),
        ])->save();

        return ['job' => $job, 'created' => $created, 'updated' => $updated, 'failed' => count($errors), 'errors' => $errors];
    }

    /**
     * The list as the screen showed it, in commas.
     *
     * @param  array<string, mixed>  $filters
     * @return array{job: ExportJob, csv: string, rows: int}
     */
    public function export(SuiteWorkspace $workspace, array $filters, SuiteMember $actor): array
    {
        $query = LeadFilter::apply(Lead::query(), $workspace, $filters, $this->config);
        $handle = fopen('php://temp', 'w+b');

        fputcsv($handle, self::EXPORT_COLUMNS);

        $count = 0;

        // Read in the order the list showed them, with the owner in the same
        // query: the file is spooled whole into memory below anyway, so batching
        // by id would only cost the sort the person is looking at.
        foreach ($query->with(['owner.user'])->get() as $lead) {
            fputcsv($handle, $this->line($lead));
            $count++;
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        $disk = $this->files->disk();
        $path = 'crm/leads/exports/'.$workspace->id.'/'.date('Ymd-His').'-leads.csv';

        Storage::disk($disk)->put($path, $csv);

        $job = ExportJob::query()->create([
            'app' => 'crm',
            'subject_type' => 'lead',
            'format' => 'csv',
            'filters' => $filters,
            'status' => ExportJob::STATUS_COMPLETED,
            'row_count' => $count,
            'file_disk' => $disk,
            'file_path' => $path,
            'expires_at' => now()->addDays(7),
            'requested_by_member_id' => $actor->id,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        return ['job' => $job, 'csv' => $csv, 'rows' => $count];
    }

    /**
     * A sheet to type into: the headers, with one row showing how each is read.
     */
    public function template(SuiteWorkspace $workspace): string
    {
        $handle = fopen('php://temp', 'w+b');

        fputcsv($handle, self::COLUMNS);
        fputcsv($handle, [
            'Thida Aung',
            'Thida',
            'Aung',
            'Golden Hill Jewellery',
            'thida@goldenhill.example',
            '09 77 555 1234',
            '',
            'https://goldenhill.example',
            $this->config->label($workspace, LeadConfigService::SOURCE, 'exhibition'),
            $this->config->label($workspace, LeadConfigService::STATUS, Lead::STATUS_NEW),
            'Jewellery',
            'Myanmar',
            'Yangon',
            'Yangon',
            'No. 12, Bogyoke Road',
            '3',
            '25',
            '40000000',
            '1500000',
            'Met at the gem fair; wants a quote for silver bangles.',
            '',
        ]);

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * The header row an import expects, for a screen that shows it rather than
     * making somebody guess.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return self::COLUMNS;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function rows(UploadedFile $file): array
    {
        // SplFileObject rather than a raw resource: PHP 8 rejects a stream object
        // where fgetcsv() wants a resource, and the object reads rows itself.
        $handle = $file->openFile();
        $header = $handle->fgetcsv();

        if (! is_array($header) || $header === [null]) {
            throw ValidationException::withMessages([
                'file' => ['That file has no header row to read the columns from.'],
            ]);
        }

        $keys = array_map(static fn (?string $name): string => self::column((string) $name), $header);
        $rows = [];

        while (is_array($values = $handle->fgetcsv())) {
            if (trim(implode('', array_map(static fn ($value): string => (string) $value, $values))) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages([
                    'file' => ['One import takes up to '.number_format(self::MAX_ROWS).' leads.'],
                ]);
            }

            $row = [];

            foreach ($keys as $index => $key) {
                if ($key !== '' && isset($values[$index]) && trim((string) $values[$index]) !== '') {
                    $row[$key] = trim((string) $values[$index]);
                }
            }

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['That file has no leads in it.']]);
        }

        $numbered = [];

        foreach ($rows as $index => $row) {
            // +2: a header row sits above row 1, and people count from 1.
            $numbered[$index + 2] = $row;
        }

        return $numbered;
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function attributes(SuiteWorkspace $workspace, array $row): array
    {
        $attributes = array_intersect_key($row, array_flip(self::COLUMNS));

        foreach (['rating', 'employees', 'annual_revenue', 'value'] as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field] = self::number($attributes[$field]);
            }
        }

        // A sheet spells its channels in words, not keys: "Trade Show" is exhibition.
        foreach (['source' => LeadConfigService::SOURCE, 'status' => LeadConfigService::STATUS] as $field => $list) {
            if (isset($attributes[$field])) {
                $attributes[$field] = $this->key($workspace, $list, $attributes[$field], $field);
            }
        }

        if (isset($attributes['owner'])) {
            $attributes['owner_member_id'] = $this->member($workspace, $attributes['owner']);
            unset($attributes['owner']);
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function line(Lead $lead): array
    {
        return [
            (string) $lead->number,
            (string) $lead->name,
            (string) $lead->first_name,
            (string) $lead->last_name,
            (string) $lead->company,
            (string) $lead->email,
            (string) $lead->phone,
            (string) $lead->mobile,
            (string) $lead->website,
            (string) $lead->source,
            (string) $lead->status,
            (string) $lead->industry,
            (string) $lead->country,
            (string) $lead->state,
            (string) $lead->city,
            (string) $lead->address,
            (string) $lead->rating,
            (string) $lead->score,
            (string) $lead->employees,
            (string) $lead->annual_revenue,
            (string) $lead->value,
            (string) $lead->currency,
            (string) $lead->notes,
            (string) $lead->owner?->user?->name,
            (string) $lead->created_at,
        ];
    }

    private function key(SuiteWorkspace $workspace, string $list, string $value, string $field): string
    {
        $wanted = self::column($value);
        $rows = $this->config->catalogue($workspace, $list);

        foreach ($rows as $row) {
            if (self::column((string) $row->key) === $wanted || self::column((string) $row->label) === $wanted) {
                return (string) $row->key;
            }
        }

        throw ValidationException::withMessages([
            $field => [sprintf('This workspace has no %s called “%s”.', $list, $value)],
        ]);
    }

    /**
     * A person's name is one of the columns this platform keeps encrypted, so the
     * sheet is matched on the blind index beside it: casing and spacing may differ,
     * but the whole name has to be there. Half a name is refused rather than
     * guessed at, because handing a customer to the wrong seat is worse than a row
     * that says nobody answered to it.
     */
    private function member(SuiteWorkspace $workspace, string $name): int
    {
        $index = BlindIndex::name($name);

        $member = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('user', static fn ($query) => $index === null
                ? $query->whereRaw('0 = 1')
                : $query->where('name_index', $index))
            ->first();

        if ($member === null) {
            throw ValidationException::withMessages([
                'owner' => [sprintf('Nobody called %s holds a seat here.', trim($name))],
            ]);
        }

        return (int) $member->id;
    }

    /**
     * 1,500.00 and 1 500 are the same number to the person who typed them.
     */
    private static function number(string $value): string
    {
        $clean = preg_replace('/[^\d.\-]/', '', str_replace([' ', "\xc2\xa0"], '', $value)) ?? '0';

        return $clean === '' || $clean === '-' || $clean === '.' ? '0' : $clean;
    }

    /**
     * A header cell, in the shape a column name takes. Strips a UTF-8 BOM so a
     * sheet saved from Excel on Windows reads the same as one from anywhere else.
     */
    private static function column(string $name): string
    {
        $name = preg_replace('/^\x{FEFF}/u', '', trim($name)) ?? '';

        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name) ?? '');
    }
}
