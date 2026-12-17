<?php

namespace Tests\Feature;

use App\Modules\Accounting\Mail\DocumentMail;
use App\Modules\Accounting\Models\DocumentEvent;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The half of Books that leaves the desk: the wording a document is sent in,
 * the copy a customer can open, and the reminder that comes back on its own.
 *
 * None of it may touch the ledger — a send changes what was said, never what is
 * owed — so each test reads the event trail beside the untouched balance.
 */
class SuiteBooksTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_template_wraps_a_document_in_the_words_it_was_saved_with(): void
    {
        Mail::fake();

        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $template = $this->template([
            'name' => 'Friendly reminder',
            'kind' => 'invoice',
            'is_default' => true,
            'subject' => '{kind} {number} from {company}',
            'greeting' => 'Hello {contact_name},',
            'body' => "Attached is {kind} {number} for {total}.\nDue {due_date}.",
            'terms' => 'Pay within 7 days.',
            'footer' => 'Thank you from {company}.',
        ]);

        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com');

        $sent = $this->postJson($this->books('documents/'.$invoice['id'].'/send'), [
            'template_id' => $template,
        ])->assertOk();

        $event = $sent->json('data.event');

        $this->assertSame('sent', $event['kind']);
        $this->assertSame('email', $event['channel']);
        $this->assertSame('sent', $event['status']);
        $this->assertSame('shwe@example.com', $event['to']);
        $this->assertSame('Invoice INV-0001 from First Co', $event['subject']);
        $this->assertStringContainsString('Attached is Invoice', $event['body']);
        $this->assertStringNotContainsString('{', $event['body'], 'Every merge field should have been filled in.');

        // The mail that left carries the same subject and a PDF of the document.
        Mail::assertSent(DocumentMail::class, function (DocumentMail $mail) use ($event): bool {
            return $mail->subjectLine === $event['subject'] && str_starts_with($mail->pdfContents, '%PDF');
        });

        $this->assertNotNull($this->document($invoice['id'])['mailed_at']);

        // Sending is not paying: the balance is exactly what it was.
        $this->assertSame($invoice['balance'], $this->document($invoice['id'])['balance']);
    }

    public function test_one_template_is_the_default_for_a_kind(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $first = $this->template(['name' => 'Plain', 'kind' => 'invoice', 'is_default' => true]);
        $second = $this->template(['name' => 'Formal', 'kind' => 'invoice', 'is_default' => true]);

        $rows = collect($this->getJson($this->books('templates?kind=invoice'))->assertOk()->json('data'));

        $this->assertFalse((bool) $rows->firstWhere('id', $first)['is_default']);
        $this->assertTrue((bool) $rows->firstWhere('id', $second)['is_default']);

        // A document that never named a template is sent in the kind's default.
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com');

        $this->assertSame(
            'Formal',
            $this->getJson($this->books('documents/'.$invoice['id'].'/template'))->assertOk()->json('data.name'),
        );
    }

    public function test_the_rendered_paper_is_a_pdf_the_desk_can_open(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->template(['name' => 'Letterhead', 'kind' => 'any', 'is_default' => true, 'paper_size' => 'letter', 'footer' => 'Shwe Ling Trading, Yangon.']);
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com');

        $response = $this->get($this->books('documents/'.$invoice['id'].'/pdf?record=1'), [
            'Accept' => 'application/pdf',
        ]);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringEndsWith('%%EOF', trim($response->getContent()));
        $this->assertStringContainsString('invoice-', (string) $response->headers->get('Content-Disposition'));
        $this->assertGreaterThan(1000, strlen($response->getContent()), 'A one-page document should still be a real PDF.');

        $printed = DocumentEvent::query()->where('document_id', $invoice['id'])->where('kind', 'printed')->first();

        $this->assertNotNull($printed, 'Printing a document should be visible in its history.');
        $this->assertSame('print', $printed->channel);
    }

    public function test_a_send_to_nobody_is_recorded_as_a_failure_rather_than_a_success(): void
    {
        Mail::fake();

        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        // A contact with no email is a real thing in a book of contacts.
        $draft = $this->invoice('No Email Co');

        $response = $this->postJson($this->books('documents/'.$draft['id'].'/send'), [])
            ->assertStatus(502);
        $event = $response->json('error.details.event');

        $this->assertSame('failed', $event['status']);
        $this->assertSame('No email address to send to.', $event['error']);
        $this->assertNull($event['sent_at'], 'A message that never left has no sent time.');
        $this->assertSame('No email address to send to.', $response->json('error.message'));
        $this->assertSame('', (string) $event['to']);

        Mail::assertNothingSent();

        // The failure is evidence, not a rumour: it is on the document's trail.
        $this->assertContains('failed', array_column($this->getJson($this->books('documents/'.$draft['id'].'/events'))->assertOk()->json('data'), 'status'));
    }

    public function test_a_reminder_keeps_its_own_rhythm_and_stops_when_told_to(): void
    {
        Mail::fake();

        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        config()->set('atutu.suite.documents.reminders_enabled', true);

        $this->template([
            'name' => 'Chase',
            'kind' => 'invoice',
            'is_default' => true,
            'reminder_subject' => 'Still open: {number}',
            'reminder_body' => '{number} is unpaid: {balance}.',
            'remind_before' => 0,
            'remind_every' => 7,
            'reminders_max' => 2,
        ]);

        // Due yesterday: the first chase is available immediately.
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com', ['due_date' => now()->subDay()->toDateString()]);
        $id = (int) $invoice['id'];

        $this->artisan('books:send-reminders')->assertSuccessful();

        $row = $this->document($id);

        $this->assertSame(1, $row['reminder_count']);
        $this->assertNotNull($row['reminded_at']);

        // A second run the same day must not chase twice.
        $this->artisan('books:send-reminders')->assertSuccessful();
        $this->assertSame(1, $this->document($id)['reminder_count']);

        // A week on, the last allowed reminder goes out — and then nothing more.
        $this->travel(8)->days();
        $this->artisan('books:send-reminders')->assertSuccessful();
        $this->assertSame(2, $this->document($id)['reminder_count']);

        $this->travel(8)->days();
        $this->artisan('books:send-reminders')->assertSuccessful();
        $this->assertSame(2, $this->document($id)['reminder_count'], 'reminders_max is a ceiling, not a suggestion.');

        $chases = DocumentEvent::query()->where('document_id', $id)->where('kind', 'reminded')->get();

        $this->assertCount(2, $chases);
        $this->assertSame('Still open: INV-0001', $chases->first()->subject);

        // And a paid document is never chased again.
        $paid = $this->invoice('Golden Valley', 'paid@example.com', ['due_date' => now()->subDay()->toDateString()]);
        $this->postJson($this->books('payments'), [
            'kind' => 'receipt',
            'party_id' => $paid['party']['id'],
            'amount' => $paid['balance'],
            'method' => 'cash',
            'paid_on' => now()->toDateString(),
            'allocations' => [['document_id' => $paid['id'], 'amount' => $paid['balance']]],
        ])->assertCreated();

        $this->travel(30)->days();
        $before = DocumentEvent::query()->where('document_id', $paid['id'])->count();
        $this->artisan('books:send-reminders')->assertSuccessful();

        $this->assertSame($before, DocumentEvent::query()->where('document_id', $paid['id'])->count());
        $this->assertSame(0, $this->document($paid['id'])['reminder_count']);
    }

    public function test_reminders_stay_silent_until_they_are_switched_on(): void
    {
        Mail::fake();

        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        config()->set('atutu.suite.documents.reminders_enabled', false);

        $this->template(['name' => 'Chase', 'kind' => 'invoice', 'is_default' => true, 'reminders_max' => 3]);
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com', ['due_date' => now()->subDay()->toDateString()]);

        $this->artisan('books:send-reminders')->assertSuccessful();

        $this->assertSame(0, $this->document($invoice['id'])['reminder_count']);
        Mail::assertNothingSent();
    }

    public function test_previewing_a_template_shows_what_the_customer_would_read(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $template = $this->template([
            'name' => 'Preview me',
            'kind' => 'invoice',
            'body' => 'Kind {kind} for {company}: {total}, due {due_date}.',
        ]);
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com', ['due_date' => '2026-12-01']);

        $preview = $this->postJson($this->books('templates/'.$template.'/preview'), ['document_id' => $invoice['id']])
            ->assertOk()
            ->json('data');

        $this->assertSame('Kind Invoice for First Co: Ks 5,000, due 2026-12-01.', $preview['body']);
        $this->assertSame('', $preview['terms']);
    }

    public function test_archiving_a_template_leaves_the_documents_it_spoke_for_alone(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $template = $this->template(['name' => 'Old wording', 'kind' => 'invoice', 'is_default' => true]);
        $invoice = $this->invoice('Shwe Ling', 'shwe@example.com');

        $this->assertNotNull($this->getJson($this->books('documents/'.$invoice['id'].'/template'))->assertOk()->json('data'));

        $this->deleteJson($this->books('templates/'.$template))->assertOk();

        $this->assertFalse((bool) DocumentTemplate::query()->find($template)->is_active);

        // An archived template is no longer offered to the send path, and a
        // document sent without one is still a document.
        $this->assertNull($this->getJson($this->books('documents/'.$invoice['id'].'/template'))->assertOk()->json('data'));
    }

    /**
     * The desk half of the slice, checked as wiring rather than as pixels: every
     * screen the Books desk can open has to be both named by a control and built
     * by the shell, and every address those screens call has to be an endpoint
     * the api actually answers. A screen that opens nothing is the failure mode
     * no amount of passing server tests would catch.
     */
    public function test_the_desk_offers_the_sending_screens_and_they_reach_the_api(): void
    {
        $client = (string) file_get_contents(public_path('web/app.js'));

        preg_match('/const MINI_SKELETON_VIEWS = new Set\(\[(.*?)\]\);/s', $client, $skeletons);
        $this->assertNotEmpty($skeletons[1] ?? '', 'The shell no longer keeps the views that load with a skeleton.');

        preg_match_all("/case '(suite-[a-z-]+)':/", $client, $built);
        preg_match_all("/name: '(suite-[a-z-]+)'/", $client, $offered);

        $this->assertNotEmpty($offered[1], 'The Books desk no longer names the screens it opens.');

        foreach (array_unique($offered[1]) as $name) {
            $this->assertContains($name, $built[1], "The desk opens {$name}, but nothing builds it.");
        }

        // A screen that waits on the server without a skeleton says nothing while
        // it thinks, so the new ones are expected to load the way their neighbours do.
        foreach (['suite-document-send', 'suite-document-event', 'suite-template-form'] as $name) {
            $this->assertMatchesRegularExpression("/'{$name}'/", $skeletons[1], "{$name} loads with no skeleton.");
        }

        $answering = collect(Route::getRoutes()->getRoutes())
            ->flatMap(static function ($route): array {
                $uri = ltrim($route->uri(), '/');

                return collect($route->methods())
                    ->reject(static fn (string $method): bool => $method === 'HEAD')
                    ->map(static fn (string $method): string => "{$method} {$uri}")
                    ->all();
            })
            ->all();

        foreach ([
            'POST api/v1/suite/accounting/documents/{document}/send',
            'POST api/v1/suite/accounting/documents/{document}/remind',
            'GET api/v1/suite/accounting/documents/{document}/pdf',
            'GET api/v1/suite/accounting/documents/{document}/events',
            'GET api/v1/suite/accounting/documents/{document}/template',
            'GET api/v1/suite/accounting/templates',
            'POST api/v1/suite/accounting/templates',
            'PATCH api/v1/suite/accounting/templates/{template}',
            'DELETE api/v1/suite/accounting/templates/{template}',
        ] as $endpoint) {
            $this->assertContains($endpoint, $answering, "The desk calls {$endpoint}, but the api does not answer it.");
        }

        // The calls the desk makes, said in the desk's own words, so a renamed
        // path is caught here rather than as an empty screen in front of someone.
        foreach ([
            "value: 'templates'",
            "'New template'",
            "/suite/accounting/templates/\${template.id}`, { method: 'DELETE' }",
            "/suite/accounting/documents/\${doc.id}/\${remind ? 'remind' : 'send'}`",
            '/suite/accounting/documents/${doc.id}/pdf',
            "'suite-document-send'",
            "'suite-document-event'",
            "'suite-template-form'",
        ] as $needle) {
            $this->assertStringContainsString($needle, $client, "The Books desk no longer contains: {$needle}");
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function template(array $attributes): int
    {
        return (int) $this->postJson($this->books('templates'), $attributes)
            ->assertCreated()
            ->json('data.template.id');
    }

    /**
     * A issued invoice of 5,000, ready to be sent.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function invoice(string $party, ?string $email = null, array $extra = []): array
    {
        $id = $this->customer($party, ['email' => $email]);

        return $this->postJson($this->books('documents'), array_merge([
            'kind' => 'invoice',
            'party_id' => $id,
            'issue' => true,
            'due_date' => now()->addDays(14)->toDateString(),
            'items' => [['description' => 'Teak table', 'quantity' => 1, 'unit_price' => 5000]],
        ], $extra))->assertCreated()->json('data.document');
    }

    /**
     * @return array<string, mixed>
     */
    private function document(int $id): array
    {
        return $this->getJson($this->books('documents/'.$id))->assertOk()->json('data.document');
    }

    private function customer(string $name, array $extra = []): int
    {
        return (int) $this->postJson($this->books('parties'), array_merge([
            'kind' => 'customer',
            'name' => $name,
        ], $extra))->assertCreated()->json('data.party.id');
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'templates-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'first-co-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }
}
