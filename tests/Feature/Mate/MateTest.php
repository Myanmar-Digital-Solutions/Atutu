<?php

namespace Tests\Feature\Mate;

use App\Modules\Mate\Models\MateAvatarItem;
use App\Modules\Mate\Models\MateAvatarOwned;
use App\Modules\Mate\Models\MateGift;
use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateRoomMember;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Models\MateVoiceSession;
use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Models\MateWalletEntry;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\MateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The vertical behind one tile, proved over its own HTTP doors.
 *
 * Mate is the module where a wrong answer is a social fact rather than a rendering bug: a card that
 * carries an account id, a voice screen that spends an allowance by being looked at, a gift that
 * leaves a wallet it cannot come back from. So this file asserts the anonymous payload, the
 * read-never-writes rule, the closed loop of diamonds and the erase — the rows a client would have
 * to trust, not only the status code.
 */
class MateTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/mate';

    protected function setUp(): void
    {
        parent::setUp();

        // Gifts and the wardrobe are catalogue data rather than fixtures: without them the deck
        // has nothing to buy and the wardrobe has nothing to wear.
        $this->seed(MateSeeder::class);
    }

    /**
     * A member with a Mate profile, which is the state every screen starts from.
     */
    private function member(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        MateProfile::forUser((int) $user->id);

        return $user;
    }

    /**
     * A match row the deck and the voice game both write, without the swipe that produced it.
     */
    private function match(User $lower, User $higher, string $source = 'soul'): MateMatch
    {
        return MateMatch::query()->create([
            'lower_user_id' => min((int) $lower->id, (int) $higher->id),
            'higher_user_id' => max((int) $lower->id, (int) $higher->id),
            'pair_key' => MateMatch::pairKey((int) $lower->id, (int) $higher->id),
            'source' => $source,
        ]);
    }

    public function test_the_tile_lands_and_the_vertical_closes_on_a_switch(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->postJson(self::BASE.'/deck', ['user_id' => 1, 'action' => 'like'])->assertUnauthorized();

        $member = $this->member('Nilar');
        Sanctum::actingAs($member);

        $desk = $this->getJson(self::BASE)->assertOk()->json('data');
        $this->assertMatchesRegularExpression('/^[a-z]+-[a-z0-9]+$/', (string) $desk['handle']);
        $this->assertSame(100, $desk['terms']['swipes']['limit']);
        $this->assertSame(5, count($desk['wallet']['packs']));
        $this->assertSame(0, $desk['counts']['matches']);

        // The starter kit is granted on entry rather than assumed, so nobody meets a bare circle.
        $free = MateAvatarItem::query()->where('is_active', true)->where('diamonds', 0)->count();
        $this->assertGreaterThan(0, $free);
        $this->assertSame($free, MateAvatarOwned::query()->where('user_id', $member->id)->count());
        $this->assertNotSame([], $desk['avatar']['equipped']);

        config(['atutu.mate.enabled' => false]);
        $this->getJson(self::BASE.'/feed')->assertNotFound();
        $this->postJson(self::BASE.'/deck', ['user_id' => 2, 'action' => 'pass'])->assertNotFound();
    }

    public function test_the_deck_deals_a_stranger_and_two_yeses_make_a_member(): void
    {
        $me = $this->member('Aung');
        $stranger = $this->member('Su');
        $myHandle = MateProfile::forUser((int) $me->id)->handle;

        Sanctum::actingAs($me);
        $cards = $this->getJson(self::BASE.'/deck')->assertOk()->json('data.cards');
        $this->assertCount(1, $cards);
        // Anonymity is the premise of the whole app: a card carries a handle and a face, and no
        // account id somebody could call, message or report around the deck.
        $this->assertSame(MateProfile::forUser((int) $stranger->id)->handle, $cards[0]['handle']);
        $this->assertNull($cards[0]['user_id']);
        $this->assertNull($cards[0]['avatar_url']);
        $this->assertSame(100, $cards[0]['remaining_today']);

        $this->postJson(self::BASE.'/deck', ['user_id' => $stranger->id, 'action' => 'like'])
            ->assertOk()
            ->assertJsonPath('data.matched', false);

        // A judged face stops being dealt, so the deck cannot keep offering a person twice.
        $this->getJson(self::BASE.'/deck')->assertOk()->assertJsonPath('data.cards', []);
        $this->postJson(self::BASE.'/deck', ['user_id' => $me->id, 'action' => 'like'])->assertStatus(422);

        Sanctum::actingAs($stranger);
        $this->getJson(self::BASE.'/admirers')->assertOk()
            ->assertJsonPath('data.cards.0.handle', $myHandle)
            ->assertJsonPath('data.cards.0.user_id', null)
            ->assertJsonPath('data.cards.0.liked_you', true);

        $match = $this->postJson(self::BASE.'/deck', ['user_id' => $me->id, 'action' => 'super'])
            ->assertOk()
            ->assertJsonPath('data.matched', true)
            ->json('data');

        $this->assertNotNull($match['match_id']);
        $this->assertDatabaseHas('mate_matches', ['id' => $match['match_id'], 'source' => 'soul', 'is_archived' => false]);
        // A match is not a second inbox: it opens the platform's own thread, with its report
        // button and its block behaviour intact.
        $this->assertDatabaseHas('conversations', ['id' => $match['conversation_id']]);

        $this->getJson(self::BASE.'/matches')->assertOk()
            ->assertJsonPath('data.matches.0.match_id', $match['match_id'])
            ->assertJsonPath('data.matches.0.conversation_id', $match['conversation_id'])
            ->assertJsonPath('data.matches.0.user_id', $me->id);

        $this->postJson(self::BASE.'/matches/'.$match['match_id'].'/archive')
            ->assertOk()
            ->assertJsonPath('data.is_archived', true);
        $this->assertDatabaseHas('mate_matches', ['id' => $match['match_id'], 'is_archived' => true]);
        // Letting go hides the pair; the thread the member already has stays where it is.
        $this->assertDatabaseHas('conversations', ['id' => $match['conversation_id']]);
    }

    public function test_reading_the_voice_screen_cannot_spend_a_date(): void
    {
        config(['atutu.mate.voice_calls_per_hour' => 1]);
        $member = $this->member('Thiri');
        Sanctum::actingAs($member);

        // The screen a member opens before deciding to stand in line has to be a read.
        for ($look = 0; $look < 3; ++$look) {
            $this->getJson(self::BASE.'/voice')->assertOk()
                ->assertJsonPath('data.session', null)
                ->assertJsonPath('data.queue_length', 0)
                ->assertJsonPath('data.peer_user_id', null);
        }

        $queued = $this->postJson(self::BASE.'/voice', ['mode' => 'speed'])
            ->assertOk()
            ->assertJsonPath('data.session.status', 'waiting')
            ->json('data');
        $id = (int) $queued['session']['id'];

        // Retrying on a dropped connection must not stand anybody in line twice, and must not
        // spend the hour's last date a second time either.
        $again = (int) $this->postJson(self::BASE.'/voice', ['mode' => 'open'])->assertOk()->json('data.session.id');
        $this->assertSame($id, $again);
        $this->assertSame(1, MateVoiceSession::query()->where('initiator_user_id', $member->id)->count());

        // A peer's account id only becomes useful once a date is actually live.
        $this->getJson(self::BASE.'/voice')->assertOk()
            ->assertJsonPath('data.session.id', $id)
            ->assertJsonPath('data.peer_user_id', null)
            ->assertJsonPath('data.can_keep', false);

        $this->deleteJson(self::BASE.'/voice/'.$id)->assertOk()->assertJsonPath('data.cancelled', true);
        $this->getJson(self::BASE.'/voice')->assertOk()->assertJsonPath('data.session', null);
    }

    public function test_a_voice_date_needs_two_yeses_and_only_then_becomes_a_match(): void
    {
        $one = $this->member('Kyaw');
        $two = $this->member('Hla');

        Sanctum::actingAs($one);
        $this->postJson(self::BASE.'/voice')->assertOk();

        Sanctum::actingAs($two);
        $pair = $this->postJson(self::BASE.'/voice')->assertOk()->json('data');
        $id = (int) $pair['session']['id'];
        $this->assertNotNull($pair['session']['peer']['handle']);
        $this->assertNull($pair['peer_user_id']);

        $this->postJson(self::BASE.'/voice/'.$id.'/begin')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'live');
        // The clock is the platform's call stack's, so hanging up is a record, not a disconnect.
        $this->postJson(self::BASE.'/voice/'.$id.'/end', ['reason' => 'hang_up'])
            ->assertOk()
            ->assertJsonPath('data.session.status', 'ended')
            ->assertJsonPath('data.peer_user_id', $one->id);

        // Keeping is a like on the voice deck, and a like only becomes a member when the other
        // side has already given one — so the two yeses have to come from two different people.
        Sanctum::actingAs($one);
        $oneKeeps = $this->postJson(self::BASE.'/voice/'.$id.'/keep')->assertOk()->json('data');
        $this->assertSame(false, $oneKeeps['matched']);
        $this->assertSame(true, $oneKeeps['waiting']);

        Sanctum::actingAs($two);
        $twoKeeps = $this->postJson(self::BASE.'/voice/'.$id.'/keep')->assertOk()->json('data');
        $this->assertSame(true, $twoKeeps['matched']);
        $this->assertDatabaseHas('mate_matches', ['id' => $twoKeeps['match_id'], 'source' => 'voice']);
        $this->assertDatabaseHas('conversations', ['id' => $twoKeeps['conversation_id']]);
    }

    public function test_party_seats_keep_one_row_per_person_and_ping_walks_a_cursor(): void
    {
        $host = $this->member('Mye');
        $guest = $this->member('Zin');
        $outsider = $this->member('Outsider');

        Sanctum::actingAs($host);
        $room = $this->postJson(self::BASE.'/rooms', ['title' => 'Friday music', 'capacity' => 4])
            ->assertCreated()
            ->assertJsonPath('data.can_moderate', true)
            ->assertJsonPath('data.members.0.role', 'owner')
            ->assertJsonPath('data.terms.rooms.limit', 5)
            ->json('data');
        $id = (int) $room['id'];

        // One open room per member unless they paid for VIP — the guard the shell quotes verbatim.
        $this->postJson(self::BASE.'/rooms', ['title' => 'Another'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.room.0', 'You already host an open room. VIP members can host more than one.');

        Sanctum::actingAs($guest);
        $this->postJson(self::BASE.'/rooms/'.$id.'/join', ['role' => 'speaker'])
            ->assertOk()
            ->assertJsonPath('data.members.1.role', 'speaker');
        $this->assertSame(2, MateRoomMember::query()->where('room_id', $id)->whereNull('left_at')->count());
        // A guest cannot see who the host is behind the handle, but the host can see everybody.
        $this->assertNull($this->getJson(self::BASE.'/rooms/'.$id)->assertOk()->json('data.members.0.user_id'));

        $this->postJson(self::BASE.'/rooms/'.$id.'/messages', ['body' => 'First line'])->assertOk();
        $this->postJson(self::BASE.'/rooms/'.$id.'/messages', ['body' => 'Second line'])->assertOk();
        // Opening a room and joining are both lines of the scroll, so the walk starts below them.
        $lines = $this->getJson(self::BASE.'/rooms/'.$id.'/ping?since=0')->assertOk()->json('data.messages');
        $this->assertCount(4, $lines);
        $this->assertSame('Second line', $lines[3]['body']);

        $last = (int) $lines[3]['id'];
        $this->getJson(self::BASE.'/rooms/'.$id.'/ping?since='.($last - 1))->assertOk()
            ->assertJsonCount(1, 'data.messages')
            ->assertJsonPath('data.messages.0.handle', MateProfile::forUser((int) $guest->id)->handle)
            ->assertJsonPath('data.members.1.is_active', true);

        // Raising a listener is the host's interaction, and a stranger cannot do it.
        Sanctum::actingAs($outsider);
        $this->patchJson(self::BASE.'/rooms/'.$id.'/members/'.$guest->id, ['role' => 'host'])->assertForbidden();

        Sanctum::actingAs($guest);
        $this->deleteJson(self::BASE.'/rooms/'.$id.'/join')->assertOk()->assertJsonPath('data.left', true);
        // Leaving is a timestamp, not a delete: "who was here when that happened" stays a query.
        $this->assertDatabaseHas('mate_room_members', ['room_id' => $id, 'user_id' => $guest->id]);
        $this->assertNotNull(MateRoomMember::query()->where('room_id', $id)->where('user_id', $guest->id)->value('left_at'));

        Sanctum::actingAs($host);
        $this->deleteJson(self::BASE.'/rooms/'.$id)->assertOk()->assertJsonPath('data.closed', true);
        $this->postJson(self::BASE.'/rooms/'.$id.'/join', ['role' => 'listener'])->assertStatus(422);
    }

    public function test_a_post_is_only_as_visible_as_its_visibility(): void
    {
        $author = $this->member('Nin');
        $peer = $this->member('Maung');
        $stranger = $this->member('Stranger');

        Sanctum::actingAs($author);
        $public = $this->postJson(self::BASE.'/feed', ['body' => 'Public words'])->assertCreated()->json('data');
        $private = $this->postJson(self::BASE.'/feed', ['body' => 'Matches only', 'visibility' => 'matches'])
            ->assertCreated()->json('data');
        $self = $this->postJson(self::BASE.'/feed', ['body' => 'Only me', 'visibility' => 'self'])
            ->assertCreated()->json('data');

        $this->postJson(self::BASE.'/feed', ['body' => ''])->assertStatus(422);

        Sanctum::actingAs($stranger);
        $seen = $this->getJson(self::BASE.'/feed')->assertOk()->json('data.posts');
        $this->assertCount(1, $seen);
        $this->assertSame($public['id'], $seen[0]['id']);
        // The author's account stays out of a stranger's timeline entirely.
        $this->assertNull($seen[0]['author']['user_id']);
        $this->assertFalse($seen[0]['author']['is_mine']);

        Sanctum::actingAs($author);
        $ids = array_column($this->getJson(self::BASE.'/feed')->assertOk()->json('data.posts'), 'id');
        $this->assertContains($public['id'], $ids);
        $this->assertNotContains($private['id'], $ids);
        $this->assertNotContains($self['id'], $ids);
        $this->assertTrue($this->getJson(self::BASE.'/feed')->assertOk()->json('data.posts.0.is_mine'));

        // One yes makes the difference: a matched member finds the post the author meant for them.
        $this->match($author, $peer);
        Sanctum::actingAs($peer);
        $this->assertContains($private['id'], array_column($this->getJson(self::BASE.'/feed')->assertOk()->json('data.posts'), 'id'));

        $liked = $this->postJson(self::BASE.'/posts/'.$public['id'].'/like')->assertOk()->json('data');
        $this->assertSame(true, $liked['is_liked']);
        $this->assertSame(1, $liked['likes']);
        $this->assertSame(0, $this->postJson(self::BASE.'/posts/'.$public['id'].'/like')->assertOk()->json('data.likes'));

        $this->postJson(self::BASE.'/posts/'.$public['id'].'/comments', ['body' => 'Nice'])->assertStatus(201);
        $thread = $this->getJson(self::BASE.'/posts/'.$public['id'])->assertOk()->json('data');
        $this->assertSame('Nice', $thread['comments'][0]['body']);

        // "Only me" still means the author can read it back; for everybody else it does not exist.
        Sanctum::actingAs($author);
        $this->getJson(self::BASE.'/posts/'.$self['id'])->assertOk()->assertJsonPath('data.body', 'Only me');
        Sanctum::actingAs($stranger);
        $this->getJson(self::BASE.'/posts/'.$self['id'])->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_the_avatar_map_replaces_a_layer_it_already_wears(): void
    {
        $member = $this->member('Su');
        Sanctum::actingAs($member);
        // Entry is what hands out the starter kit, so the wardrobe has something to compare against.
        $this->getJson(self::BASE)->assertOk();

        $wardrobe = $this->getJson(self::BASE.'/avatar')->assertOk()->json('data');
        $this->assertCount(count(MateAvatarItem::LAYERS), $wardrobe['layers']);
        $this->assertSame(MateProfile::forUser((int) $member->id)->avatar_equipped, $wardrobe['equipped']);

        // Two free faces, so the point is the change itself rather than a purchase.
        $faces = MateAvatarItem::query()->where('kind', 'face')->where('is_active', true)->orderBy('diamonds')->get();
        $this->assertGreaterThanOrEqual(2, $faces->count());
        $worn = (string) ($wardrobe['equipped']['face'] ?? '');
        $other = $faces->firstWhere('code', '!=', $worn);
        $this->assertNotNull($other);

        $this->patchJson(self::BASE.'/avatar', ['equipped' => ['face' => $other->code]])
            ->assertOk()
            ->assertJsonPath('data.equipped.face', $other->code);
        // The union operator keeps the left side on a repeated key, which is exactly how a worn
        // layer used to refuse every change to itself.
        $this->assertSame($other->code, MateProfile::forUser((int) $member->id)->avatar_equipped['face']);

        $this->patchJson(self::BASE.'/avatar', ['equipped' => ['face' => '']])
            ->assertOk()
            ->assertJsonPath('data.equipped.face', null);

        $paid = MateAvatarItem::query()->where('diamonds', '>', 0)->orderBy('diamonds')->firstOrFail();
        $this->postJson(self::BASE.'/avatar/'.$paid->id)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['diamonds']]]);

        $this->postJson(self::BASE.'/avatar/restyle', ['seed' => 424242])
            ->assertOk()
            ->assertJsonPath('data.avatar_seed', 424242);
        $this->assertSame(424242, (int) MateProfile::forUser((int) $member->id)->avatar_seed);
    }

    public function test_diamonds_go_in_and_never_come_back(): void
    {
        $giver = $this->member('Payor');
        $receiver = $this->member('Receiver');
        $this->match($giver, $receiver);

        Sanctum::actingAs($giver);
        $this->postJson(self::BASE.'/wallet/daily')->assertOk()->assertJsonPath('data.diamonds', 5);
        // A second tap is a greyed button, not an error.
        $this->postJson(self::BASE.'/wallet/daily')->assertOk()->assertJsonPath('data.claimed', false);

        app(WalletService::class)->credit($giver, 1100, WalletTransaction::REASON_TOPUP, null, 'Top up');
        // The bundle is what the receipt quotes; the balance is the bundle plus the five that
        // arrive free every day, which is the figure the shell shows beside the buy button.
        $bought = $this->postJson(self::BASE.'/wallet/buy', ['pack' => 'popular'])
            ->assertCreated()
            ->assertJsonPath('data.diamonds', 1300)
            ->assertJsonPath('data.balance', 1305)
            ->assertJsonPath('data.att_spent', 1100);

        $this->assertSame(1305, (int) MateWallet::forUser((int) $giver->id)->diamonds);
        $this->assertSame(0, (int) app(WalletService::class)->summary($giver)['balance']);

        $gift = MateGift::query()->orderBy('diamonds')->firstOrFail();
        $sent = $this->postJson(self::BASE.'/gifts', [
            'receiver_id' => $receiver->id,
            'code' => $gift->code,
            'message' => 'For you',
        ])->assertCreated()->json('data');

        $this->assertSame((int) $gift->diamonds, (int) $sent['diamonds']);
        $this->assertSame(max(1, intdiv((int) $gift->diamonds * 80, 100)), (int) $sent['receiver_earned']);
        $this->assertSame(
            (int) $bought->json('data.balance') - (int) $gift->diamonds,
            (int) MateWallet::forUser((int) $giver->id)->diamonds,
        );
        $this->assertDatabaseHas('mate_wallet_entries', [
            'wallet_id' => MateWallet::forUser((int) $receiver->id)->id,
            'reason' => MateWalletEntry::REASON_GIFT_RECEIVED,
        ]);

        $before = (int) MateWallet::forUser((int) $giver->id)->diamonds;
        $vip = $this->postJson(self::BASE.'/wallet/vip', ['days' => 3])
            ->assertCreated()
            ->assertJsonPath('data.days', 3);
        // A VIP day is a price, not a grant: three days cost three times the config number.
        $this->assertSame($before - 90, (int) $vip->json('data.balance'));
        $this->assertTrue(MateProfile::forUser((int) $giver->id)->isVip());
        $this->postJson(self::BASE.'/wallet/vip', ['days' => 400])->assertStatus(422);

        $ledger = $this->getJson(self::BASE.'/wallet/statement')->assertOk()->json('data.entries');
        $this->assertNotSame([], $ledger);
        // Nothing in the loop pays a member back in diamonds, and no row is a withdrawal.
        $this->assertSame([], array_values(array_filter(
            $ledger,
            static fn (array $entry): bool => ! in_array($entry['reason'], [
                MateWalletEntry::REASON_PURCHASE,
                MateWalletEntry::REASON_DAILY_GRANT,
                MateWalletEntry::REASON_GIFT,
                MateWalletEntry::REASON_AVATAR,
                MateWalletEntry::REASON_VIP,
            ], true),
        )));
    }

    public function test_erasing_mate_presence_leaves_nothing_behind(): void
    {
        $member = $this->member('Nyein');
        $stranger = $this->member('Other');
        Sanctum::actingAs($member);
        $this->getJson(self::BASE)->assertOk();

        $this->postJson(self::BASE.'/deck', ['user_id' => $stranger->id, 'action' => 'like'])->assertOk();
        $this->postJson(self::BASE.'/feed', ['body' => 'A last word'])->assertCreated();
        $this->postJson(self::BASE.'/rooms', ['title' => 'Closing soon'])->assertCreated();
        $this->postJson(self::BASE.'/voice')->assertOk();
        app(WalletService::class)->credit($member, 500, WalletTransaction::REASON_TOPUP, null, 'Top up');
        $this->postJson(self::BASE.'/wallet/buy', ['pack' => 'starter'])->assertCreated();

        $this->assertGreaterThan(0, MateAvatarOwned::query()->where('user_id', $member->id)->count());

        $this->deleteJson(self::BASE.'/me')->assertOk()->assertJsonPath('data.erased', true);

        $this->assertSame(0, MateProfile::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, MateSwipe::query()->where('from_user_id', $member->id)->count());
        $this->assertSame(0, MateMatch::query()->where('lower_user_id', $member->id)->count());
        $this->assertSame(0, MateMatch::query()->where('higher_user_id', $member->id)->count());
        $this->assertSame(0, MateVoiceSession::query()->where('initiator_user_id', $member->id)->count());
        $this->assertSame(0, MateRoomMember::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, MateWallet::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, MateAvatarOwned::query()->where('user_id', $member->id)->count());
        // The rooms they hosted go with them, so nobody walks into a stage nobody can moderate.
        $this->assertSame(0, MateRoom::query()->where('owner_user_id', $member->id)->count());
        // The platform account survives the vertical: a member leaves the dating app, not Atutu.
        $this->assertDatabaseHas('users', ['id' => $member->id]);
    }

    public function test_a_purchase_without_att_leaves_no_diamonds_or_ledger_row_behind(): void
    {
        $member = $this->member('Unfunded');
        Sanctum::actingAs($member);

        $this->postJson(self::BASE.'/wallet/buy', ['pack' => 'popular'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');
        $this->postJson(self::BASE.'/wallet/buy', ['pack' => 'no-such-bundle'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertSame(0, (int) MateWallet::forUser((int) $member->id)->diamonds);
        $this->assertSame(0, MateWalletEntry::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, (int) app(WalletService::class)->summary($member)['balance']);
    }

    public function test_the_daily_grant_returns_on_the_next_calendar_day_and_vip_days_stack(): void
    {
        $member = $this->member('Regular');
        Sanctum::actingAs($member);

        $this->travelTo('2026-12-18 10:00:00');
        $this->postJson(self::BASE.'/wallet/daily')
            ->assertOk()
            ->assertJsonPath('data.diamonds', 5)
            ->assertJsonPath('data.claimed', true);

        $this->travelTo('2026-12-18 23:59:00');
        $this->postJson(self::BASE.'/wallet/daily')
            ->assertOk()
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.diamonds', 0);

        $this->travelTo('2026-12-19 00:01:00');
        $this->postJson(self::BASE.'/wallet/daily')
            ->assertOk()
            ->assertJsonPath('data.diamonds', 5)
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.balance', 10);

        app(WalletService::class)->credit($member, 5000, WalletTransaction::REASON_TOPUP, null, 'Top up');
        $this->postJson(self::BASE.'/wallet/buy', ['pack' => 'popular'])->assertCreated();

        $first = $this->postJson(self::BASE.'/wallet/vip', ['days' => 2])
            ->assertCreated()
            ->json('data');
        $second = $this->postJson(self::BASE.'/wallet/vip', ['days' => 3])
            ->assertCreated()
            ->json('data');

        $this->assertSame(
            Carbon::parse($first['expires_at'])->addDays(3)->timestamp,
            Carbon::parse($second['expires_at'])->timestamp,
            'buying VIP while one is running extends the same expiry',
        );
        $this->assertSame(10 + 1300 - 150, (int) $second['balance']);
    }
}