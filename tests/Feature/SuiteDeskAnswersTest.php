<?php

namespace Tests\Feature;

use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The answers a desk keeps, and the verdict on whether they worked.
 *
 * Two halves of one idea: a team that writes the same paragraph twice should write
 * it once and have the ticket's own details filled in as it is sent, and a ticket
 * that ends with no word from the customer has proved only that the desk moved on.
 * So this file checks that a saved answer renders on the ticket it is sent from,
 * that it stays inside the workspace that wrote it, and that a mark arrives from the
 * customer rather than being inferred from a status.
 */
class SuiteDeskAnswersTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_answer_written_once_fills_itself_in_on_every_ticket(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $saved = $this->postJson($this->desk('canned-responses'), [
            'title' => 'The refund is on its way',
            'code' => 'refund',
            'body' => "Dear {{customer}},\n\n{{business}} has refunded the {{ticket}} for \"{{subject}}\". — {{agent}}",
        ])->assertCreated()->json('data.response');

        $this->assertSame('reply', $saved['kind']);
        $this->assertSame('REFUND', $saved['code']);
        $this->assertSame(0, $saved['uses']);
        $this->assertSame('Teak Town', $saved['created_by']['name']);

        // A template is stored as written, so fixing the wording fixes every future
        // reply rather than two hundred sentences already sent.
        $this->assertStringContainsString('{{customer}}', $saved['body']);

        $first = $this->postJson($this->desk('tickets'), [
            'subject' => 'Double charge on the parcel fee',
            'party_id' => $this->party('Teak House'),
        ])->assertCreated()->json('data.ticket');

        $thread = $this->postJson($this->desk('tickets/'.$first['id'].'/threads'), [
            'canned_response_id' => $saved['id'],
        ])->assertCreated()->json('data.thread');

        $this->assertSame("Dear Teak House,\n\nTeak Town has refunded the {$first['number']} for \"Double charge on the parcel fee\". — Teak Town", $thread['body']);
        $this->assertSame('reply', $thread['kind']);

        // What an agent typed before the shortcut stays: the answer is inserted, not
        // a substitution that throws away the sentence already begun.
        $both = $this->postJson($this->desk('tickets/'.$first['id'].'/threads'), [
            'body' => 'One more thing —',
            'canned_response_id' => $saved['id'],
        ])->assertCreated()->json('data.thread');

        $this->assertStringStartsWith("One more thing —\n\nDear Teak House,", $both['body']);

        $used = $this->getJson($this->desk('canned-responses'))->assertOk();

        $this->assertSame(1, $used->json('meta.total'));
        $this->assertSame(2, $used->json('data.0.uses'));
        $this->assertSame(['customer', 'agent', 'business', 'ticket', 'subject'], $used->json('meta.tokens'));

        // A note template is a note: the kind travels with the answer.
        $internal = $this->postJson($this->desk('canned-responses'), [
            'title' => 'Ask the warehouse',
            'kind' => 'note',
            'body' => 'Warehouse says the carton for {{ticket}} was scanned twice.',
        ])->assertCreated()->json('data.response');

        $this->postJson($this->desk('tickets/'.$first['id'].'/threads'), [
            'canned_response_id' => $internal['id'],
        ])->assertCreated()->assertJsonPath('data.thread.kind', 'note');

        $this->assertSame(
            ['The refund is on its way'],
            collect($this->getJson($this->desk('canned-responses?kind=reply'))->assertOk()->json('data'))
                ->pluck('title')
                ->all(),
        );

        // Found by title, by shortcut or by the words inside it.
        $this->assertSame(1, $this->getJson($this->desk('canned-responses?q=refund'))->assertOk()->json('meta.total'));
        $this->assertSame(1, $this->getJson($this->desk('canned-responses?q=warehouse'))->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->getJson($this->desk('canned-responses?q=nothing like this'))->assertOk()->json('meta.total'));
    }

    public function test_an_answer_cannot_be_written_half(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->postJson($this->desk('canned-responses'), ['body' => 'Words with no name.'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.title.0', 'The title field is required.');

        $this->postJson($this->desk('canned-responses'), ['title' => 'A title with no answer'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.body.0', 'The body field is required.');

        $this->postJson($this->desk('canned-responses'), ['title' => 'x', 'body' => 'Words.'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['title']]]);

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'A shortcut with spaces',
            'code' => 'not a code',
            'body' => 'Words.',
        ])->assertStatus(422)->assertJsonPath(
            'error.details.code.0',
            'A shortcut is up to 24 letters, digits, dashes or underscores, starting with a letter or digit.',
        );

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'Neither a reply nor a note',
            'kind' => 'whisper',
            'body' => 'Words.',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['kind']]]);

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'Too long to be one answer',
            'body' => str_repeat('a', 10001),
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['body']]]);

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'The refund is on its way',
            'code' => 'REFUND',
            'body' => 'Words.',
        ])->assertCreated();

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'The same shortcut twice',
            'code' => 'refund',
            'body' => 'Words.',
        ])->assertStatus(422)->assertJsonPath('error.details.code.0', 'Another saved answer is already called REFUND.');

        // An answer is only worth keeping if it says something.
        $id = (int) $this->getJson($this->desk('canned-responses?q=refund'))->assertOk()->json('data.0.id');

        $this->patchJson($this->desk('canned-responses/'.$id), ['body' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.details.body.0', 'Write the answer, up to 10000 characters.');

        // Silence about a field keeps the answer on file; an explicit null is the
        // agent taking the shortcut away.
        $this->patchJson($this->desk('canned-responses/'.$id), ['title' => 'Refunded, at last'])
            ->assertOk()
            ->assertJsonPath('data.response.code', 'REFUND');

        $this->patchJson($this->desk('canned-responses/'.$id), ['code' => null])
            ->assertOk()
            ->assertJsonPath('data.response.code', null);
    }

    public function test_a_saved_answer_is_its_owners_to_take_away(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $mine = $this->postJson($this->desk('canned-responses'), [
            'title' => 'Written by the owner',
            'body' => 'Dear {{customer}}, one line only.',
        ])->assertCreated()->json('data.response');

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT, 'Mi Mi');

        Sanctum::actingAs($agent->user);

        // Another seat's wording may be corrected by the desk, not by a peer.
        $this->patchJson($this->desk('canned-responses/'.$mine['id']), ['title' => 'Rewritten by an agent'])
            ->assertForbidden();
        $this->deleteJson($this->desk('canned-responses/'.$mine['id']))->assertForbidden();

        // But anyone who answers tickets may add to the library, and their own
        // answers are theirs to fix.
        $theirs = $this->postJson($this->desk('canned-responses'), [
            'title' => 'Written by an agent',
            'body' => 'Dear {{customer}}, from Mi Mi.',
        ])->assertCreated()->json('data.response');

        $this->assertSame($agent->user->name, $theirs['created_by']['name']);

        $this->patchJson($this->desk('canned-responses/'.$theirs['id']), ['title' => 'Fixed by its author'])
            ->assertOk()
            ->assertJsonPath('data.response.title', 'Fixed by its author');

        // A viewer reads the desk but does not write to it.
        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->desk('canned-responses'))->assertOk();
        $this->postJson($this->desk('canned-responses'), ['title' => 'A viewer', 'body' => 'Words.'])->assertForbidden();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_MANAGER)->user);

        $this->deleteJson($this->desk('canned-responses/'.$mine['id']))->assertOk();

        // An answer is only ever a reply on a ticket of the same workspace, and a
        // guess at another shop's id says nothing about whether it exists.
        [$neighbour] = $this->workspace();

        Sanctum::actingAs($neighbour->owner);

        $this->patchJson($this->desk('canned-responses/'.$theirs['id']), ['title' => 'Someone else’s wording'])
            ->assertNotFound();

        $foreignTicket = $this->postJson($this->desk('tickets'), [
            'subject' => 'A ticket in the shop next door',
            'party_id' => $this->party('Neighbour Cartons'),
        ])->assertCreated()->json('data.ticket');

        $this->postJson($this->desk('tickets/'.$foreignTicket['id'].'/threads'), [
            'canned_response_id' => $theirs['id'],
        ])->assertStatus(422)->assertJsonPath(
            'error.details.canned_response_id.0',
            'No saved answer with that id in this workspace.',
        );

        // And the workspace that owns the answer cannot spend it on a stranger's
        // ticket either.
        Sanctum::actingAs($agent->user);

        $this->postJson($this->desk('tickets/'.$foreignTicket['id'].'/threads'), [
            'canned_response_id' => $theirs['id'],
        ])->assertNotFound();
    }

    public function test_the_customer_grades_the_answer_they_got(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->postJson($this->desk('tickets'), [
            'subject' => 'Two chairs arrived broken',
            'party_id' => $this->party('Thida Aung', 'thida.aung@example.com'),
            'channel' => Ticket::CHANNEL_PORTAL,
        ])->assertCreated();

        // Nothing has been answered, so there is nothing to grade yet.
        $live = Ticket::query()->firstOrFail();

        $this->postJson($this->desk('tickets/'.$live->id.'/satisfaction'), ['rating' => 5])
            ->assertStatus(422)
            ->assertJsonPath('error.details.ticket.0', 'A ticket is judged once it has been answered.');

        Sanctum::actingAs($owner);

        $this->postJson($this->desk('tickets/'.$live->id.'/resolve'), [
            'resolution' => 'Two new chairs sent by the morning van.',
        ])->assertOk();

        $this->assertNull(
            $this->getJson($this->desk('tickets/'.$live->id))->assertOk()->json('data.ticket.satisfaction'),
        );

        $rated = $this->postJson($this->desk('tickets/'.$live->id.'/satisfaction'), [
            'rating' => 4,
            'comment' => 'Fast, and the van came the next day.',
        ])->assertOk()->json('data.ticket');

        $this->assertSame(4, $rated['satisfaction']['rating']);
        $this->assertSame('Fast, and the van came the next day.', $rated['satisfaction']['comment']);
        $this->assertNotNull($rated['satisfaction']['given_at']);

        $this->postJson($this->desk('tickets/'.$live->id.'/satisfaction'), ['rating' => 6])
            ->assertStatus(422);
        $this->postJson($this->desk('tickets/'.$live->id.'/satisfaction'), ['rating' => 0])
            ->assertStatus(422);
        $this->postJson($this->desk('tickets/'.$live->id.'/satisfaction'), [
            'rating' => 3,
            'comment' => str_repeat('a', 501),
        ])->assertStatus(422);

        $home = $this->getJson($this->desk())->assertOk()->json('data.overview.satisfaction');

        $this->assertSame(1, $home['settled']);
        $this->assertSame(1, $home['rated']);
        $this->assertSame(4.0, (float) $home['average']);
        $this->assertSame(100.0, (float) $home['response_rate']);
        $this->assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 1, 5 => 0], $home['by_rating']);
    }

    public function test_a_public_form_takes_a_verdict_only_from_the_writer(): void
    {
        [$workspace, $owner] = $this->workspace();

        $this->open($workspace, 'desk', ['public_intake' => true]);

        $filed = $this->postJson($this->portal($workspace, 'desk/tickets'), [
            'name' => 'Thida Aung',
            'email' => 'thida.aung@example.com',
            'subject' => 'The parcel arrived without its screws',
            'body' => 'The chair is standing on its own two legs and a box of nothing.',
        ])->assertCreated()->json('data');

        $reference = $filed['reference'];

        $this->postJson($this->portal($workspace, 'desk/tickets/'.$reference.'/satisfaction'), [
            'email' => 'thida.aung@example.com',
            'rating' => 5,
        ])->assertStatus(422);

        Sanctum::actingAs($owner);

        $ticket = Ticket::query()->firstOrFail();

        $this->postJson($this->desk('tickets/'.$ticket->id.'/resolve'), [
            'resolution' => 'Screws went out with the evening van.',
        ])->assertOk();

        Sanctum::actingAs($owner);

        $this->postJson($this->desk('tickets/'.$ticket->id.'/close'))->assertOk();

        // The door is open, but a reference alone is not a credential.
        $this->postJson($this->portal($workspace, 'desk/tickets/'.$reference.'/satisfaction'), [
            'email' => 'nobody@example.com',
            'rating' => 1,
        ])->assertNotFound();

        $this->postJson($this->portal($workspace, 'desk/tickets/TCK-000000/satisfaction'), [
            'email' => 'thida.aung@example.com',
            'rating' => 1,
        ])->assertNotFound();

        $this->postJson($this->portal($workspace, 'desk/tickets/'.$reference.'/satisfaction'), [
            'email' => 'Thida.Aung@example.com',
            'rating' => 2,
            'comment' => 'It still took a week.',
        ])->assertOk()->assertJsonPath('data.rating', 2);

        $this->assertStringContainsString(
            'It still took a week.',
            (string) $this->getJson($this->desk('tickets/'.$ticket->id))->assertOk()->json('data.ticket.satisfaction.comment'),
        );

        // One ticket is one opinion, however often the customer taps the stars.
        $this->postJson($this->portal($workspace, 'desk/tickets/'.$reference.'/satisfaction'), [
            'email' => 'thida.aung@example.com',
            'rating' => 5,
        ])->assertOk();

        $home = $this->getJson($this->desk())->assertOk()->json('data.overview.satisfaction');

        $this->assertSame(1, $home['rated']);
        $this->assertSame(5.0, (float) $home['average']);

        // A closed door answers the way a workspace that never existed does.
        $this->open($workspace, 'desk', ['public_intake' => false]);

        $this->postJson($this->portal($workspace, 'desk/tickets/'.$reference.'/satisfaction'), [
            'email' => 'thida.aung@example.com',
            'rating' => 5,
        ])->assertNotFound();
    }

    public function test_a_reopened_ticket_withdraws_the_verdict_it_was_given(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'The weighing scale reads short',
            'party_id' => $this->party('Golden Valley'),
        ])->assertCreated()->json('data.ticket');

        $this->postJson($this->desk('tickets/'.$ticket['id'].'/resolve'), [
            'resolution' => 'Recalibrated and tested with a known kilo.',
        ])->assertOk();

        $this->postJson($this->desk('tickets/'.$ticket['id'].'/satisfaction'), [
            'rating' => 5,
        ])->assertOk();

        $this->assertSame(1, $this->getJson($this->desk())->assertOk()->json('data.overview.satisfaction.rated'));

        // The fix did not hold, so the praise goes with it: the desk is being judged
        // on the answer it owes next, not the one it already failed.
        $this->postJson($this->desk('tickets/'.$ticket['id'].'/reopen'))->assertOk();

        $quiet = $this->getJson($this->desk())->assertOk()->json('data.overview.satisfaction');

        $this->assertSame(0, $quiet['rated']);
        $this->assertSame(0, $quiet['settled']);
        $this->assertNull($quiet['average']);
        $this->assertNull($quiet['response_rate']);

        // And the ticket still carries what was said, for whoever reads it next.
        $again = $this->getJson($this->desk('tickets/'.$ticket['id']))->assertOk()->json('data.ticket');

        $this->assertSame(5, $again['satisfaction']['rating']);
    }

    public function test_nothing_here_reads_across_into_another_business(): void
    {
        [$workspace, $owner] = $this->workspace();
        [, $other] = $this->workspace();

        Sanctum::actingAs($owner);

        $saved = $this->postJson($this->desk('canned-responses'), [
            'title' => 'Only ours',
            'body' => 'Dear {{customer}}.',
        ])->assertCreated()->json('data.response');

        $this->assertSame(1, $this->getJson($this->desk('canned-responses'))->assertOk()->json('meta.total'));

        Sanctum::actingAs($other);

        $this->assertSame(0, $this->getJson($this->desk('canned-responses'))->assertOk()->json('meta.total'));
        // No GET on a single answer is offered; the way to touch it is to write,
        // and a write outside the workspace must not find the row at all.
        $this->patchJson($this->desk('canned-responses/'.$saved['id']), ['title' => 'Taken over'])
            ->assertNotFound();

        $this->postJson($this->desk('canned-responses'), [
            'title' => 'The same words next door',
            'code' => 'ONLY-OURS',
            'body' => 'Dear {{customer}}.',
        ])->assertCreated();

        $this->assertSame(1, $this->getJson($this->desk('canned-responses'))->assertOk()->json('meta.total'));
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'name' => 'Teak Town',
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'answers-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Teak Town',
            'slug' => 'teak-town-'.uniqid(),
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

    private function seat(SuiteWorkspace $workspace, string $role, ?string $name = null): SuiteMember
    {
        $user = User::factory()->create([
            'name' => $name ?? 'Seat '.random_int(1000, 9999),
            'phone' => '0978'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function desk(string $path = ''): string
    {
        return '/api/v1/suite/desk'.($path === '' ? '' : '/'.$path);
    }

    private function suite(string $path = ''): string
    {
        return '/api/v1/suite'.($path === '' ? '' : '/'.$path);
    }

    private function portal(SuiteWorkspace $workspace, string $path = ''): string
    {
        return '/api/v1/suite/portal/'.$workspace->slug.($path === '' ? '' : '/'.$path);
    }

    private function open(SuiteWorkspace $workspace, string $app, array $settings): void
    {
        Sanctum::actingAs($workspace->owner);

        $this->patchJson($this->suite('settings/'.$app), ['settings' => $settings])->assertOk();
    }

    private function party(string $name, ?string $email = null): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
            'email' => $email,
        ])->assertCreated()->json('data.party.id');
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }
}
